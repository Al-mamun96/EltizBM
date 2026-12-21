<?php

namespace App\Support;

use App\Models\EmployeePayment;
use App\Models\Transaction;
use Illuminate\Support\Collection;

class TransactionLinkWarnings
{
    public static function forTransaction(Transaction $transaction): array
    {
        return self::forTransactions(collect([$transaction]))[$transaction->id] ?? [];
    }

    /** @return array<int, array<int, string>> warnings keyed by transaction id */
    public static function forTransactions(Collection $transactions): array
    {
        if ($transactions->isEmpty()) {
            return [];
        }

        $employeeLinkedIds = EmployeePayment::query()
            ->whereIn('business_id', $transactions->pluck('business_id')->unique())
            ->whereIn('transaction_id', $transactions->pluck('id'))
            ->pluck('transaction_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $result = [];
        foreach ($transactions as $transaction) {
            $warnings = [];
            $ref = (string) $transaction->reference;
            if ($transaction->order_id) {
                $warnings[] = 'order';
            }
            if (str_starts_with($ref, 'EMPPAY-') || $employeeLinkedIds->has((int) $transaction->id)) {
                $warnings[] = 'salary/advance employee payment';
            }
            if (str_starts_with($ref, 'MAT-')) {
                $warnings[] = 'material purchase';
            }
            if (preg_match('/^(COURIER|STEADFAST|ORDER|TAILORING)-/i', $ref)
                || preg_match('/courier|steadfast|delivery charge/i', (string) $transaction->title)) {
                $warnings[] = 'courier/order charge';
            }
            if (str_starts_with($ref, 'TRANSFER-')) {
                $warnings[] = 'account transfer';
            }
            $result[$transaction->id] = array_values(array_unique($warnings));
        }

        return $result;
    }
}
