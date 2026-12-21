<?php
namespace App\Services;

use App\Models\AccountCategory;
use App\Models\ActivityLog;
use App\Models\Transaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Approved consolidation of operating expense categories into four buckets.
 * Salary & Wages stays separate; internal-transfer legs are not expenses
 * and are never recategorised. Preview never changes data. Apply is one
 * atomic transaction that updates only transactions.category_id (notes and
 * every other field are untouched), keeps old category rows, and records
 * the original category of every converted row in one audit summary.
 */
class ExpenseCategoryConversionService
{
    public const SALARY_CATEGORY = 'Salary & Wages';

    /** Target => approved source category names (null source = Uncategorized). */
    public const MAPPING = [
        'Materials & Marketing' => [
            'Fabric / Kapor', 'Fabrics', 'Accessory (Zipper, Button...)', 'Accessory',
            'Materials', 'Partial Production', 'Marketing',
        ],
        'Mechanical & Utility' => [
            'Mechanichal', 'Mechanical', 'Utility',
        ],
        'Transport/Logistic & Other' => [
            'Logistics / Delivery', 'Transport', 'Packaging (Board, Poly...)', 'Packaging',
            'Uncategorized', null, 'Other',
        ],
        'Showroom Expense' => [
            'Showroom Expense', 'Rent', 'Other Expense',
        ],
    ];

    /** Dropdown order after conversion: the four buckets, then Salary. */
    public const PREFERRED = [
        'Materials & Marketing',
        'Mechanical & Utility',
        'Transport/Logistic & Other',
        'Showroom Expense',
        self::SALARY_CATEGORY,
    ];

    public function preview(int $bizId): array
    {
        [$rows, $categories] = $this->fetch($bizId, lock: false);
        return self::build($rows, $categories);
    }

    public function apply(int $bizId, int $userId, ?string $ip = null): array
    {
        return DB::transaction(function () use ($bizId, $userId, $ip) {
            // Serialize with other data-tools writes for this business.
            DB::table('businesses')->where('id', $bizId)->lockForUpdate()->first();

            [$rows, $categories] = $this->fetch($bizId, lock: true);
            $plan = self::build($rows, $categories);

            if ($plan['unmapped_count'] > 0) {
                $names = implode(', ', array_column($plan['unmapped'], 'category'));
                throw new RuntimeException(
                    'Unmapped expense categories found (' . $names . '). Nothing was changed; '
                    . 'preview again after mapping or recategorising them.'
                );
            }

            // Create/find the four target categories (case-insensitive;
            // lowest id wins if duplicates exist). Old categories stay.
            $targetIds = [];
            $created = [];
            foreach (array_keys(self::MAPPING) as $target) {
                $existing = $plan['target_category_ids'][$target] ?? null;
                if ($existing) {
                    $targetIds[$target] = $existing;
                    continue;
                }
                $cat = AccountCategory::create([
                    'business_id' => $bizId, 'name' => $target, 'type' => 'expense',
                ]);
                $targetIds[$target] = $cat->id;
                $created[] = $target;
            }

            $converted = 0;
            foreach ($plan['groups'] as $group) {
                foreach ($group['sources'] as $source) {
                    if ($source['to_convert_ids'] === []) {
                        continue;
                    }
                    // category_id only: no notes/title/amount/date changes,
                    // no per-row observer noise; audit summary below holds
                    // every original category + row id.
                    $n = DB::table('transactions')
                        ->where('business_id', $bizId)
                        ->where('type', 'expense')
                        ->whereNull('deleted_at')
                        ->whereIn('id', $source['to_convert_ids'])
                        ->update(['category_id' => $targetIds[$group['target']]]);
                    if ($n !== count($source['to_convert_ids'])) {
                        throw new RuntimeException('Expense rows changed during conversion. Nothing was changed; preview again.');
                    }
                    $converted += $n;
                }
            }

            // Verify inside the transaction: nothing left to convert,
            // salary + grand totals unchanged.
            [$afterRows, $afterCategories] = $this->fetch($bizId, lock: false);
            $after = self::build($afterRows, $afterCategories);
            if ($after['to_convert_count'] !== 0
                || $after['salary_count'] !== $plan['salary_count']
                || abs($after['salary_total'] - $plan['salary_total']) > 0.005
                || abs($after['grand_total'] - $plan['grand_total']) > 0.005
                || $after['grand_count'] !== $plan['grand_count']) {
                throw new RuntimeException('Category conversion verification failed. Nothing was changed.');
            }

            $result = [
                'converted_count' => $converted,
                'converted_total' => $plan['to_convert_total'],
                'already_count' => $plan['already_count'],
                'already_total' => $plan['already_total'],
                'salary_count' => $plan['salary_count'],
                'salary_total' => $plan['salary_total'],
                'created_categories' => $created,
                'groups' => array_map(fn ($g) => [
                    'target' => $g['target'],
                    'target_category_id' => $targetIds[$g['target']],
                    'count' => $g['count'],
                    'total' => $g['total'],
                    'converted_count' => $g['to_convert_count'],
                    'converted_total' => $g['to_convert_total'],
                ], $plan['groups']),
            ];

            ActivityLog::create([
                'business_id' => $bizId,
                'user_id' => $userId,
                'action' => 'expense_categories_converted',
                'model_type' => 'Transaction',
                'model_id' => null,
                'old_values' => [
                    'mapping' => self::MAPPING,
                    'sources' => array_merge(...array_map(
                        fn ($g) => array_map(fn ($s) => [
                            'target' => $g['target'],
                            'original_category' => $s['category'],
                            'original_category_id' => $s['category_id'],
                            'count' => $s['count'],
                            'total' => $s['total'],
                            'converted_ids' => $s['to_convert_ids'],
                        ], $g['sources']),
                        $plan['groups']
                    )),
                    'salary_untouched' => ['count' => $plan['salary_count'], 'total' => $plan['salary_total']],
                    'transfers_untouched' => ['count' => $plan['transfer_count'], 'total' => $plan['transfer_total']],
                ],
                'new_values' => $result,
                'ip_address' => $ip,
            ]);

            return $result;
        });
    }

