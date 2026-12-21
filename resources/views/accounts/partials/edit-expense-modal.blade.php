@php
    $expenseEditTransactions = collect($expenseEditTransactions ?? []);
    $expenseEditWarnings = \App\Support\TransactionLinkWarnings::forTransactions($expenseEditTransactions);
    $expenseEditPayloads = $expenseEditTransactions->mapWithKeys(fn ($txn) => [$txn->id => [
        'id' => $txn->id,
        'update_url' => route('accounts.transactions.update', $txn),
        'title' => $txn->title,
        'category_id' => $txn->category_id ? (string) $txn->category_id : '',
        'amount' => $txn->amount,
        'transaction_date' => $txn->transaction_date?->format('Y-m-d'),
        'payment_method' => $txn->payment_method ?: 'cash',
        'reference' => $txn->reference,
        'notes' => $txn->notes,
        'warnings' => $expenseEditWarnings[$txn->id] ?? [],
    ]]);
@endphp

<script type="application/json" id="expense-edit-data">@json($expenseEditPayloads)</script>

<div id="expenseEditToast" class="hidden fixed top-4 right-4 z-[70] max-w-sm rounded-xl border border-green-200 bg-green-50 dark:bg-green-900/30 dark:border-green-800 px-4 py-3 text-sm font-medium text-green-800 dark:text-green-200 shadow-lg" role="status"></div>

