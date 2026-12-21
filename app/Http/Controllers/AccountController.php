<?php
namespace App\Http\Controllers;
use App\Models\Transaction;
use App\Models\AccountCategory;
use App\Models\Employee;
use App\Models\Attendance;
use Illuminate\Http\Request;
use Carbon\Carbon;

class AccountController extends Controller
{
    public function overview(Request $request)
    {
        $bizId = auth()->user()->business_id;
        $period = $request->period ?? 'month';
        [$from, $to] = $this->getPeriodDates($period);
        $query = Transaction::where('business_id', $bizId)->whereBetween('transaction_date', [$from, $to])->notInternalTransfer();
        $summary = [
            'income'        => (clone $query)->where('type','income')->sum('amount'),
            'expense'       => (clone $query)->where('type','expense')->sum('amount'),
            'income_count'  => (clone $query)->where('type','income')->count(),
            'expense_count' => (clone $query)->where('type','expense')->count(),
            'count'         => $query->count(),
        ];
        $summary['profit'] = $summary['income'] - $summary['expense'];
        $recentTransactions = Transaction::where('business_id', $bizId)->with('category')->orderByDesc('transaction_date')->limit(10)->get();
        $monthlyData = [];
        for ($i = 5; $i >= 0; $i--) {
            $m = now()->subMonths($i);
            $monthlyData[] = [
                'label'   => $m->format('M'),
                'income'  => Transaction::where('business_id',$bizId)->where('type','income')->whereYear('transaction_date',$m->year)->whereMonth('transaction_date',$m->month)->notInternalTransfer()->sum('amount'),
                'expense' => Transaction::where('business_id',$bizId)->where('type','expense')->whereYear('transaction_date',$m->year)->whereMonth('transaction_date',$m->month)->notInternalTransfer()->sum('amount'),
            ];
        }
        return view('accounts.overview', compact('summary','recentTransactions','monthlyData','period'));
    }
    public function income(Request $request)
    {
        $bizId = auth()->user()->business_id;
        $query = Transaction::where('business_id',$bizId)->where('type','income')->notInternalTransfer()->with('category')->orderByDesc('transaction_date');
        if ($month = $request->month) { [$y,$m] = explode('-',$month); $query->whereYear('transaction_date',$y)->whereMonth('transaction_date',$m); }
        if ($cat = $request->category) $query->where('category_id',$cat);
        $transactions = $query->paginate(20);
        $categories   = AccountCategory::where('business_id',$bizId)->where('type','income')->get();
        $totalAmount  = Transaction::where('business_id',$bizId)->where('type','income')->notInternalTransfer()->sum('amount');
        return view('accounts.income', compact('transactions','categories','totalAmount'));
    }
    public function storeIncome(Request $request)
    {
        $request->validate(['title'=>'required','amount'=>'required|numeric|min:0','transaction_date'=>'required|date']);
        Transaction::create(['business_id'=>auth()->user()->business_id,'category_id'=>$request->category_id?:null,'created_by'=>auth()->id(),'type'=>'income','title'=>$request->title,'amount'=>$request->amount,'payment_method'=>$request->payment_method??'cash','reference'=>$request->reference,'notes'=>$request->notes,'transaction_date'=>$request->transaction_date]);
        return back()->with('success', 'Income recorded!');
    }
    public function expenses(Request $request)
    {
        $bizId = auth()->user()->business_id;
        $query = Transaction::where('business_id',$bizId)->where('type','expense')->notInternalTransfer()->with('category')->orderByDesc('transaction_date');
        if ($month = $request->month) { [$y,$m] = explode('-',$month); $query->whereYear('transaction_date',$y)->whereMonth('transaction_date',$m); }
        if ($cat = $request->category) $query->where('category_id',$cat);
        $transactions = $query->paginate(20);
        $categories   = AccountCategory::where('business_id',$bizId)->where('type','expense')->get();
        $totalAmount  = Transaction::where('business_id',$bizId)->where('type','expense')->notInternalTransfer()->sum('amount');
        return view('accounts.expenses', compact('transactions','categories','totalAmount'));
    }
    public function storeExpense(Request $request)
    {
        $request->validate(['title'=>'required','amount'=>'required|numeric|min:0','transaction_date'=>'required|date']);
        Transaction::create(['business_id'=>auth()->user()->business_id,'category_id'=>$request->category_id?:null,'created_by'=>auth()->id(),'type'=>'expense','title'=>$request->title,'amount'=>$request->amount,'payment_method'=>$request->payment_method??'cash','notes'=>$request->notes,'transaction_date'=>$request->transaction_date]);
        return back()->with('success', 'Expense recorded!');
    }
    public function paymentTransfer()
    {
        $bizId = auth()->user()->business_id;
        $transfers = Transaction::where('business_id',$bizId)->where('type','expense')->where('reference','LIKE','TRANSFER-%')->orderByDesc('transaction_date')->paginate(20);
        return view('accounts.payment-transfer', compact('transfers'));
    }
    public function storeTransfer(Request $request)
    {
        $request->validate([
            'title'            => 'required',
            'amount'           => 'required|numeric|min:0.01',
            'transaction_date' => 'required|date',
            'from_method'      => 'required|string|different:to_method',
            'to_method'        => 'required|string',
        ]);

        $bizId = auth()->user()->business_id;
        $ref   = 'TRANSFER-' . now()->timestamp;
        $label = $request->title . ' (Transfer: ' . ucfirst($request->from_method) . ' → ' . ucfirst($request->to_method) . ')';

        // A transfer moves money between accounts: it leaves the source (expense)
        // and arrives in the destination (income). Both legs share the TRANSFER-
        // reference so reports can net them to zero — a transfer is not profit/loss,
        // but it must move the per-method account balances.
        \Illuminate\Support\Facades\DB::transaction(function () use ($bizId, $request, $ref, $label) {
            Transaction::create([
                'business_id'      => $bizId,
                'created_by'       => auth()->id(),
                'type'             => 'expense',
                'title'            => $label,
                'amount'           => $request->amount,
                'payment_method'   => $request->from_method,
                'reference'        => $ref,
                'notes'            => $request->notes,
                'transaction_date' => $request->transaction_date,
            ]);

            Transaction::create([
                'business_id'      => $bizId,
                'created_by'       => auth()->id(),
                'type'             => 'income',
                'title'            => $label,
                'amount'           => $request->amount,
                'payment_method'   => $request->to_method,
                'reference'        => $ref,
                'notes'            => $request->notes,
                'transaction_date' => $request->transaction_date,
            ]);
        });

        return back()->with('success', 'Transfer recorded!');
    }
    public function editTransaction(Request $request, Transaction $transaction)
    {
        abort_unless(auth()->user()->isAdmin(), 403);
        abort_if($transaction->business_id !== auth()->user()->business_id, 403);
        abort_unless($transaction->type === 'expense', 404);
        $categories = AccountCategory::where('business_id', auth()->user()->business_id)
            ->where('type', 'expense')->orderBy('name')->get();
        $linkedWarnings = $this->transactionLinkWarnings($transaction);
        $returnTo = $this->safeReturnTo($request->input('return_to'));
        return view('accounts.edit-transaction', compact('transaction', 'categories', 'linkedWarnings', 'returnTo'));
    }