    /**
     * Expense-form dropdown categories: the four buckets + Salary first;
     * old categories only while they still hold active expense rows, so
     * emptied pre-conversion categories disappear from the dropdown
     * without being deleted. A row's current category always has itself,
     * so edit forms never lose their selected value.
     */
    public static function dropdownCategories(int $bizId): Collection
    {
        $preferred = array_map(fn ($n) => self::normalize($n), self::PREFERRED);
        return AccountCategory::where('business_id', $bizId)
            ->where('type', 'expense')
            ->withCount(['transactions' => fn ($q) => $q->where('type', 'expense')])
            ->get()
            ->filter(fn ($c) => in_array(self::normalize($c->name), $preferred, true)
                || $c->transactions_count > 0)
            ->sortBy(fn ($c) => [
                array_search(self::normalize($c->name), $preferred, true) === false
                    ? count($preferred) : array_search(self::normalize($c->name), $preferred, true),
                mb_strtolower($c->name),
            ])
            ->values();
    }

    /** @return array{0: array, 1: array} rows + categories (id, name) */
    private function fetch(int $bizId, bool $lock): array
    {
        $catQ = AccountCategory::where('business_id', $bizId)
            ->where('type', 'expense')->orderBy('id');
        if ($lock) {
            $catQ->lockForUpdate();
        }
        $categories = $catQ->get()
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])
            ->all();

        $q = Transaction::where('business_id', $bizId)
            ->where('type', 'expense')
            ->with('category')
            ->orderBy('id');
        if ($lock) {
            $q->lockForUpdate();
        }
        $rows = [];
        foreach ($q->get() as $t) {
            $rows[] = [
                'id' => $t->id,
                'amount' => round((float) $t->amount, 2),
                'category_id' => $t->category_id,
                'category' => $t->category?->name,
                'reference' => $t->reference,
            ];
        }
        return [$rows, $categories];
    }

    /**
     * Pure plan builder (unit-testable without a database).
     * $rows: id, amount, category_id, category (name|null), reference.
     * $categories: id, name — used to resolve canonical target ids.
     */
    public static function build(array $rows, array $categories = []): array
    {
        $sourceTarget = [];
        foreach (self::MAPPING as $target => $sources) {
            foreach ($sources as $source) {
                $sourceTarget[$source === null ? '' : self::normalize($source)] = $target;
            }
        }
        // A row already in a target-named category belongs to that bucket
        // even where the target is not also listed as a source.
        foreach (array_keys(self::MAPPING) as $target) {
            $sourceTarget[self::normalize($target)] = $target;
        }

        $targetCategoryIds = [];
        foreach ($categories as $cat) {
            $key = self::normalize((string) ($cat['name'] ?? ''));
            foreach (array_keys(self::MAPPING) as $target) {
                if ($key === self::normalize($target) && !isset($targetCategoryIds[$target])) {
                    $targetCategoryIds[$target] = (int) $cat['id'];
                }
            }
        }

        $groups = [];
        foreach (self::MAPPING as $target => $sources) {
            $groups[$target] = [
                'target' => $target,
                'target_category_id' => $targetCategoryIds[$target] ?? null,
                'sources' => [],
                'count' => 0, 'total' => 0.0,
                'to_convert_count' => 0, 'to_convert_total' => 0.0,
                'already_count' => 0, 'already_total' => 0.0,
            ];
        }
        $unmapped = [];
        $salary = ['count' => 0, 'total' => 0.0];
        $transfers = ['count' => 0, 'total' => 0.0];
        $grand = ['count' => 0, 'total' => 0.0];

        foreach ($rows as $row) {
            $amount = round((float) ($row['amount'] ?? 0), 2);
            $grand['count']++;
            $grand['total'] = round($grand['total'] + $amount, 2);

            $ref = trim((string) ($row['reference'] ?? ''));
            if (preg_match('/^TRANSFER-/i', $ref)) {
                $transfers['count']++;
                $transfers['total'] = round($transfers['total'] + $amount, 2);
                continue;
            }
            $categoryName = $row['category'] ?? null;
            if (preg_match('/^EMPPAY-/i', $ref)
                || ($categoryName !== null && self::normalize((string) $categoryName) === self::normalize(self::SALARY_CATEGORY))) {
                $salary['count']++;
                $salary['total'] = round($salary['total'] + $amount, 2);
                continue;
            }

            $key = $categoryName === null ? '' : self::normalize((string) $categoryName);
            $target = $sourceTarget[$key] ?? null;
            if ($target === null) {
                $label = (string) $categoryName;
                $unmapped[$label] ??= ['category' => $label, 'category_id' => $row['category_id'] ?? null, 'count' => 0, 'total' => 0.0];
                $unmapped[$label]['count']++;
                $unmapped[$label]['total'] = round($unmapped[$label]['total'] + $amount, 2);
                continue;
            }

            $label = $categoryName === null ? 'Uncategorized' : (string) $categoryName;
            $sourceKey = $label . '|' . ($row['category_id'] ?? 'null');
            $groups[$target]['sources'][$sourceKey] ??= [
                'category' => $label,
                'category_id' => $row['category_id'] ?? null,
                'count' => 0, 'total' => 0.0,
                'to_convert_count' => 0, 'to_convert_total' => 0.0,
                'to_convert_ids' => [],
                'already_count' => 0, 'already_total' => 0.0,
            ];
            $source = &$groups[$target]['sources'][$sourceKey];
            $already = isset($targetCategoryIds[$target])
                && (int) ($row['category_id'] ?? 0) === $targetCategoryIds[$target];
            $source['count']++;
            $source['total'] = round($source['total'] + $amount, 2);
            $groups[$target]['count']++;
            $groups[$target]['total'] = round($groups[$target]['total'] + $amount, 2);
            if ($already) {
                $source['already_count']++;
                $source['already_total'] = round($source['already_total'] + $amount, 2);
                $groups[$target]['already_count']++;
                $groups[$target]['already_total'] = round($groups[$target]['already_total'] + $amount, 2);
            } else {
                $source['to_convert_count']++;
                $source['to_convert_total'] = round($source['to_convert_total'] + $amount, 2);
                $source['to_convert_ids'][] = (int) $row['id'];
                $groups[$target]['to_convert_count']++;
                $groups[$target]['to_convert_total'] = round($groups[$target]['to_convert_total'] + $amount, 2);
            }
            unset($source);
        }

        foreach ($groups as &$group) {
            $group['sources'] = array_values($group['sources']);
        }
        unset($group);
        $unmapped = array_values($unmapped);
        $sum = fn ($key) => round(array_sum(array_column($groups, $key)), 2);
        $sumCount = fn ($key) => (int) array_sum(array_column($groups, $key));

        return [
            'groups' => array_values($groups),
            'target_category_ids' => $targetCategoryIds,
            'to_convert_count' => $sumCount('to_convert_count'),
            'to_convert_total' => $sum('to_convert_total'),
            'already_count' => $sumCount('already_count'),
            'already_total' => $sum('already_total'),
            'converted_count' => $sumCount('count'),
            'converted_total' => $sum('total'),
            'salary_count' => $salary['count'],
            'salary_total' => $salary['total'],
            'transfer_count' => $transfers['count'],
            'transfer_total' => $transfers['total'],
            'unmapped' => $unmapped,
            'unmapped_count' => (int) array_sum(array_column($unmapped, 'count')),
            'unmapped_total' => round(array_sum(array_column($unmapped, 'total')), 2),
            'grand_count' => $grand['count'],
            'grand_total' => $grand['total'],
        ];
    }

    public static function normalize(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    }
}
