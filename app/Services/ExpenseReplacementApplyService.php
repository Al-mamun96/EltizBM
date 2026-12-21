<?php
namespace App\Services;

use App\Models\AccountCategory;
use App\Models\ActivityLog;
use App\Models\Transaction;
use App\Support\ExpenseCsvParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

/**
 * Applies the approved June–December 2026 expense replacement.
 *
 * Safety contract:
 *  - one atomic DB transaction (any failure rolls everything back);
 *  - removable old expense transactions in the CSV period are soft-deleted;
 *  - salary / advance / production-wage rows, employee-payment-linked rows,
 *    order-linked rows, material (MAT-) rows, courier/tailoring-linked rows
 *    and account transfers are NEVER deleted;
 *  - orders, employees, production and material tables are only counted
 *    before/after and the whole apply rolls back if any count changes;
 *  - imported rows carry a deterministic CSVEXP-20261221-<index>-<hash>
 *    reference, so re-running the same CSV imports nothing twice and
 *    deletes nothing further.
 */
class ExpenseReplacementApplyService
{
    public const PERIOD_FROM = '2026-06-01';
    public const PERIOD_TO = '2026-12-21';
    public const REFERENCE_PREFIX = 'CSVEXP-20261221-';

    private const PROTECTED_TABLES = [
        'orders', 'order_items', 'shipments', 'tailoring_orders',
        'employees', 'employee_payments', 'employee_salaries', 'payroll_periods',
        'production_entries', 'production_logs', 'production_tasks', 'task_submissions',
        'material_purchases',
    ];

    public function apply(int $bizId, int $userId, string $content, ?string $ip = null): array
    {
        $csv = ExpenseCsvParser::parse($content);
        $this->validateCsv($csv);

        return DB::transaction(function () use ($bizId, $userId, $content, $csv, $ip) {
            // Serialize concurrent applies for this business.
            DB::table('businesses')->where('id', $bizId)->lockForUpdate()->first();

            $protectedBefore = $this->protectedTableCounts($bizId);

            $current = Transaction::where('business_id', $bizId)
                ->where('type', 'expense')
                ->whereBetween('transaction_date', [self::PERIOD_FROM, self::PERIOD_TO])
                ->with('category')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $employeeTxnIds = Schema::hasTable('employee_payments')
                ? DB::table('employee_payments')->where('business_id', $bizId)
                    ->whereNotNull('transaction_id')->pluck('transaction_id')->flip()
                : collect();

            $currentRows = [];
            $modelsById = [];
            foreach ($current as $t) {
                $row = [
                    'id' => $t->id,
                    'date' => $t->transaction_date->toDateString(),
                    'title' => $t->title,
                    'amount' => round((float) $t->amount, 2),
                    'reference' => $t->reference,
                    'order_id' => $t->order_id,
                    'category' => $t->category?->name ?? 'Uncategorized',
                ];
                $row['protection_reason'] = self::protectionReason($row, $employeeTxnIds->has($t->id));
                $row['protected'] = $row['protection_reason'] !== null;
                $currentRows[] = $row;
                $modelsById[$t->id] = $t;
            }

            $existingRefs = Transaction::withTrashed()
                ->where('business_id', $bizId)
                ->where('reference', 'like', self::REFERENCE_PREFIX . '%')
                ->pluck('reference')->flip()->all();

            $plan = self::plan($csv['rows'], $currentRows, $existingRefs);

            // 1) Soft-delete removable old expenses only.
            foreach ($plan['remove_ids'] as $id) {
                $modelsById[$id]->delete();
            }

            // 2) Import planned CSV rows.
            $categories = [];
            foreach ($plan['import'] as $item) {
                $row = $item['row'];
                $catName = trim($row['category']);
                $catKey = mb_strtolower($catName);
                if (!isset($categories[$catKey])) {
                    $categories[$catKey] = AccountCategory::where('business_id', $bizId)
                        ->where('type', 'expense')
                        ->whereRaw('LOWER(name) = ?', [$catKey])
                        ->orderBy('id')->first()
                        ?? AccountCategory::create([
                            'business_id' => $bizId, 'name' => $catName, 'type' => 'expense',
                        ]);
                }
                Transaction::create([
                    'business_id' => $bizId,
                    'category_id' => $categories[$catKey]->id,
                    'created_by' => $userId,
                    'order_id' => null,
                    'type' => 'expense',
                    'title' => trim($row['title']),
                    'amount' => round((float) $row['amount'], 2),
                    'payment_method' => 'cash',
                    'reference' => $item['reference'],
                    'notes' => 'Imported from approved expense CSV ('
                        . self::PERIOD_FROM . ' to ' . self::PERIOD_TO . ')'
                        . (!empty($row['reference']) ? '; original reference: ' . $row['reference'] : ''),
                    'transaction_date' => $row['date'],
                ]);
            }

            // 3) Protected data must be untouched, otherwise roll back all.
            $protectedAfter = $this->protectedTableCounts($bizId);
            if ($protectedAfter !== $protectedBefore) {
                throw new RuntimeException(
                    'Protected order/employee/production counts changed during expense replacement; rolled back.'
                );
            }

            $result = [
                'period' => ['from' => self::PERIOD_FROM, 'to' => self::PERIOD_TO],
                'csv_count' => $csv['count'],
                'csv_total' => $csv['total'],
                'removed_count' => count($plan['remove_ids']),
                'removed_total' => $plan['removed_total'],
                'imported_count' => count($plan['import']),
                'imported_total' => $plan['imported_total'],
                'skipped_count' => $plan['skipped_count'],
                'skipped_total' => $plan['skipped_total'],
                'skipped_exact_protected' => $plan['skipped_exact_protected'],
                'skipped_already_imported' => $plan['skipped_already_imported'],
                'protected_count' => $plan['protected_count'],
                'protected_total' => $plan['protected_total'],
                'protected_table_counts' => $protectedAfter,
            ];

            ActivityLog::create([
                'business_id' => $bizId,
                'user_id' => $userId,
                'action' => 'expense_replacement_applied',
                'model_type' => 'Transaction',
                'model_id' => null,
                'old_values' => [
                    'current_expense_count' => count($currentRows),
                    'removed_ids' => $plan['remove_ids'],
                    'protected_table_counts' => $protectedBefore,
                ],
                'new_values' => $result + ['csv_sha256' => hash('sha256', $content)],
                'ip_address' => $ip,
            ]);

            return $result;
        });
    }

