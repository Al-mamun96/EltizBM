<?php
namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Transaction;
use App\Support\ExpenseCsvParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Report of possible duplicates created by the approved expense CSV import:
 * an imported CSVEXP- row beside a protected/linked original that was kept
 * during replacement. Preview/download never change data; removeSelected()
 * soft-deletes only ticked imported rows after revalidating them against
 * the current pair set, always keeping the originals.
 *
 * Exact = same date + exact amount. Near = same date with amount
 * difference <= ৳100, or normalized-title similarity with a close amount.
 * Pairing is one-for-one (exact pairs first, then best near score), and
 * wage/courier originals only pair with wage/courier-looking imports so
 * a same-amount salary or courier charge is not reported as a duplicate
 * of an unrelated purchase.
 */
class SimilarExpenseDuplicateReportService
{
    public const PERIOD_FROM = '2026-06-01';
    public const PERIOD_TO = '2026-12-31';

    public function report(int $bizId): array
    {
        [$rows] = $this->fetchRows($bizId, lock: false);
        return self::build($rows);
    }

    /**
     * Soft-delete only the ticked imported rows.
     *
     * Selected references are revalidated inside the transaction against
     * the CURRENT similar-pair set: a reference that is active but no
     * longer (or never was) a similar-duplicate imported row aborts the
     * whole removal and changes nothing. References already soft-deleted
     * (e.g. a double submit) are an idempotent no-op. Originals are
     * never deleted.
     */
    public function removeSelected(int $bizId, int $userId, array $selectedReferences, ?string $ip = null): array
    {
        $selected = self::normalizeReferences($selectedReferences);
        if ($selected === []) {
            throw new RuntimeException('Tick at least one duplicate to remove. Nothing was changed.');
        }

        return DB::transaction(function () use ($bizId, $userId, $selected, $ip) {
            // Serialize with other data-tools writes for this business.
            DB::table('businesses')->where('id', $bizId)->lockForUpdate()->first();

            [$rows, $models] = $this->fetchRows($bizId, lock: true);
            $report = self::build($rows);
            $pairsByRef = [];
            foreach ($report['pairs'] as $pair) {
                $pairsByRef[trim((string) $pair['imported']['reference'])] = $pair;
            }

            $toRemove = [];
            $alreadyRemoved = [];
            foreach ($selected as $ref) {
                if (isset($pairsByRef[$ref])) {
                    $toRemove[] = $pairsByRef[$ref];
                    continue;
                }
                $trashed = Transaction::onlyTrashed()
                    ->where('business_id', $bizId)
                    ->where('type', 'expense')
                    ->where('reference', $ref)
                    ->exists();
                if ($trashed) {
                    $alreadyRemoved[] = $ref;
                    continue;
                }
                throw new RuntimeException(
                    'Selected duplicate ' . $ref . ' is not in the current similar-duplicate list. '
                    . 'Nothing was changed; preview again and tick from the fresh list.'
                );
            }

            $removedIds = [];
            $removedTotal = 0.0;
            foreach ($toRemove as $pair) {
                $model = $models[$pair['imported']['id']] ?? null;
                if ($model === null || trim((string) $model->reference) !== trim((string) $pair['imported']['reference'])) {
                    throw new RuntimeException('Selected duplicate changed during removal. Nothing was changed; preview again.');
                }
                // Soft-delete the ticked imported copy only; original stays.
                $model->delete();
                $removedIds[] = $model->id;
                $removedTotal = round($removedTotal + (float) $pair['imported']['amount'], 2);
            }

            $result = [
                'removed_count' => count($toRemove),
                'removed_total' => $removedTotal,
                'removed_ids' => $removedIds,
                'removed_references' => array_map(fn ($p) => $p['imported']['reference'], $toRemove),
                'kept_original_references' => array_map(fn ($p) => $p['original']['reference'] ?? null, $toRemove),
                'already_removed_count' => count($alreadyRemoved),
                'already_removed_references' => $alreadyRemoved,
                'pairs' => $toRemove,
            ];

            ActivityLog::create([
                'business_id' => $bizId,
                'user_id' => $userId,
                'action' => 'expense_similar_duplicates_selected_removed',
                'model_type' => 'Transaction',
                'model_id' => null,
                'old_values' => ['pairs' => $toRemove],
                'new_values' => [
                    'removed_count' => $result['removed_count'],
                    'removed_total' => $removedTotal,
                    'removed_ids' => $removedIds,
                    'removed_references' => $result['removed_references'],
                    'kept_original_references' => $result['kept_original_references'],
                    'already_removed_references' => $alreadyRemoved,
                ],
                'ip_address' => $ip,
            ]);

            return $result;
        });
    }