<div id="expenseEditModal" class="hidden fixed inset-0 z-[60] items-end sm:items-center justify-center p-3 sm:p-4" role="dialog" aria-modal="true" aria-labelledby="expenseEditTitle">
    <div class="absolute inset-0 bg-black/50" data-expense-edit-close></div>
    <div class="relative w-full max-w-2xl max-h-[92vh] overflow-y-auto rounded-2xl bg-white dark:bg-slate-800 shadow-2xl border border-gray-100 dark:border-slate-700">
        <div class="sticky top-0 z-10 flex items-start justify-between gap-3 bg-white dark:bg-slate-800 px-5 py-4 border-b border-gray-100 dark:border-slate-700">
            <div>
                <h3 id="expenseEditTitle" class="text-base font-semibold text-gray-900 dark:text-white">Edit Expense</h3>
                <p class="text-xs text-gray-500 dark:text-slate-400 mt-0.5">Category, amount, date, method, reference and notes can be changed.</p>
            </div>
            <button type="button" data-expense-edit-close class="p-1.5 text-gray-400 hover:text-gray-700 dark:hover:text-slate-200 rounded-lg" aria-label="Close edit expense popup">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        <form id="expenseEditForm" class="p-5 space-y-4" novalidate>
            <div id="expenseEditErrors" class="hidden rounded-xl border border-red-200 bg-red-50 dark:bg-red-900/20 dark:border-red-800 px-4 py-3 text-sm text-red-700 dark:text-red-300" role="alert"></div>
            <div id="expenseEditWarning" class="hidden rounded-xl border border-amber-300 bg-amber-50 dark:bg-amber-900/20 dark:border-amber-700 px-4 py-3 text-sm text-amber-800 dark:text-amber-200"></div>

            <div>
                <label for="expenseEditTitleInput" class="block text-xs font-medium text-gray-700 dark:text-slate-300 mb-1.5">Title <span class="text-red-500">*</span></label>
                <input id="expenseEditTitleInput" type="text" name="title" required maxlength="255" class="w-full px-3 py-2.5 text-sm border border-gray-200 dark:border-slate-600 rounded-lg bg-white dark:bg-slate-700 text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-primary-500">
                <p class="hidden text-xs text-red-500 mt-1" data-error-for="title"></p>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="expenseEditCategory" class="block text-xs font-medium text-gray-700 dark:text-slate-300 mb-1.5">Category</label>
                    <select id="expenseEditCategory" name="category_id" class="w-full px-3 py-2.5 text-sm border border-gray-200 dark:border-slate-600 rounded-lg bg-white dark:bg-slate-700 text-gray-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-primary-500">
                        <option value="">Uncategorized</option>
                        @foreach(($categories ?? collect()) as $cat)
                        <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                        @endforeach
                    </select>
                    <p class="hidden text-xs text-red-500 mt-1" data-error-for="category_id"></p>
                </div>
                <div>
                    <label for="expenseEditAmount" class="block text-xs font-medium text-gray-700 dark:text-slate-300 mb-1.5">Amount <span class="text-red-500">*</span></label>
                    <div class="relative"><span class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-sm">৳</span>
                    <input id="expenseEditAmount" type="number" name="amount" required min="0.01" step="0.01" class="w-full pl-7 pr-3 py-2.5 text-sm border border-gray-200 dark:border-slate-600 rounded-lg bg-white dark:bg-slate-700 text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-primary-500"></div>
                    <p class="hidden text-xs text-red-500 mt-1" data-error-for="amount"></p>
                </div>
                <div>
                    <label for="expenseEditDate" class="block text-xs font-medium text-gray-700 dark:text-slate-300 mb-1.5">Date <span class="text-red-500">*</span></label>
                    <input id="expenseEditDate" type="date" name="transaction_date" required class="w-full px-3 py-2.5 text-sm border border-gray-200 dark:border-slate-600 rounded-lg bg-white dark:bg-slate-700 text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-primary-500">
                    <p class="hidden text-xs text-red-500 mt-1" data-error-for="transaction_date"></p>
                </div>
                <div>
                    <label for="expenseEditMethod" class="block text-xs font-medium text-gray-700 dark:text-slate-300 mb-1.5">Payment Method <span class="text-red-500">*</span></label>
                    <select id="expenseEditMethod" name="payment_method" required class="w-full px-3 py-2.5 text-sm border border-gray-200 dark:border-slate-600 rounded-lg bg-white dark:bg-slate-700 text-gray-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-primary-500">
                        @foreach(['cash','bkash','nagad','rocket','bank','card','other'] as $m)
                        <option value="{{ $m }}">{{ ucfirst($m) }}</option>
                        @endforeach
                    </select>
                    <p class="hidden text-xs text-red-500 mt-1" data-error-for="payment_method"></p>
                </div>
            </div>

            <div>
                <label for="expenseEditReference" class="block text-xs font-medium text-gray-700 dark:text-slate-300 mb-1.5">Reference</label>
                <input id="expenseEditReference" type="text" name="reference" maxlength="255" class="w-full px-3 py-2.5 text-sm border border-gray-200 dark:border-slate-600 rounded-lg bg-white dark:bg-slate-700 text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-primary-500">
                <p class="hidden text-xs text-red-500 mt-1" data-error-for="reference"></p>
            </div>
            <div>
                <label for="expenseEditNotes" class="block text-xs font-medium text-gray-700 dark:text-slate-300 mb-1.5">Notes</label>
                <textarea id="expenseEditNotes" name="notes" rows="3" maxlength="1000" class="w-full px-3 py-2.5 text-sm border border-gray-200 dark:border-slate-600 rounded-lg bg-white dark:bg-slate-700 text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-primary-500"></textarea>
                <p class="hidden text-xs text-red-500 mt-1" data-error-for="notes"></p>
            </div>

            <div class="flex gap-2 pt-1">
                <button id="expenseEditSave" type="submit" class="flex-1 bg-primary-600 hover:bg-primary-700 disabled:opacity-50 text-white font-medium py-2.5 text-sm rounded-lg transition-colors">Save Changes</button>
                <button type="button" data-expense-edit-close class="px-4 py-2.5 text-sm border border-gray-200 dark:border-slate-600 text-gray-600 dark:text-slate-300 rounded-lg hover:bg-gray-50 dark:hover:bg-slate-700">Cancel</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    const restoreKey = 'expenseEditRestore';
    try {
        window.__expenseEditRestore = JSON.parse(sessionStorage.getItem(restoreKey) || 'null');
    } catch (e) { window.__expenseEditRestore = null; }

    const modal = document.getElementById('expenseEditModal');
    const form = document.getElementById('expenseEditForm');
    const saveButton = document.getElementById('expenseEditSave');
    const errorsBox = document.getElementById('expenseEditErrors');
    const warningBox = document.getElementById('expenseEditWarning');
    const dataEl = document.getElementById('expense-edit-data');
    const payloads = dataEl ? JSON.parse(dataEl.textContent || '{}') : {};
    let current = null;
    let lastFocused = null;

    function field(name) { return form.elements.namedItem(name); }

    function clearErrors() {
        errorsBox.classList.add('hidden');
        errorsBox.textContent = '';
        form.querySelectorAll('[data-error-for]').forEach(el => { el.classList.add('hidden'); el.textContent = ''; });
        form.querySelectorAll('[aria-invalid="true"]').forEach(el => el.removeAttribute('aria-invalid'));
    }

    function showErrors(errors, message) {
        clearErrors();
        const messages = [];
        Object.entries(errors || {}).forEach(([name, list]) => {
            const text = Array.isArray(list) ? list[0] : String(list);
            messages.push(text);
            const slot = form.querySelector('[data-error-for="' + name + '"]');
            if (slot) { slot.textContent = text; slot.classList.remove('hidden'); }
            const input = field(name);
            if (input) input.setAttribute('aria-invalid', 'true');
        });
        if (!messages.length && message) messages.push(message);
        if (messages.length) {
            const ul = document.createElement('ul');
            ul.className = 'list-disc pl-5';
            messages.forEach(text => { const li = document.createElement('li'); li.textContent = text; ul.appendChild(li); });
            errorsBox.appendChild(ul);
            errorsBox.classList.remove('hidden');
        }
    }

    window.openExpenseEdit = function (id, trigger) {
        current = payloads[String(id)];
        if (!current) return;
        lastFocused = trigger || document.activeElement;
        clearErrors();
        field('title').value = current.title || '';
        field('category_id').value = current.category_id || '';
        field('amount').value = current.amount ?? '';
        field('transaction_date').value = current.transaction_date || '';
        const method = field('payment_method');
        if (current.payment_method && ![...method.options].some(o => o.value === current.payment_method)) {
            method.add(new Option(current.payment_method, current.payment_method));
        }
        method.value = current.payment_method || 'cash';
        field('reference').value = current.reference || '';
        field('notes').value = current.notes || '';

        if (current.warnings && current.warnings.length) {
            warningBox.textContent = '';
            const strong = document.createElement('strong');
            strong.textContent = 'Linked record warning: ';
            warningBox.appendChild(strong);
            warningBox.appendChild(document.createTextNode(
                'this expense is linked to ' + current.warnings.join(', ') +
                '. Editing this transaction will not change the linked record, so the two may become out of sync.' +
                (current.reference ? ' Current reference: ' + current.reference + '.' : '')
            ));
            warningBox.classList.remove('hidden');
        } else {
            warningBox.classList.add('hidden');
            warningBox.textContent = '';
        }

        modal.classList.remove('hidden');
        modal.classList.add('flex');
        document.body.classList.add('overflow-hidden');
        setTimeout(() => field('title').focus(), 50);
    };

    function closeModal() {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
        document.body.classList.remove('overflow-hidden');
        if (lastFocused && lastFocused.focus) lastFocused.focus();
    }

    modal.querySelectorAll('[data-expense-edit-close]').forEach(el => el.addEventListener('click', closeModal));
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && !modal.classList.contains('hidden')) closeModal();
    });

    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        if (!current || saveButton.disabled) return;
        clearErrors();
        saveButton.disabled = true;
        const originalText = saveButton.textContent;
        saveButton.textContent = 'Saving…';
        try {
            const body = new FormData(form);
            body.append('_method', 'PUT');
            const response = await fetch(current.update_url, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                },
                body,
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                showErrors(data.errors || {}, data.message || 'Could not save this expense. Please check the fields and try again.');
                return;
            }
            const category = field('category_id').value || 'uncategorized';
            try {
                sessionStorage.setItem(restoreKey, JSON.stringify({
                    path: location.pathname + location.search,
                    category: String(category),
                    scrollY: window.scrollY,
                    message: data.message || 'Expense updated.',
                }));
            } catch (err) {}
            location.reload();
        } catch (err) {
            showErrors({}, 'Network error. The expense was not saved; please try again.');
        } finally {
            saveButton.disabled = false;
            saveButton.textContent = originalText;
        }
    });

    document.addEventListener('DOMContentLoaded', function () {
        const restore = window.__expenseEditRestore;
        if (!restore || restore.path !== location.pathname + location.search) return;
        try { sessionStorage.removeItem(restoreKey); } catch (e) {}
        if (restore.message) {
            const toast = document.getElementById('expenseEditToast');
            toast.textContent = restore.message;
            toast.classList.remove('hidden');
            setTimeout(() => toast.classList.add('hidden'), 4000);
        }
        if (typeof restore.scrollY === 'number') {
            requestAnimationFrame(() => window.scrollTo(0, restore.scrollY));
        }
    });
})();
</script>