    private function validateCsv(array $csv): void
    {
        if (($csv['period']['from'] ?? null) !== self::PERIOD_FROM
            || ($csv['period']['to'] ?? null) !== self::PERIOD_TO) {
            throw new InvalidArgumentException(
                'CSV period must be 01 Jun 2026 - 21 Dec 2026; nothing was changed.'
            );
        }
        if (!empty($csv['errors'])) {
            throw new InvalidArgumentException('CSV has parse errors: ' . implode('; ', $csv['errors']));
        }
        if ($csv['count'] === 0) {
            throw new InvalidArgumentException('CSV contains no expense rows; nothing was changed.');
        }
        if ($csv['declared_total'] !== null && abs($csv['declared_total'] - $csv['total']) > 0.01) {
            throw new InvalidArgumentException('CSV declared total does not match parsed rows; nothing was changed.');
        }
        foreach ($csv['rows'] as $row) {
            if ($row['date'] < self::PERIOD_FROM || $row['date'] > self::PERIOD_TO) {
                throw new InvalidArgumentException('CSV row outside the approved period: ' . $row['date']);
            }
            if ((float) $row['amount'] <= 0 || trim($row['title']) === '' || trim($row['category']) === '') {
                throw new InvalidArgumentException('CSV row has an invalid title, category or amount (line ' . ($row['line'] ?? '?') . ').');
            }
            if (mb_strlen(trim($row['title'])) > 255 || mb_strlen(trim($row['category'])) > 255) {
                throw new InvalidArgumentException('CSV row title/category is too long (line ' . ($row['line'] ?? '?') . ').');
            }
        }
    }