    /**
     * Pure selection validation (unit-testable): return the pairs whose
     * imported reference was ticked, or throw if any ticked reference is
     * not in the current pair set. Duplicate ticks count once.
     */
    public static function selectPairs(array $report, array $selectedReferences): array
    {
        $selected = self::normalizeReferences($selectedReferences);
        $pairsByRef = [];
        foreach ($report['pairs'] ?? [] as $pair) {
            $pairsByRef[trim((string) $pair['imported']['reference'])] = $pair;
        }
        $pairs = [];
        foreach ($selected as $ref) {
            if (!isset($pairsByRef[$ref])) {
                throw new RuntimeException(
                    'Selected duplicate ' . $ref . ' is not in the current similar-duplicate list.'
                );
            }
            $pairs[] = $pairsByRef[$ref];
        }
        return $pairs;
    }

    /** @return string[] trimmed, de-duplicated, non-empty references */
    public static function normalizeReferences(array $references): array
    {
        $out = [];
        foreach ($references as $ref) {
            $ref = trim((string) $ref);
            if ($ref !== '' && !in_array($ref, $out, true)) {
                $out[] = $ref;
            }
        }
        return $out;
    }

    /** @return array{0: array, 1: array<int, Transaction>} rows + models keyed by id */
    private function fetchRows(int $bizId, bool $lock): array
    {
        $employeeTxnIds = Schema::hasTable('employee_payments')
            ? DB::table('employee_payments')->where('business_id', $bizId)
                ->whereNotNull('transaction_id')->pluck('transaction_id')->flip()
            : collect();

        $q = Transaction::where('business_id', $bizId)
            ->where('type', 'expense')
            ->whereBetween('transaction_date', [self::PERIOD_FROM, self::PERIOD_TO])
            ->with('category')
            ->orderBy('transaction_date')->orderBy('id');
        if ($lock) {
            $q->lockForUpdate();
        }

        $rows = [];
        $models = [];
        foreach ($q->get() as $t) {
            $models[$t->id] = $t;
            $rows[] = [
                'id' => $t->id,
                'date' => $t->transaction_date->toDateString(),
                'title' => $t->title,
                'amount' => round((float) $t->amount, 2),
                'reference' => $t->reference,
                'order_id' => $t->order_id,
                'category' => $t->category?->name ?? 'Uncategorized',
                'employee_linked' => $employeeTxnIds->has($t->id),
            ];
        }
        return [$rows, $models];
    }

