@extends('layouts.app')
@section('title', 'Product Sync')

@section('content')

<div class="max-w-2xl mx-auto">
    <div class="flex items-center gap-3 mb-5">
        <a href="{{ route('products.index') }}" class="p-2 text-gray-400 hover:text-gray-600 hover:bg-gray-100 dark:hover:bg-slate-700 rounded-lg">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/></svg>
        </a>
        <h2 class="text-base font-semibold text-gray-900 dark:text-white">Product Sync</h2>
    </div>

    @if(!$wooSettings || !$wooSettings->is_active)
    <div class="bg-yellow-50 dark:bg-yellow-900/20 border border-yellow-200 dark:border-yellow-700 rounded-xl p-5 text-center">
        <svg class="w-10 h-10 text-yellow-400 mx-auto mb-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L3.07 16.5c-.77.833.192 2.5 1.732 2.5z"/>
        </svg>
        <p class="text-sm font-medium text-yellow-800 dark:text-yellow-400 mb-1">WooCommerce Not Connected</p>
        <p class="text-xs text-yellow-600 dark:text-yellow-500 mb-4">Connect your WooCommerce store first to sync products.</p>
        <a href="{{ route('integrations.woocommerce') }}"
           class="inline-flex items-center gap-2 px-4 py-2 bg-yellow-600 hover:bg-yellow-700 text-white text-sm font-medium rounded-lg transition-colors">
            Connect WooCommerce
        </a>
    </div>
    @else
    <div class="bg-white dark:bg-slate-800 rounded-xl border border-gray-100 dark:border-slate-700 p-5">
        <div class="flex items-center gap-3 mb-4 p-3 bg-green-50 dark:bg-green-900/20 rounded-lg">
            <div class="w-8 h-8 bg-green-100 dark:bg-green-800 rounded-lg flex items-center justify-center">
                <svg class="w-4 h-4 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
            </div>
            <div>
                <p class="text-sm font-medium text-green-800 dark:text-green-400">Connected to {{ $wooSettings->store_url }}</p>
                @if($wooSettings->last_synced_at)
                    <p class="text-xs text-green-600 dark:text-green-500">Last sync: {{ $wooSettings->last_synced_at->diffForHumans() }}</p>
                @endif
            </div>
        </div>

        <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-3">Sync Options</h3>
        <form method="POST" action="{{ route('products.do-sync') }}" class="space-y-3">
            @csrf
            <label class="flex items-center gap-3 p-3 border border-gray-200 dark:border-slate-600 rounded-lg cursor-pointer hover:bg-gray-50 dark:hover:bg-slate-700 transition-colors">
                <input type="radio" name="sync_type" value="pull_all" checked class="text-primary-600">
                <div>
                    <p class="text-sm font-medium text-gray-900 dark:text-white">Pull all products from WooCommerce</p>
                    <p class="text-xs text-gray-500 dark:text-slate-400">Import products that don't exist here yet</p>
                </div>
            </label>
            <label class="flex items-center gap-3 p-3 border border-gray-200 dark:border-slate-600 rounded-lg cursor-pointer hover:bg-gray-50 dark:hover:bg-slate-700 transition-colors">
                <input type="radio" name="sync_type" value="push_all" class="text-primary-600">
                <div>
                    <p class="text-sm font-medium text-gray-900 dark:text-white">Push stock updates to WooCommerce</p>
                    <p class="text-xs text-gray-500 dark:text-slate-400">Update stock quantities in WooCommerce</p>
                </div>
            </label>
            <label class="flex items-center gap-3 p-3 border border-gray-200 dark:border-slate-600 rounded-lg cursor-pointer hover:bg-gray-50 dark:hover:bg-slate-700 transition-colors">
                <input type="radio" name="sync_type" value="full" class="text-primary-600">
                <div>
                    <p class="text-sm font-medium text-gray-900 dark:text-white">Full two-way sync</p>
                    <p class="text-xs text-gray-500 dark:text-slate-400">Sync products and stock both ways</p>
                </div>
            </label>

            <label class="flex items-center gap-3 p-3 border border-gray-200 dark:border-slate-600 rounded-lg cursor-pointer hover:bg-gray-50 dark:hover:bg-slate-700 transition-colors">
                <input type="radio" name="sync_type" value="diff" class="text-primary-600">
                <div>
                    <p class="text-sm font-medium text-gray-900 dark:text-white">Check differences only (no changes)</p>
                    <p class="text-xs text-gray-500 dark:text-slate-400">Compare Woo vs app: missing items, price/stock differences</p>
                </div>
            </label>
            <button type="submit"
                    class="w-full flex items-center justify-center gap-2 bg-primary-600 hover:bg-primary-700 text-white font-medium py-3 rounded-lg text-sm transition-colors">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
                </svg>
                Start Sync
            </button>
        </form>
    </div>
    @endif

    <div class="bg-white dark:bg-slate-800 rounded-xl border border-gray-100 dark:border-slate-700 p-5 mt-5">
        <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-1">Jubba SKU assignment</h3>
        <p class="text-xs text-gray-500 dark:text-slate-400 mb-3">
            Al Baseet: <span class="font-mono">W50/21</span> &middot; Rayaan Classic: <span class="font-mono">RC W50/21</span>
            (colour W/B/A/C + size, 13 sizes). Preview first &mdash; nothing changes until Apply.
            Duplicates are skipped; no product is created or deleted.
        </p>
        <div class="flex gap-3">
            <form method="POST" action="{{ route('products.jubba-sku.preview') }}">
                @csrf
                <button type="submit" class="px-4 py-2 border border-gray-300 dark:border-slate-600 rounded-lg text-sm font-medium text-gray-700 dark:text-slate-200 hover:bg-gray-50 dark:hover:bg-slate-700">Preview SKUs</button>
            </form>
            <form method="POST" action="{{ route('products.jubba-sku.apply') }}" class="flex items-center gap-3">
                @csrf
                <label for="jubba-sku-confirm" class="flex items-center gap-2 text-xs text-gray-600 dark:text-slate-300 cursor-pointer">
                    <input type="checkbox" id="jubba-sku-confirm" name="confirmed" value="1" required
                           class="rounded border-gray-300 dark:border-slate-600 text-primary-600"
                           onchange="document.getElementById('jubba-sku-apply').disabled = !this.checked">
                    <span>Confirm: overwrite matched SKUs (nothing deleted)</span>
                </label>
                <button type="submit" id="jubba-sku-apply" disabled
                        class="px-4 py-2 bg-primary-600 hover:bg-primary-700 disabled:opacity-50 disabled:cursor-not-allowed text-white rounded-lg text-sm font-medium">Apply SKUs</button>
            </form>
        </div>

        <form method="POST" action="{{ route('products.jubba-sku.push-woo') }}" class="flex items-center gap-3 mt-3">
            @csrf
            <label for="jubba-sku-push-confirm" class="flex items-center gap-2 text-xs text-gray-600 dark:text-slate-300 cursor-pointer">
                <input type="checkbox" id="jubba-sku-push-confirm" name="confirmed" value="1" required
                       class="rounded border-gray-300 dark:border-slate-600 text-primary-600"
                       onchange="document.getElementById('jubba-sku-push').disabled = !this.checked">
                <span>Confirm: push only Al Baseet + Rayaan Classic SKUs to WooCommerce (batch, SKU only)</span>
            </label>
            <button type="submit" id="jubba-sku-push" disabled
                    class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 disabled:cursor-not-allowed text-white rounded-lg text-sm font-medium">Push Jubba SKUs to Woo</button>
        </form>

        @if(session('jubba_sku_plan'))
            @php($plan = session('jubba_sku_plan'))
            <div class="mt-4 text-xs text-gray-600 dark:text-slate-300 space-y-3">
                @if($plan['duplicates'])
                    <div>
                        <p class="font-semibold text-amber-600">Duplicate combos (skipped on apply):</p>
                        @foreach($plan['duplicates'] as $combo => $rows)
                            <p>{{ $rows[0]['new_sku'] }}: {{ collect($rows)->map(fn($r) => $r['name'].' ['.$r['old_sku'].']')->implode(' | ') }}</p>
                        @endforeach
                    </div>
                @endif
                @if($plan['missing'])
                    <div>
                        <p class="font-semibold">Missing combos ({{ count($plan['missing']) }}):</p>
                        <p>{{ collect($plan['missing'])->map(fn($m) => $m['family'].' '.$m['sku'])->implode(', ') }}</p>
                    </div>
                @endif
                @if($plan['unmatched'])
                    <div>
                        <p class="font-semibold">Unmatched (no colour/size in name):</p>
                        <p>{{ collect($plan['unmatched'])->map(fn($u) => $u['name'])->implode(' | ') }}</p>
                    </div>
                @endif
                @if($plan['collisions'])
                    <div>
                        <p class="font-semibold text-red-600">SKU collisions (skipped on apply):</p>
                        <p>{{ collect($plan['collisions'])->map(fn($c) => $c['sku'].' used by '.$c['name'])->implode(' | ') }}</p>
                    </div>
                @endif
                <details>
                    <summary class="cursor-pointer font-semibold">Matched variations ({{ count($plan['matched']) }})</summary>
                    <p class="mt-1">{{ collect($plan['matched'])->map(fn($r) => $r['old_sku'].' → '.$r['new_sku'])->implode(', ') }}</p>
                </details>
            </div>
        @endif
    </div>

    <div class="bg-white dark:bg-slate-800 rounded-xl border border-gray-100 dark:border-slate-700 p-5 mt-5">
        <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-1">Family price update</h3>
        <p class="text-xs text-gray-500 dark:text-slate-400 mb-3">
            Al Baseet <span class="font-mono">৳1600</span> &middot; Rayaan Classic <span class="font-mono">৳1800</span>
            &middot; Al Arab Elite <span class="font-mono">৳2000</span> (parents + all variations).
            Mixed and Al Arab Elite Deep are excluded. Apply sets the ERP selling price
            (sale price cleared); Push sends only these prices to WooCommerce.
            Preview first &mdash; nothing changes until Apply.
        </p>
        <div class="flex gap-3">
            <form method="POST" action="{{ route('products.family-price.preview') }}">
                @csrf
                <button type="submit" class="px-4 py-2 border border-gray-300 dark:border-slate-600 rounded-lg text-sm font-medium text-gray-700 dark:text-slate-200 hover:bg-gray-50 dark:hover:bg-slate-700">Preview Prices</button>
            </form>
            <form method="POST" action="{{ route('products.family-price.apply') }}" class="flex items-center gap-3">
                @csrf
                <label for="family-price-confirm" class="flex items-center gap-2 text-xs text-gray-600 dark:text-slate-300 cursor-pointer">
                    <input type="checkbox" id="family-price-confirm" name="confirmed" value="1" required
                           class="rounded border-gray-300 dark:border-slate-600 text-primary-600"
                           onchange="document.getElementById('family-price-apply').disabled = !this.checked">
                    <span>Confirm: set ERP prices 1600/1800/2000, clear sale price (nothing deleted)</span>
                </label>
                <button type="submit" id="family-price-apply" disabled
                        class="px-4 py-2 bg-primary-600 hover:bg-primary-700 disabled:opacity-50 disabled:cursor-not-allowed text-white rounded-lg text-sm font-medium">Apply Prices</button>
            </form>
        </div>

        <form method="POST" action="{{ route('products.family-price.push-woo') }}" class="flex items-center gap-3 mt-3">
            @csrf
            <label for="family-price-push-confirm" class="flex items-center gap-2 text-xs text-gray-600 dark:text-slate-300 cursor-pointer">
                <input type="checkbox" id="family-price-push-confirm" name="confirmed" value="1" required
                       class="rounded border-gray-300 dark:border-slate-600 text-primary-600"
                       onchange="document.getElementById('family-price-push').disabled = !this.checked">
                <span>Confirm: push only Al Baseet/Rayaan/Al Arab Elite prices to WooCommerce (batch, price only)</span>
            </label>
            <button type="submit" id="family-price-push" disabled
                    class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 disabled:cursor-not-allowed text-white rounded-lg text-sm font-medium">Push Family Prices to Woo</button>
        </form>

        @if(session('family_price_plan'))
            @php($fplan = session('family_price_plan'))
            <div class="mt-4 text-xs text-gray-600 dark:text-slate-300 space-y-3">
                @foreach($fplan['families'] as $fam)
                    <p><span class="font-semibold">{{ $fam['label'] }} → ৳{{ $fam['target'] }}:</span>
                       {{ $fam['matched'] }} matched ({{ $fam['parents'] }} parent),
                       {{ $fam['to_update'] }} to update, {{ $fam['already_correct'] }} already correct,
                       current {{ $fam['current_min'] === null ? 'n/a' : '৳'.$fam['current_min'].'–৳'.$fam['current_max'] }}</p>
                @endforeach
                @if($fplan['excluded'])
                    <div>
                        <p class="font-semibold text-amber-600">Excluded (Mixed/Deep, untouched):</p>
                        <p>{{ collect($fplan['excluded'])->map(fn($e) => $e['name'])->implode(' | ') }}</p>
                    </div>
                @endif
            </div>
        @endif
    </div>
</div>

@endsection
