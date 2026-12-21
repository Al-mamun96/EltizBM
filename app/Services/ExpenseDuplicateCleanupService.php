<?php
namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Removes exact fabric duplicates created by the approved expense CSV import.
 *
 * The CSV contained purchases that already existed as protected MAT-linked
 * expenses (same date + same amount, different title), so both copies are
 * currently counted. This cleanup soft-deletes ONLY the imported
 * CSVEXP-20261221- copy; the MAT- original is always kept.
 *
 * Scope is deliberately narrow — fabric categories on both sides — because
 * a business-wide date+amount match would also catch unrelated accessory /
 * materials rows the user has not approved removing. The user approved
 * exactly the current 5 fabric duplicates totalling ৳271,365; apply aborts
 * if the live set is anything else (0 = already cleaned, idempotent no-op).
 * Similar-but-not-equal rows (e.g. ৳45,465 vs ৳45,500, ৳350 inside a
 * ৳1,190 total) never match: amount must be exact to the paisa.
 */
class ExpenseDuplicateCleanupService
{
    public const EXPECTED_COUNT = 5;
    public const EXPECTED_TOTAL = 271365.00;

    /** Normalized category names considered fabric on either side. */
    private const FABRIC_CATEGORIES = ['fabric / kapor', 'fabrics', 'fabric'];

    public function preview(int $bizId): array
    {
        return self::plan($this->rows($bizId));
    }

    public function apply(int $bizId, int $userId, ?string $ip = null): array
    {
        return DB::transaction(function () use ($bizId, $userId, $ip) {
            // Serialize with other data-tools writes for this business.
            DB::table('businesses')->where('id', $bizId)->lockForUpdate()->first();

            $models = $this->models($bizId, lock: true);
            $plan = self::plan($this->rowArrays($models));

            $count = $plan['count'];
            $total = $plan['total'];
            $isApprovedSet = $count === self::EXPECTED_COUNT
                && abs($total - self::EXPECTED_TOTAL) < 0.005;
            if ($count !== 0 && !$isApprovedSet) {
                throw new RuntimeException(
                    'Duplicate set changed since approval: found ' . $count
                    . ' exact fabric duplicate(s) totalling ৳' . number_format($total, 2)
                    . ', expected ' . self::EXPECTED_COUNT . ' / ৳'
                    . number_format(self::EXPECTED_TOTAL, 2) . '. Nothing was changed; preview again.'
                );
            }

            $removedIds = [];
            foreach ($plan['pairs'] as $pair) {
                // Soft-delete the imported copy only; MAT- original stays.
                $models[$pair['imported']['id']]->delete();
                $removedIds[] = $pair['imported']['id'];
            }

            $result = [
                'removed_count' => $count,
                'removed_total' => $total,
                'removed_ids' => $removedIds,
                'pairs' => $plan['pairs'],
            ];

            ActivityLog::create([
                'business_id' => $bizId,
                'user_id' => $userId,
                'action' => 'expense_duplicate_cleanup_applied',
                'model_type' => 'Transaction',
                'model_id' => null,
                'old_values' => ['pairs' => $plan['pairs']],
                'new_values' => [
                    'removed_count' => $count,
                    'removed_total' => $total,
                    'removed_ids' => $removedIds,
                    'kept_mat_references' => array_column(array_column($plan['pairs'], 'kept'), 'reference'),
                ],
                'ip_address' => $ip,
            ]);

            return $result;
        });
    }

    /**
     * Pure duplicate detection (unit-testable without a database).
     *
     * $rows: each with id, date, title, amount, reference, category.
     * A pair is an imported CSVEXP-20261221- fabric row and a kept MAT-
     * fabric row with identical date and amount. Matching is duplicate-aware
     * one-for-one: N imported copies need N MAT- rows to all pair up.
     */
    public static function plan(array $rows): array
    {
        $matQueue = [];
        $imported = [];
        foreach ($rows as $row) {
            if (!self::isFabricCategory($row['category'] ?? '')) {
                continue;
            }
            $ref = trim((string) ($row['reference'] ?? ''));
            if (preg_match('/^MAT-/i', $ref)) {
                $matQueue[self::key($row)][] = $row;
            } elseif (str_starts_with($ref, ExpenseReplacementApplyService::REFERENCE_PREFIX)) {
                $imported[] = $row;
            }
        }
        // Deterministic pairing order.
        usort($imported, fn ($a, $b) => ($a['id'] ?? 0) <=> ($b['id'] ?? 0));

        $pairs = [];
        $total = 0.0;
        foreach ($imported as $row) {
            $key = self::key($row);
            if (empty($matQueue[$key])) {
                continue;
            }
            $kept = array_shift($matQueue[$key]);
            $pairs[] = ['imported' => $row, 'kept' => $kept];
            $total = round($total + (float) $row['amount'], 2);
        }

        return ['pairs' => $pairs, 'count' => count($pairs), 'total' => $total];
    }

    public static function isFabricCategory(string $category): bool
    {
        return in_array(mb_strtolower(trim($category)), self::FABRIC_CATEGORIES, true);
    }

    private static function key(array $row): string
    {
        // Amount in paisa so 45465.00 never equals 45500.00 and float
        // representation cannot create or hide a match.
        return ($row['date'] ?? '') . '|' . (int) round(((float) ($row['amount'] ?? 0)) * 100);
    }

    private function rows(int $bizId): array
    {
        return $this->rowArrays($this->models($bizId, lock: false));
    }

    /** @return array<int, Transaction> keyed by id */
    private function models(int $bizId, bool $lock): array
    {
        $q = Transaction::where('business_id', $bizId)
            ->where('type', 'expense')
            ->where(function ($q) {
                $q->where('reference', 'like', ExpenseReplacementApplyService::REFERENCE_PREFIX . '%')
                    ->orWhere('reference', 'like', 'MAT-%');
            })
            ->with('category')
            ->orderBy('id');
        if ($lock) {
            $q->lockForUpdate();
        }
        $models = [];
        foreach ($q->get() as $t) {
            $models[$t->id] = $t;
        }
        return $models;
    }

    private function rowArrays(array $models): array
    {
        $rows = [];
        foreach ($models as $t) {
            $rows[] = [
                'id' => $t->id,
                'date' => $t->transaction_date->toDateString(),
                'title' => $t->title,
                'amount' => round((float) $t->amount, 2),
                'reference' => $t->reference,
                'category' => $t->category?->name ?? 'Uncategorized',
            ];
        }
        return $rows;
    }
}
