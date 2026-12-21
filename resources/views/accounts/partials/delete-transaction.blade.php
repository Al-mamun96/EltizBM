{{-- Inline two-step confirm: native confirm() is suppressed (auto-dismissed as
     "cancel") in some embedded/automated browsers, which silently blocked deletion. --}}
<form method="POST" action="{{ route('accounts.transactions.destroy', $txn) }}" class="{{ $class ?? '' }}">
    @csrf @method('DELETE')
    <input type="hidden" name="confirmed" value="1">
    <span data-delete-trigger>
        <button type="button" title="Delete" aria-label="Delete {{ $txn->title }}"
                onclick="var f=this.closest('form');f.querySelector('[data-delete-trigger]').style.display='none';f.querySelector('[data-delete-confirm]').style.display='inline-flex';f.classList.remove('opacity-0');"
                class="p-1 text-gray-300 hover:text-red-500 dark:hover:text-red-400 transition-colors">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
        </button>
    </span>
    <span data-delete-confirm style="display:none" class="items-center gap-1 text-xs whitespace-nowrap">
        <span class="text-gray-500 dark:text-slate-400">Delete?</span>
        <button type="submit" class="px-2 py-1 rounded bg-red-600 hover:bg-red-700 text-white font-medium">Yes</button>
        <button type="button"
                onclick="var f=this.closest('form');f.querySelector('[data-delete-confirm]').style.display='none';f.querySelector('[data-delete-trigger]').style.display='';"
                class="px-2 py-1 rounded border border-gray-200 dark:border-slate-600 text-gray-600 dark:text-slate-300">No</button>
    </span>
</form>
