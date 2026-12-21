<?php
namespace App\Services;
use App\Models\Account;
use App\Models\Transaction;
use App\Support\ExpenseCsvParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
class ExpenseReplacementPreviewService {
 public function preview(int $bizId,string $content): array {
  $csv=ExpenseCsvParser::parse($content);
  $from=$csv['period']['from']??'2026-06-01'; $to=$csv['period']['to']??'2026-12-21';
  $current=Transaction::where('business_id',$bizId)->where('type','expense')->whereBetween('transaction_date',[$from,$to])->with('category')->orderBy('transaction_date')->get();
  $employeeTxnIds=Schema::hasTable('employee_payments')?DB::table('employee_payments')->where('business_id',$bizId)->whereNotNull('transaction_id')->pluck('transaction_id')->flip():collect();
  $classify=function($t)use($employeeTxnIds){
   $ref=(string)$t->reference; $cat=$t->category?->name??'Uncategorized';
   if(str_starts_with($ref,'EMPPAY-')||$employeeTxnIds->has($t->id)||ExpenseCsvParser::wageLike($cat)) return 'protected_wage';
   if(str_starts_with($ref,'TRANSFER-')) return 'protected_transfer';
   if($t->order_id||str_starts_with($ref,'MAT-')||preg_match('/^(ORDER|TAILORING|STEADFAST|COURIER)-/i',$ref)) return 'protected_linked';
   return 'would_remove';
  };
  $groups=['would_remove'=>collect(),'protected_wage'=>collect(),'protected_transfer'=>collect(),'protected_linked'=>collect()];
  foreach($current as $t)$groups[$classify($t)]->push($t);
  $summarize=fn($g)=>['count'=>$g->count(),'total'=>round($g->sum('amount'),2)];
  $currentCats=$current->groupBy(fn($t)=>$t->category?->name??'Uncategorized')->map(fn($g,$name)=>['category'=>$name,'count'=>$g->count(),'total'=>round($g->sum('amount'),2),'would_remove_count'=>$g->filter(fn($t)=>$classify($t)==='would_remove')->count(),'would_remove_total'=>round($g->filter(fn($t)=>$classify($t)==='would_remove')->sum('amount'),2)])->values()->sortByDesc('total')->values()->all();
  $outside=Transaction::where('business_id',$bizId)->where('type','expense')->where(fn($q)=>$q->where('transaction_date','<',$from)->orWhere('transaction_date','>',$to));
  $csvOutside=array_values(array_filter($csv['rows'],fn($r)=>$r['date']<$from||$r['date']>$to));
  $currentKeys=$current->map(fn($t)=>implode('|',[$t->transaction_date->toDateString(),mb_strtolower(trim($t->title)),number_format($t->amount,2,'.','')]))->flip();
  $exactMatches=array_values(array_filter($csv['rows'],fn($r)=>$currentKeys->has(implode('|',[$r['date'],mb_strtolower(trim($r['title'])),number_format($r['amount'],2,'.','')]))));
  $accounts=Account::where('business_id',$bizId)->get();
  $methods=collect($csv['methods'])->map(function($m)use($accounts,$groups){
    $key=mb_strtolower($m['method']);
    $account=$accounts->first(fn($a)=>mb_strtolower($a->method)===$key||mb_strtolower($a->name)===$key);
    $removed=round($groups['would_remove']->filter(fn($t)=>mb_strtolower((string)$t->payment_method)===$key)->sum('amount'),2);
    return $m+['account'=>$account?->name,'mapping_needed'=>!$account,'current_would_remove_total'=>$removed,'balance_delta'=>round($removed-$m['total'],2)];
  })->all();
  $protectedCounts=[];
  foreach(['orders','order_items','employees','employee_payments','employee_salaries','payroll_periods','production_entries','production_logs','production_tasks','task_submissions','material_purchases'] as $table){
    if(!Schema::hasTable($table))continue;
    $q=DB::table($table);
    if(Schema::hasColumn($table,'business_id'))$q->where('business_id',$bizId);
    elseif($table==='order_items')$q->whereIn('order_id',DB::table('orders')->where('business_id',$bizId)->select('id'));
    elseif($table==='task_submissions')$q->whereIn('production_task_id',DB::table('production_tasks')->where('business_id',$bizId)->select('id'));
    $protectedCounts[$table]=$q->count();
  }
  return ['period'=>['from'=>$from,'to'=>$to],'csv'=>$csv,'current'=>['count'=>$current->count(),'total'=>round($current->sum('amount'),2),'categories'=>$currentCats],
   'would_remove'=>$summarize($groups['would_remove']),'protected'=>['wage'=>$summarize($groups['protected_wage']),'transfer'=>$summarize($groups['protected_transfer']),'linked'=>$summarize($groups['protected_linked'])],
   'kept_outside_period'=>['count'=>(clone $outside)->count(),'total'=>round((clone $outside)->sum('amount'),2)],
   'csv_outside_period'=>$csvOutside,'exact_matches'=>$exactMatches,'methods'=>$methods,'protected_table_counts'=>$protectedCounts,
   'net_expense_delta'=>round($csv['total']-$groups['would_remove']->sum('amount'),2),
   'warnings'=>array_filter([
     $csv['declared_total']!==null&&abs($csv['declared_total']-$csv['total'])>0.01?'CSV declared total does not match parsed rows.':null,
     count($csv['duplicates'])?count($csv['duplicates']).' exact duplicate row(s) inside CSV.':null,
     collect($csv['rows'])->where('wage_like',true)->count()?collect($csv['rows'])->where('wage_like',true)->count().' wage/production-like CSV row(s) need manual decision; employee wage payments are protected and will not be replaced.':null,
     collect($methods)->where('mapping_needed',true)->count()?'Some CSV payment methods have no matching account; mapping needed before apply.':null,
     'Preview only: no apply endpoint is enabled. Orders, employee/production wage payments and production data are never touched.',
   ])];
 }
}