    /**
     * Why an existing expense row must be kept, or null if it is removable.
     * $row keys: reference, order_id, category, title.
     */
    public static function protectionReason(array $row, bool $employeeLinked = false): ?string
    {
        $ref = trim((string) ($row['reference'] ?? ''));
        $category = trim((string) ($row['category'] ?? ''));
        $title = trim((string) ($row['title'] ?? ''));

        if (str_starts_with($ref, self::REFERENCE_PREFIX)) {
            return 'Previously imported from the approved expense CSV';
        }
        if (preg_match('/^EMPPAY-/i', $ref) || $employeeLinked) {
            return 'Salary/advance/production wage payment (employee-linked)';
        }
        if (preg_match('/^TRANSFER-/i', $ref)) {
            return 'Account transfer';
        }
        if (!empty($row['order_id'])) {
            return 'Linked to an order';
        }
        if (preg_match('/^MAT-/i', $ref)) {
            return 'Linked to a material purchase';
        }
        if (preg_match('/^(ORDER|TAILORING|STEADFAST|COURIER)-/i', $ref)) {
            return 'Linked courier/tailoring/order charge';
        }
        if (ExpenseCsvParser::wageLike($category)) {
            return 'Salary/wage/production category';
        }
        if (preg_match('/\b(salary|advance|production\s+wages?|wages?|labou?r|beton)\b|বেতন|মজুরি/iu', $title)) {
            return 'Salary/advance/production wage title';
        }
        return null;
    }

    /** Deterministic, unique-per-CSV-row import reference. */
    public static function referenceFor(int $index, array $row): string
    {
        $hash = substr(hash('sha256', implode('|', [
            $row['category'] ?? '', $row['date'] ?? '', mb_strtolower(trim((string) ($row['title'] ?? ''))),
            number_format((float) ($row['amount'] ?? 0), 2, '.', ''),
        ])), 0, 10);
        return self::REFERENCE_PREFIX . $index . '-' . $hash;
    }

    /**
     * Pure planning step (unit-testable without a database).
     *
     * $currentRows: each with id, date, title, amount, protected (bool).
     * $existingRefs: set of already-imported references (reference => anything).
     *
     * A CSV row is skipped only when it was already imported, or when an
     * unmatched protected/kept old row exactly matches date+title+amount
     * (duplicate-aware, one-for-one). A match against a removable row does
     * not skip: that row is deleted and the CSV row is imported.
     */
    public static function plan(array $csvRows, array $currentRows, array $existingRefs): array
    {
        $removeIds = [];
        $removedTotal = 0.0;
        $protectedCount = 0;
        $protectedTotal = 0.0;
        $protectedQueue = [];

        foreach ($currentRows as $row) {
            if (!empty($row['protected'])) {
                $protectedCount++;
                $protectedTotal = round($protectedTotal + (float) $row['amount'], 2);
                $key = ExpenseReplacementPreviewService::exactKey($row);
                $protectedQueue[$key] = ($protectedQueue[$key] ?? 0) + 1;
            } else {
                $removeIds[] = $row['id'];
                $removedTotal = round($removedTotal + (float) $row['amount'], 2);
            }
        }

        $import = [];
        $importedTotal = 0.0;
        $skippedExact = 0;
        $skippedImported = 0;
        $skippedTotal = 0.0;

        foreach (array_values($csvRows) as $i => $row) {
            $reference = self::referenceFor($i + 1, $row);
            if (isset($existingRefs[$reference])) {
                $skippedImported++;
                $skippedTotal = round($skippedTotal + (float) $row['amount'], 2);
                continue;
            }
            $key = ExpenseReplacementPreviewService::exactKey($row);
            if (($protectedQueue[$key] ?? 0) > 0) {
                $protectedQueue[$key]--;
                $skippedExact++;
                $skippedTotal = round($skippedTotal + (float) $row['amount'], 2);
                continue;
            }
            $import[] = ['row' => $row, 'reference' => $reference];
            $importedTotal = round($importedTotal + (float) $row['amount'], 2);
        }

        return [
            'remove_ids' => $removeIds,
            'removed_total' => $removedTotal,
            'import' => $import,
            'imported_total' => $importedTotal,
            'skipped_count' => $skippedExact + $skippedImported,
            'skipped_total' => $skippedTotal,
            'skipped_exact_protected' => $skippedExact,
            'skipped_already_imported' => $skippedImported,
            'protected_count' => $protectedCount,
            'protected_total' => $protectedTotal,
        ];
    }

    private function protectedTableCounts(int $bizId): array
    {
        $counts = [];
        foreach (self::PROTECTED_TABLES as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            $q = DB::table($table);
            if (Schema::hasColumn($table, 'business_id')) {
                $q->where('business_id', $bizId);
            } elseif ($table === 'order_items') {
                $q->whereIn('order_id', DB::table('orders')->where('business_id', $bizId)->select('id'));
            } elseif ($table === 'task_submissions') {
                $q->whereIn('production_task_id', DB::table('production_tasks')->where('business_id', $bizId)->select('id'));
            }
            $counts[$table] = $q->count();
        }
        return $counts;
    }
}