    /**
     * Pure report builder (unit-testable without a database).
     * $rows: id, date, title, amount, reference, category, order_id,
     * employee_linked.
     */
    public static function build(array $rows): array
    {
        $imported = [];
        $originals = [];
        foreach ($rows as $row) {
            $date = (string) ($row['date'] ?? '');
            if ($date < self::PERIOD_FROM || $date > self::PERIOD_TO) {
                continue;
            }
            $ref = trim((string) ($row['reference'] ?? ''));
            if (str_starts_with($ref, ExpenseReplacementApplyService::REFERENCE_PREFIX)) {
                $imported[] = $row;
                continue;
            }
            $reason = ExpenseReplacementApplyService::protectionReason(
                $row,
                (bool) ($row['employee_linked'] ?? false)
            );
            if ($reason !== null) {
                $row['protection_reason'] = $reason;
                $originals[] = $row;
            }
        }

        $exactCandidates = [];
        $nearCandidates = [];
        foreach ($imported as $imp) {
            foreach ($originals as $orig) {
                if (($imp['date'] ?? '') !== ($orig['date'] ?? '')) {
                    continue;
                }
                if (!self::eligiblePair($imp, $orig)) {
                    continue;
                }
                $diff = round(abs((float) $imp['amount'] - (float) $orig['amount']), 2);
                $titleScore = self::titleSimilarity((string) $imp['title'], (string) $orig['title']);
                $candidate = [
                    'imported' => $imp,
                    'original' => $orig,
                    'amount_difference' => $diff,
                    'title_similarity' => round($titleScore, 3),
                    'score' => self::pairScore($imp, $orig, $titleScore, $diff),
                ];
                if ((int) round(((float) $imp['amount']) * 100) === (int) round(((float) $orig['amount']) * 100)) {
                    $candidate['match_type'] = 'exact';
                    $candidate['reason'] = 'Same date and exact amount; original kept as protected/linked ('
                        . $orig['protection_reason'] . '); title similarity '
                        . (int) round($titleScore * 100) . '%.';
                    $exactCandidates[] = $candidate;
                } elseif ($diff <= 100.00
                    || ($titleScore >= 0.5 && $diff <= max(1000.00, 0.10 * max((float) $imp['amount'], (float) $orig['amount'])))) {
                    $candidate['match_type'] = 'near';
                    $candidate['reason'] = 'Same date, amount difference ৳' . number_format($diff, 2)
                        . '; title similarity ' . (int) round($titleScore * 100)
                        . '%; original kept as protected/linked (' . $orig['protection_reason'] . ').';
                    $nearCandidates[] = $candidate;
                }
            }
        }

        $usedImported = [];
        $usedOriginal = [];
        $pairs = [];
        foreach ([$exactCandidates, $nearCandidates] as $candidates) {
            usort($candidates, fn ($a, $b) => [$b['score'], $a['imported']['id'] ?? 0, $a['original']['id'] ?? 0]
                <=> [$a['score'], $b['imported']['id'] ?? 0, $b['original']['id'] ?? 0]);
            foreach ($candidates as $candidate) {
                $impId = $candidate['imported']['id'] ?? spl_object_id((object) $candidate['imported']);
                $origId = $candidate['original']['id'] ?? spl_object_id((object) $candidate['original']);
                if (isset($usedImported[$impId]) || isset($usedOriginal[$origId])) {
                    continue;
                }
                $usedImported[$impId] = true;
                $usedOriginal[$origId] = true;
                $candidate['month'] = substr((string) $candidate['imported']['date'], 0, 7);
                $pairs[] = $candidate;
            }
        }
        usort($pairs, fn ($a, $b) => [$a['month'], $a['imported']['date'], $a['match_type'], $a['imported']['id'] ?? 0]
            <=> [$b['month'], $b['imported']['date'], $b['match_type'], $b['imported']['id'] ?? 0]);

        $byMonth = [];
        for ($m = 6; $m <= 12; $m++) {
            $month = sprintf('2026-%02d', $m);
            $byMonth[$month] = [
                'month' => $month,
                'month_name' => date('F Y', strtotime($month . '-01')),
                'exact_count' => 0, 'exact_total' => 0.0,
                'near_count' => 0, 'near_total' => 0.0,
                'count' => 0, 'total' => 0.0,
            ];
        }
        foreach ($pairs as $pair) {
            $month = $pair['month'];
            $amount = round((float) $pair['imported']['amount'], 2);
            $byMonth[$month][$pair['match_type'] . '_count']++;
            $byMonth[$month][$pair['match_type'] . '_total'] = round($byMonth[$month][$pair['match_type'] . '_total'] + $amount, 2);
            $byMonth[$month]['count']++;
            $byMonth[$month]['total'] = round($byMonth[$month]['total'] + $amount, 2);
        }

        $exact = array_values(array_filter($pairs, fn ($p) => $p['match_type'] === 'exact'));
        $near = array_values(array_filter($pairs, fn ($p) => $p['match_type'] === 'near'));
        $sum = fn ($list) => round(array_sum(array_map(fn ($p) => (float) $p['imported']['amount'], $list)), 2);

        return [
            'period' => ['from' => self::PERIOD_FROM, 'to' => self::PERIOD_TO],
            'pairs' => $pairs,
            'by_month' => array_values($byMonth),
            'exact_count' => count($exact), 'exact_total' => $sum($exact),
            'near_count' => count($near), 'near_total' => $sum($near),
            'count' => count($pairs), 'total' => $sum($pairs),
        ];
    }

