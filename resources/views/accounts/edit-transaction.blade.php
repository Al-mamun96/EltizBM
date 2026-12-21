@extends('layouts.app')
@section('title', 'Edit Expense')
@section('content')
<div class="max-w-2xl mx-auto">
    <div class="flex items-center justify-between mb-4">
        <div>
            <h2 class="text-base font-semibold text-gray-900 dark:text-white">Edit Expense</h2>
            <p class="text-xs text-gray-500 dark:text-slate-400 mt-0.5">Category, amount, date, method, reference and notes can be changed.</p>
        </div>
        <a href="{{ $returnTo ?: route('accounts.expenses') }}" class="px-3 py-2 text-xs font-medium border border-gray-200 dark:border-slate-600 rounded-lg text-gray-600 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-700">Back</a>
    </div>

    @if($errors->any())
    <div class="mb-4 rounded-xl border border-red-200 bg-red-50 dark:bg-red-900/20 dark:border-red-800 px-4 py-3 text-sm text-red-700 dark:text-red-300">
        <ul class="list-disc pl-5">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    </div>
    @endif

    @if(!empty($linkedWarnings))
    <div class="mb-4 rounded-xl border border-amber-300 bg-amber-50 dark:bg-amber-900/20 dark:border-amber-700 px-4 py-3 text-sm text-amber-800 dark:text-amber-200">
        <strong>Linked record warning:</strong> this expense is linked to {{ implode(', ', $linkedWarnings) }}.
        Editing this transaction will <strong>not</strong> change the linked record, so the two may become out of sync.
        @if($transaction->reference) Current reference: <code>{{ $transaction->reference }}</code>. @endif
    </div>
    @endif

    <form method="POST" action="{{ route('accounts.transactions.update', $transaction) }}" class="bg-white dark:bg-slate-800 rounded-xl border border-gray-100 dark:border-slate-700 p-5 space-y-4">
        @csrf @method('PUT')
        <input type="hidden" name="return_to" value="{{ old('return_to', $returnTo) }}">
        <div>
            <label class="block text-xs font-medium text-gray-700 dark:text-slate-300 mb-1.5">Title <span class="text-red-500">*</span></label>
            <input type="text" name="title" required maxlength="255" value="{{ old('title', $transaction->title) }}" class="w-full px-3 py-2.5 text-sm border border-gray-200 dark:border-slate-600 rounded-lg bg-white dark:bg-slate-700 text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-primary-500">
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
                <label class="block text-xs font-medium text-gray-700 dark:text-slate-300 mb-1.5">Category</label>
                <select name="category_id" class="w-full px-3 py-2.5 text-sm border border-gray-200 dark:border-slate-600 rounded-lg bg-white dark:bg-slate-700 text-gray-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-primary-500">
                    <option value="">Uncategorized</option>
                    @foreach($categories as $cat)
                    <option value="{{ $cat->id }}" @selected((string) old('category_id', $transaction->category_id) === (string) $cat->id)>{{ $cat->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-700 dark:text-slate-300 mb-1.5">Amount <span class="text-red-500">*</span></label>
                <div class="relative"><span class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-sm">৳</span>
                <input type="number" name="amount" required min="0.01" step="0.01" value="{{ old('amount', $transaction->amount) }}" class="w-full pl-7 pr-3 py-2.5 text-sm border border-gray-200 dark:border-slate-600 rounded-lg bg-white dark:bg-slate-700 text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-primary-500"></div>
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-700 dark:text-slate-300 mb-1.5">Date <span class="text-red-500">*</span></label>
                <input type="date" name="transaction_date" required value="{{ old('transaction_date', $transaction->transaction_date?->format('Y-m-d')) }}" class="w-full px-3 py-2.5 text-sm border border-gray-200 dark:border-slate-600 rounded-lg bg-white dark:bg-slate-700 text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-primary-500">
            </div>
            <div>
                <label class="block text-xs font-medium text-gray-700 dark:text-slate-300 mb-1.5">Payment Method <span class="text-red-500">*</span></label>
                @php $methods = collect(['cash','bkash','nagad','rocket','bank','card','other']); if($transaction->payment_method && !$methods->contains($transaction->payment_method)) $methods->push($transaction->payment_method); @endphp
                <select name="payment_method" required class="w-full px-3 py-2.5 text-sm border border-gray-200 dark:border-slate-600 rounded-lg bg-white dark:bg-slate-700 text-gray-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-primary-500">
                    @foreach($methods as $m)<option value="{{ $m }}" @selected(old('payment_method', $transaction->payment_method) === $m)>{{ ucfirst($m) }}</option>@endforeach
                </select>
            </div>
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-700 dark:text-slate-300 mb-1.5">Reference</label>
            <input type="text" name="reference" maxlength="255" value="{{ old('reference', $transaction->reference) }}" class="w-full px-3 py-2.5 text-sm border border-gray-200 dark:border-slate-600 rounded-lg bg-white dark:bg-slate-700 text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-primary-500">
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-700 dark:text-slate-300 mb-1.5">Notes</label>
            <textarea name="notes" rows="3" maxlength="1000" class="w-full px-3 py-2.5 text-sm border border-gray-200 dark:border-slate-600 rounded-lg bg-white dark:bg-slate-700 text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-primary-500">{{ old('notes', $transaction->notes) }}</textarea>
        </div>
        <div class="flex gap-2 pt-1">
            <button type="submit" class="flex-1 bg-primary-600 hover:bg-primary-700 text-white font-medium py-2.5 text-sm rounded-lg transition-colors">Save Changes</button>
            <a href="{{ $returnTo ?: route('accounts.expenses') }}" class="px-4 py-2.5 text-sm border border-gray-200 dark:border-slate-600 text-gray-600 dark:text-slate-300 rounded-lg hover:bg-gray-50 dark:hover:bg-slate-700">Cancel</a>
        </div>
    </form>
</div>
@endsection