    public function updateTransaction(Request $request, Transaction $transaction)
    {
        abort_unless(auth()->user()->isAdmin(), 403);
        abort_if($transaction->business_id !== auth()->user()->business_id, 403);
        abort_unless($transaction->type === 'expense', 404);
        $bizId = auth()->user()->business_id;
        $validated = $request->validate([
            'title'            => 'required|string|max:255',
            'amount'           => 'required|numeric|min:0.01',
            'transaction_date' => 'required|date',
            'category_id'      => ['nullable', \Illuminate\Validation\Rule::exists('account_categories', 'id')->where('business_id', $bizId)->where('type', 'expense')],
            'payment_method'   => 'required|string|max:50',
            'reference'        => 'nullable|string|max:255',
            'notes'            => 'nullable|string|max:1000',
            'return_to'        => 'nullable|string|max:1000',
        ]);
        $fields = ['title','category_id','amount','payment_method','reference','notes','transaction_date'];
        $old = [];
        foreach ($fields as $f) $old[$f] = $f === 'transaction_date' ? $transaction->transaction_date?->toDateString() : $transaction->{$f};
        $new = [
            'title' => trim($validated['title']),
            'category_id' => $validated['category_id'] ?: null,
            'amount' => $validated['amount'],
            'payment_method' => trim($validated['payment_method']),
            'reference' => filled($validated['reference'] ?? null) ? trim($validated['reference']) : null,
            'notes' => filled($validated['notes'] ?? null) ? trim($validated['notes']) : null,
            'transaction_date' => $validated['transaction_date'],
        ];
        $linkedWarnings = $this->transactionLinkWarnings($transaction);
        // Deliberately update ONLY this transaction. Linked salary/order/material/
        // courier records are not altered; the edit form warns they may desync.
        $transaction->update($new);
        $this->logActivity('updated', $transaction, $old, $new + ['linked_warnings' => $linkedWarnings]);
        $returnTo = $this->safeReturnTo($validated['return_to'] ?? null);
        return redirect($returnTo ?: route('accounts.expenses'))->with('success', 'Expense updated.');
    }