    public static function csv(array $report): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel/Bangla titles.
        fputcsv($out, [
            'month', 'match_type', 'date',
            'imported_title', 'imported_category', 'imported_amount', 'imported_reference',
            'original_title', 'original_category', 'original_amount', 'original_reference',
            'amount_difference', 'reason',
        ]);
        foreach ($report['pairs'] as $pair) {
            $imp = $pair['imported'];
            $orig = $pair['original'];
            fputcsv($out, array_map([self::class, 'csvCell'], [
                $pair['month'], $pair['match_type'], $imp['date'],
                $imp['title'], $imp['category'], number_format((float) $imp['amount'], 2, '.', ''), $imp['reference'] ?? '',
                $orig['title'], $orig['category'], number_format((float) $orig['amount'], 2, '.', ''), $orig['reference'] ?? '',
                number_format((float) $pair['amount_difference'], 2, '.', ''), $pair['reason'],
            ]));
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);
        return $csv;
    }

    private static function csvCell($value): string
    {
        $value = (string) $value;
        // Spreadsheet formula-injection guard.
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }

    /**
     * Domain guard: material originals can duplicate any import, but a
     * salary/advance original only duplicates a wage-looking import and a
     * courier/order original only a courier-looking import.
     */
    private static function eligiblePair(array $imp, array $orig): bool
    {
        $ref = trim((string) ($orig['reference'] ?? ''));
        if (preg_match('/^MAT-/i', $ref)) {
            return true;
        }
        $impText = mb_strtolower(($imp['category'] ?? '') . ' ' . ($imp['title'] ?? ''));
        $isWageOriginal = preg_match('/^EMPPAY-/i', $ref)
            || !empty($orig['employee_linked'])
            || ExpenseCsvParser::wageLike((string) ($orig['category'] ?? ''))
            || preg_match('/\b(salary|advance|production\s+wages?|wages?|labou?r|beton)\b|বেতন|মজুরি/iu', (string) ($orig['title'] ?? ''));
        if ($isWageOriginal) {
            return ExpenseCsvParser::wageLike((string) ($imp['category'] ?? ''))
                || (bool) preg_match('/\b(salary|advance|production|wages?|labou?r|sewing|cutting|beton)\b|বেতন|মজুরি/iu', $impText);
        }
        $isCourierOriginal = !empty($orig['order_id'])
            || (bool) preg_match('/^(ORDER|TAILORING|STEADFAST|COURIER)-/i', $ref);
        if ($isCourierOriginal) {
            return (bool) preg_match('/logistics|delivery|courier|steadfast|shipping|\bcod\b|parcel|tailoring/iu', $impText);
        }
        if (preg_match('/^TRANSFER-/i', $ref)) {
            return str_contains($impText, 'transfer');
        }
        return true;
    }

    private static function pairScore(array $imp, array $orig, float $titleScore, float $diff): float
    {
        $score = $titleScore * 100;
        if (mb_strtolower(trim((string) $imp['category'])) === mb_strtolower(trim((string) $orig['category']))) {
            $score += 20;
        }
        // Imported titles often carry the original reference, e.g. "#MAT-47".
        $origRef = trim((string) ($orig['reference'] ?? ''));
        if ($origRef !== '' && stripos((string) $imp['title'], $origRef) !== false) {
            $score += 50;
        }
        return $score - min($diff, 1000.00) / 100.0;
    }

    public static function titleSimilarity(string $a, string $b): float
    {
        $tokensA = self::titleTokens($a);
        $tokensB = self::titleTokens($b);
        if (!$tokensA || !$tokensB) {
            return 0.0;
        }
        $intersection = count(array_intersect($tokensA, $tokensB));
        $jaccard = $intersection / count(array_unique(array_merge($tokensA, $tokensB)));
        $containment = $intersection / min(count($tokensA), count($tokensB));
        $joinedA = implode(' ', $tokensA);
        $joinedB = implode(' ', $tokensB);
        $lev = 0.0;
        if (max(strlen($joinedA), strlen($joinedB)) <= 255) {
            $lev = 1.0 - levenshtein($joinedA, $joinedB) / max(strlen($joinedA), strlen($joinedB));
        }
        return max($jaccard, $containment * 0.9, $lev);
    }

    private static function titleTokens(string $title): array
    {
        $title = mb_strtolower($title);
        $title = preg_replace('/#?\b(mat|emppay|courier|order|steadfast|tailoring)-\d+\b/u', ' ', $title);
        $title = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $title);
        $synonyms = [
            'kapor' => 'fabric', 'fabrics' => 'fabric', 'suta' => 'thread',
            'runer' => 'runner', 'zippper' => 'zipper', 'pesting' => 'pasting',
            'paijama' => 'pajama', 'percel' => 'parcel',
        ];
        $tokens = [];
        foreach (preg_split('/\s+/u', trim($title)) as $token) {
            if ($token === '' || is_numeric($token) || in_array($token, ['the', 'and', 'for', 'vai', 'bhai'], true)) {
                continue;
            }
            $tokens[] = $synonyms[$token] ?? $token;
        }
        return array_values(array_unique($tokens));
    }
}
