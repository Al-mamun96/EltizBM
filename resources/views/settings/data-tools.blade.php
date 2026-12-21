@extends('layouts.app')
@section('title','Data Tools')
@section('content')
<div class="max-w-6xl mx-auto space-y-5">
 <div><h2 class="text-xl font-semibold">Data Tools</h2><p class="text-sm text-gray-500">Backup download and expense replacement preview. Preview never changes data.</p></div>
 @if($errors->any())<div class="p-3 bg-red-50 text-red-700 rounded-xl text-sm">{{ $errors->first() }}</div>@endif
 @if(session('error'))<div class="p-3 bg-red-50 text-red-700 rounded-xl text-sm">{{ session('error') }}</div>@endif
 @if(session('success'))<div class="p-3 bg-green-50 text-green-800 rounded-xl text-sm">{{ session('success') }}</div>@endif
 <div class="grid md:grid-cols-2 gap-5">
  <div class="bg-white dark:bg-slate-800 rounded-xl border p-5">
   <h3 class="font-semibold mb-2">Business data backup</h3>
   <p class="text-sm text-gray-500 mb-4">ZIP with CSV + JSON per table for current business only, manifest row counts and SHA-256 checksums. Passwords, tokens, API keys and integration secrets are excluded.</p>
   <form method="POST" action="{{ route('settings.data-tools.backup') }}">@csrf
    <label class="flex gap-2 text-sm mb-3"><input type="checkbox" name="confirmed" value="1" required> I understand this downloads business data.</label>
    <button class="px-4 py-2 bg-primary-600 text-white rounded-lg text-sm">Download backup ZIP</button>
   </form>
  </div>
  <div class="bg-white dark:bg-slate-800 rounded-xl border p-5">
   <h3 class="font-semibold mb-2">Expense replacement</h3>
   <p class="text-sm text-gray-500 mb-4">Upload the approved category-section CSV (01 Jun – 21 Dec 2026). Preview never changes data. Apply soft-deletes old unprotected expenses in the period and imports the CSV in one atomic transaction. Salary, advance, production wages, employee-linked, order-linked, material-linked (MAT-), courier/tailoring-linked rows and transfers are protected and kept; order, employee and production data are never touched. Re-running the same CSV imports and deletes nothing twice.</p>
   <form method="POST" action="{{ route('settings.data-tools.preview') }}" enctype="multipart/form-data">@csrf
    <input type="file" name="csv" accept=".csv,text/csv" required class="block w-full text-sm mb-3">
    <button class="px-4 py-2 bg-primary-600 text-white rounded-lg text-sm">Preview only</button>
    <button formaction="{{ route('settings.data-tools.not-in-csv') }}" class="px-4 py-2 bg-white border border-primary-600 text-primary-700 rounded-lg text-sm">Download not-in-CSV report</button>
    <label class="flex gap-2 text-sm mt-4 mb-3"><input type="checkbox" id="expense-apply-confirm" name="confirmed" value="1" onchange="document.getElementById('expense-apply-btn').disabled=!this.checked"> Confirm: replace old unprotected expenses with this CSV (salary, advance, production wages and order data protected)</label>
    <button id="expense-apply-btn" formaction="{{ route('settings.data-tools.apply') }}" disabled class="px-4 py-2 bg-red-600 text-white rounded-lg text-sm disabled:bg-gray-200 disabled:text-gray-500 disabled:cursor-not-allowed">Apply expense replacement</button>
   </form>
  </div>

  <div class="bg-white dark:bg-slate-800 rounded-xl border p-5 md:col-span-2">
   <h3 class="font-semibold mb-2">Similar fabric duplicate cleanup</h3>
   <p class="text-sm text-gray-500 mb-4">Finds the two user-approved similar imported CSV duplicates: 02 Jul 2026 Fabric ৳45,465 (CSVEXP-20261221-136-…) duplicating MAT-20 ৳45,500, and 22 Jun 2026 Kapor sample ৳350 (CSVEXP-20261221-16-…) already included in MAT-7 ৳1,190 (350 sample + 840 sota). Preview never changes data. Apply soft-deletes only those two imported copies; MAT-20 and MAT-7 are always kept. Approved set: 2 rows / ৳45,815.00; if the live set differs, apply aborts and changes nothing.</p>
   <form method="POST" action="{{ route('settings.data-tools.duplicates.preview') }}">@csrf
    <button class="px-4 py-2 bg-primary-600 text-white rounded-lg text-sm">Preview similar duplicates</button>
    <label class="flex gap-2 text-sm mt-4 mb-3"><input type="checkbox" id="duplicate-apply-confirm" name="confirmed" value="1" onchange="document.getElementById('duplicate-apply-btn').disabled=!this.checked"> Confirm: remove the 2 approved similar imported fabric duplicates listed in preview (MAT-20 and MAT-7 kept)</label>
    <button id="duplicate-apply-btn" formaction="{{ route('settings.data-tools.duplicates.apply') }}" disabled class="px-4 py-2 bg-red-600 text-white rounded-lg text-sm disabled:bg-gray-200 disabled:text-gray-500 disabled:cursor-not-allowed">Remove similar duplicates</button>
   </form>
  </div>

  <div class="bg-white dark:bg-slate-800 rounded-xl border p-5 md:col-span-2">
   <h3 class="font-semibold mb-2">Similar expense duplicates by month</h3>
   <p class="text-sm text-gray-500 mb-4">June–December 2026: imported CSV rows beside protected/linked originals kept during replacement. <strong>Exact</strong> = same date and exact amount. <strong>Near</strong> = same date with amount difference up to ৳100, or similar normalized title with a close amount. Grouped by month with a downloadable CSV. Preview/download never change data; after preview, tick the duplicates to remove and only those imported copies are soft-deleted — originals are always kept.</p>
   <form method="POST" action="{{ route('settings.data-tools.similar.preview') }}">@csrf
    <button class="px-4 py-2 bg-primary-600 text-white rounded-lg text-sm">Preview similar duplicates by month</button>
    <button formaction="{{ route('settings.data-tools.similar.download') }}" class="px-4 py-2 bg-white border border-primary-600 text-primary-700 rounded-lg text-sm">Download similar duplicates CSV</button>
   </form>
  </div>
  <div class="bg-white dark:bg-slate-800 rounded-xl border p-5 md:col-span-2">
   <h3 class="font-semibold mb-2">Convert expense categories to 4 categories</h3>
   <p class="text-sm text-gray-500 mb-4">Approved mapping for all active expense rows: <strong>Materials &amp; Marketing</strong> &larr; Fabric/Kapor, Fabrics, Accessory, Materials, Partial Production, Marketing; <strong>Mechanical &amp; Utility</strong> &larr; Mechanichal, Utility; <strong>Transport/Logistic &amp; Other</strong> &larr; Logistics/Delivery, Transport, Packaging, Uncategorized, Other; <strong>Showroom Expense</strong> &larr; Showroom Expense, Rent, Other Expense. <strong>Salary &amp; Wages stays separate and untouched</strong>; internal transfers are never recategorised. Preview never changes data. Apply updates only each row's category in one atomic transaction — titles, amounts, dates and notes stay as they are, old categories are kept (emptied ones just leave the expense dropdown), and the original category of every converted row is recorded in the audit log. Re-running converts nothing twice.</p>
   <form method="POST" action="{{ route('settings.data-tools.conversion.preview') }}">@csrf
    <button class="px-4 py-2 bg-primary-600 text-white rounded-lg text-sm">Preview category conversion</button>
    <label class="flex gap-2 text-sm mt-4 mb-3"><input type="checkbox" id="conversion-apply-confirm" name="confirmed" value="1" onchange="document.getElementById('conversion-apply-btn').disabled=!this.checked"> Confirm: convert expense categories into the 4 categories above (Salary &amp; Wages untouched)</label>
    <button id="conversion-apply-btn" formaction="{{ route('settings.data-tools.conversion.apply') }}" disabled class="px-4 py-2 bg-red-600 text-white rounded-lg text-sm disabled:bg-gray-200 disabled:text-gray-500 disabled:cursor-not-allowed">Apply category conversion</button>
   </form>
  </div>
 </div>
 @if($conversion ?? null)
 <div class="bg-white dark:bg-slate-800 rounded-xl border p-5 space-y-4">
  <h3 class="font-semibold">Category conversion preview — {{ $conversion['to_convert_count'] }} row(s) / ৳{{ number_format($conversion['to_convert_total'],2) }} to convert</h3>
  <p class="text-sm text-gray-500">Already in target category: {{ $conversion['already_count'] }} / ৳{{ number_format($conversion['already_total'],2) }}. Salary &amp; Wages untouched: {{ $conversion['salary_count'] }} / ৳{{ number_format($conversion['salary_total'],2) }}. Internal transfers untouched: {{ $conversion['transfer_count'] }} / ৳{{ number_format($conversion['transfer_total'],2) }}. Preview only — nothing has changed yet.</p>
  @if($conversion['unmapped_count']>0)<div class="p-3 bg-amber-50 text-amber-800 rounded-lg text-sm">Unmapped categories (apply will abort until these are mapped): @foreach($conversion['unmapped'] as $u){{ $u['category'] }} {{ $u['count'] }} / ৳{{ number_format($u['total'],2) }}@if(!$loop->last); @endif @endforeach</div>@endif
  <div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="text-left border-b"><th class="py-2">New category</th><th>Rows</th><th>Total</th><th>To convert</th><th>From (original category: rows / total)</th></tr></thead><tbody>
   @foreach($conversion['groups'] as $g)<tr class="border-b align-top"><td class="py-2 font-medium">{{ $g['target'] }}</td><td>{{ $g['count'] }}</td><td>৳{{ number_format($g['total'],2) }}</td><td>{{ $g['to_convert_count'] }} / ৳{{ number_format($g['to_convert_total'],2) }}</td><td>@forelse($g['sources'] as $src){{ $src['category'] }}: {{ $src['count'] }} / ৳{{ number_format($src['total'],2) }}@if(!$loop->last)<br>@endif @empty — @endforelse</td></tr>@endforeach
  </tbody></table></div>
 </div>
 @endif
 @if($similar ?? null)
 <div class="bg-white dark:bg-slate-800 rounded-xl border p-5 space-y-4">
  <h3 class="font-semibold">Similar expense duplicates — {{ $similar['count'] }} pair(s) / ৳{{ number_format($similar['total'],2) }} (exact {{ $similar['exact_count'] }} / ৳{{ number_format($similar['exact_total'],2) }}, near {{ $similar['near_count'] }} / ৳{{ number_format($similar['near_total'],2) }})</h3>
  <p class="text-sm text-gray-500">Tick the duplicate imported rows to remove. Imported amount is used for totals. Nothing is deleted until you confirm and press Remove ticked duplicates; protected/linked originals are always kept.</p>
  <div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="text-left border-b"><th class="py-2">Month</th><th>Exact pairs</th><th>Exact total</th><th>Near pairs</th><th>Near total</th><th>All pairs</th><th>All total</th></tr></thead><tbody>
   @foreach($similar['by_month'] as $m)<tr class="border-b"><td class="py-2">{{ $m['month_name'] }}</td><td>{{ $m['exact_count'] }}</td><td>৳{{ number_format($m['exact_total'],2) }}</td><td>{{ $m['near_count'] }}</td><td>৳{{ number_format($m['near_total'],2) }}</td><td>{{ $m['count'] }}</td><td>৳{{ number_format($m['total'],2) }}</td></tr>@endforeach
  </tbody></table></div>
  @if($similar['count']===0)<p class="text-sm text-gray-500">No similar expense duplicates found.</p>
  @else
  <form method="POST" action="{{ route('settings.data-tools.similar.remove') }}">@csrf
   <div class="flex flex-wrap items-center gap-2 mb-3">
    <button type="button" onclick="similarSelect('exact')" class="px-3 py-1.5 bg-white border rounded-lg text-sm">Select exact</button>
    <button type="button" onclick="similarSelect('all')" class="px-3 py-1.5 bg-white border rounded-lg text-sm">Select all</button>
    <button type="button" onclick="similarSelect('none')" class="px-3 py-1.5 bg-white border rounded-lg text-sm">Select none</button>
    <span id="similar-selected-summary" class="text-sm font-medium">Selected: 0 row(s) / ৳0.00</span>
   </div>
   <div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="text-left border-b"><th class="py-2">Tick</th><th>Month</th><th>Type</th><th>Date</th><th>Imported CSV row (will remove if ticked)</th><th>Imported category / amount</th><th>Protected/linked original (kept)</th><th>Original category / amount</th><th>Reason</th></tr></thead><tbody>
    @foreach($similar['pairs'] as $pair)<tr class="border-b align-top"><td class="py-2"><input type="checkbox" class="similar-duplicate-checkbox" name="selected[]" value="{{ $pair['imported']['reference'] }}" data-match-type="{{ $pair['match_type'] }}" data-amount="{{ number_format($pair['imported']['amount'],2,'.','') }}" onchange="similarUpdateSelected()" aria-label="Tick duplicate {{ $pair['imported']['title'] }} {{ $pair['imported']['reference'] }}"></td><td class="py-2">{{ $pair['month'] }}</td><td>{{ $pair['match_type'] }}</td><td>{{ $pair['imported']['date'] }}</td><td>{{ $pair['imported']['title'] }} <span class="text-gray-400">({{ $pair['imported']['reference'] }})</span></td><td>{{ $pair['imported']['category'] }} / ৳{{ number_format($pair['imported']['amount'],2) }}</td><td>{{ $pair['original']['title'] }} <span class="text-gray-400">({{ $pair['original']['reference'] }})</span></td><td>{{ $pair['original']['category'] }} / ৳{{ number_format($pair['original']['amount'],2) }}</td><td>{{ $pair['reason'] }}</td></tr>@endforeach
   </tbody></table></div>
   <label class="flex gap-2 text-sm mt-4 mb-3"><input type="checkbox" id="similar-remove-confirm" name="confirmed" value="1" onchange="similarUpdateSelected()"> Confirm: remove only the ticked imported duplicate rows above (protected/linked originals kept)</label>
   <button id="similar-remove-btn" disabled class="px-4 py-2 bg-red-600 text-white rounded-lg text-sm disabled:bg-gray-200 disabled:text-gray-500 disabled:cursor-not-allowed">Remove ticked duplicates</button>
  </form>
  <script>
   function similarUpdateSelected(){
    var boxes=document.querySelectorAll('.similar-duplicate-checkbox'),count=0,total=0;
    boxes.forEach(function(b){if(b.checked){count++;total+=parseFloat(b.dataset.amount||'0');}});
    document.getElementById('similar-selected-summary').textContent='Selected: '+count+' row(s) / ৳'+total.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});
    document.getElementById('similar-remove-btn').disabled=!(count>0&&document.getElementById('similar-remove-confirm').checked);
   }
   function similarSelect(mode){
    document.querySelectorAll('.similar-duplicate-checkbox').forEach(function(b){
     b.checked=(mode==='all')||(mode==='exact'&&b.dataset.matchType==='exact');
    });
    similarUpdateSelected();
   }
   similarUpdateSelected();
  </script>
  @endif
 </div>
 @endif
 @if($duplicates)
 <div class="bg-white dark:bg-slate-800 rounded-xl border p-5 space-y-3">
  <h3 class="font-semibold">Similar fabric duplicates — {{ $duplicates['count'] }} row(s) / ৳{{ number_format($duplicates['total'],2) }}</h3>
  @if($duplicates['count']===0)<p class="text-sm text-gray-500">No approved similar fabric duplicates found. Nothing to remove.</p>
  @else
  <p class="text-sm text-gray-500">Each imported CSV row below duplicates / is included in the kept MAT-linked bill beside it. Apply removes only the imported copy.</p>
  <div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="text-left border-b"><th class="py-2">Date</th><th>Imported CSV row (will remove)</th><th>Category</th><th>Amount</th><th>Kept MAT-linked original</th><th>Kept amount</th></tr></thead><tbody>
   @foreach($duplicates['pairs'] as $pair)<tr class="border-b"><td class="py-2">{{ $pair['imported']['date'] }}</td><td>{{ $pair['imported']['title'] }} <span class="text-gray-400">({{ $pair['imported']['reference'] }})</span></td><td>{{ $pair['imported']['category'] }}</td><td>৳{{ number_format($pair['imported']['amount'],2) }}</td><td>{{ $pair['kept']['title'] }} <span class="text-gray-400">({{ $pair['kept']['reference'] }})</span></td><td>৳{{ number_format($pair['kept']['amount'],2) }}</td></tr>@endforeach
  </tbody></table></div>
  @endif
 </div>
 @endif
 @if($report)
 <div class="bg-white dark:bg-slate-800 rounded-xl border p-5 space-y-5">
  <h3 class="font-semibold">Preview report — {{ $filename ?? 'CSV' }}</h3>
  <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3 text-sm">
   @foreach([
    ['Period',$report['period']['from'].' to '.$report['period']['to']],
    ['CSV rows / total',$report['csv']['count'].' / ৳'.number_format($report['csv']['total'],2)],
    ['Current expenses',$report['current']['count'].' / ৳'.number_format($report['current']['total'],2)],
    ['Would remove',$report['would_remove']['count'].' / ৳'.number_format($report['would_remove']['total'],2)],
    ['Protected wages',$report['protected']['wage']['count'].' / ৳'.number_format($report['protected']['wage']['total'],2)],
    ['Protected linked',$report['protected']['linked']['count'].' / ৳'.number_format($report['protected']['linked']['total'],2)],
    ['Protected transfers',$report['protected']['transfer']['count'].' / ৳'.number_format($report['protected']['transfer']['total'],2)],
    ['Kept outside period',$report['kept_outside_period']['count'].' / ৳'.number_format($report['kept_outside_period']['total'],2)],
    ['Net expense delta','৳'.number_format($report['net_expense_delta'],2)],
    ['Exact matches',count($report['exact_matches'])],
    ['CSV duplicates',count($report['csv']['duplicates'])],
    ['CSV outside period',count($report['csv_outside_period'])],
    ['Current not in CSV',$report['not_in_csv']['count'].' / ৳'.number_format($report['not_in_csv']['total'],2)],
   ] as [$label,$value])<div class="p-3 bg-gray-50 dark:bg-slate-700/50 rounded-lg"><div class="text-gray-500">{{ $label }}</div><div class="font-semibold">{{ $value }}</div></div>@endforeach
  </div>
  @foreach($report['warnings'] as $w)<div class="p-3 bg-amber-50 text-amber-800 rounded-lg text-sm">{{ $w }}</div>@endforeach
  <div><h4 class="font-semibold mb-2">Current expenses not in CSV — summary by category / status</h4>
   <p class="text-sm text-gray-500 mb-2">Exact match = same date, title and amount (duplicate rows matched one-for-one). Use “Download not-in-CSV report” above with the same CSV for row-level date, title, category, amount, method, reference, status and reason.</p>
   <div class="flex flex-wrap gap-2 mb-3">
    @foreach($report['not_in_csv']['by_status'] as $s)<span class="px-3 py-1 bg-gray-100 dark:bg-slate-700 rounded-full text-sm">{{ $s['status'] }}: {{ $s['count'] }} / ৳{{ number_format($s['total'],2) }}</span>@endforeach
   </div>
   <div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="text-left border-b"><th class="py-2">Category</th><th>Status</th><th>Rows</th><th>Total</th></tr></thead><tbody>
    @foreach($report['not_in_csv']['by_category_status'] as $s)<tr class="border-b"><td class="py-2">{{ $s['category'] }}</td><td>{{ $s['status'] }}</td><td>{{ $s['count'] }}</td><td>৳{{ number_format($s['total'],2) }}</td></tr>@endforeach
   </tbody></table></div></div>
  <div><h4 class="font-semibold mb-2">CSV categories</h4><div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="text-left border-b"><th class="py-2">Category</th><th>Rows</th><th>Total</th></tr></thead><tbody>
   @foreach($report['csv']['sections'] as $s)<tr class="border-b"><td class="py-2">{{ $s['category'] }}</td><td>{{ $s['count'] }}</td><td>৳{{ number_format($s['total'],2) }}</td></tr>@endforeach
  </tbody></table></div></div>
  <div><h4 class="font-semibold mb-2">Current categories</h4><div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="text-left border-b"><th class="py-2">Category</th><th>Rows</th><th>Total</th><th>Would remove</th></tr></thead><tbody>
   @foreach($report['current']['categories'] as $s)<tr class="border-b"><td class="py-2">{{ $s['category'] }}</td><td>{{ $s['count'] }}</td><td>৳{{ number_format($s['total'],2) }}</td><td>{{ $s['would_remove_count'] }} / ৳{{ number_format($s['would_remove_total'],2) }}</td></tr>@endforeach
  </tbody></table></div></div>
  <div><h4 class="font-semibold mb-2">Payment method / account impact</h4><div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="text-left border-b"><th class="py-2">Method</th><th>CSV total</th><th>Account</th><th>Balance delta if applied</th></tr></thead><tbody>
   @foreach($report['methods'] as $m)<tr class="border-b"><td class="py-2">{{ $m['method'] }}</td><td>৳{{ number_format($m['total'],2) }}</td><td>{{ $m['account'] ?? 'Mapping needed' }}</td><td>৳{{ number_format($m['balance_delta'],2) }}</td></tr>@endforeach
  </tbody></table></div></div>
  <div><h4 class="font-semibold mb-2">Protected data (never touched)</h4><p class="text-sm text-gray-500">{{ collect($report['protected_table_counts'])->map(fn($v,$k)=>"$k: $v")->implode(' · ') }}</p></div>
 </div>
 @endif
</div>
@endsection