    private function transactionLinkWarnings(Transaction $transaction): array
    {
        $warnings = [];
        $ref = (string) $transaction->reference;
        if ($transaction->order_id) $warnings[] = 'order';
        if (str_starts_with($ref, 'EMPPAY-') || \App\Models\EmployeePayment::where('business_id', $transaction->business_id)->where('transaction_id', $transaction->id)->exists()) $warnings[] = 'salary/advance employee payment';
        if (str_starts_with($ref, 'MAT-')) $warnings[] = 'material purchase';
        if (preg_match('/^(COURIER|STEADFAST|ORDER|TAILORING)-/i', $ref) || preg_match('/courier|steadfast|delivery charge/i', $transaction->title)) $warnings[] = 'courier/order charge';
        if (str_starts_with($ref, 'TRANSFER-')) $warnings[] = 'account transfer';
        return array_values(array_unique($warnings));
    }

    private function safeReturnTo(?string $returnTo): ?string
    {
        if (!$returnTo) return null;
        $parts = parse_url($returnTo);
        if (!$parts || isset($parts['host']) || !isset($parts['path'])) return null;
        if (!in_array($parts['path'], ['/reports/expense-category', '/accounts/expenses'], true)) return null;
        return $parts['path'] . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    public function destroyTransaction(Request $request, Transaction $transaction)
    {
        abort_unless(auth()->user()->isAdmin(), 403);
        abort_if($transaction->business_id !== auth()->user()->business_id, 403);
        // Server-side guard for the inline two-step confirm in the list views
        // (native confirm() is suppressed in some browsers, so it is not used).
        $request->validate(['confirmed' => ['required', 'in:1,accepted']]);
        $this->logActivity('deleted', $transaction, [
            'type'   => $transaction->type,
            'title'  => $transaction->title,
            'amount' => $transaction->amount,
            'date'   => (string) $transaction->transaction_date,
        ]);

        // If this expense is a linked worker payment, remove that payment too so the
        // worker ledger / payroll stays in sync (otherwise the payment lingers as
        // "paid" while its expense is gone).
        $removedPayment = \Illuminate\Support\Facades\DB::transaction(function () use ($transaction) {
            $linkedPayments = \App\Models\EmployeePayment::where('business_id', $transaction->business_id)
                ->where('transaction_id', $transaction->id)
                ->get();
            foreach ($linkedPayments as $pay) {
                $pay->delete();
            }
            $transaction->delete(); // soft delete (Transaction uses SoftDeletes)

            return $linkedPayments->isNotEmpty();
        });

        return back()->with('success', $removedPayment
            ? 'Expense deleted — the linked worker payment was also removed.'
            : 'Transaction deleted.');
    }
    private function getPeriodDates(string $period): array
    {
        return match($period) {
            'today' => [today(), today()],
            'week'  => [now()->startOfWeek(), now()->endOfWeek()],
            'year'  => [now()->startOfYear(), now()->endOfYear()],
            default => [now()->startOfMonth(), now()->endOfMonth()],
        };
    }
}
