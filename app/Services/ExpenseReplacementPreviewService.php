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
   if(str_starts_with($ref,'EMPPAY-')) return 'protected_wage';
   if($employeeTxnIds->has($t->id)) return 'protected_wage';
   if(ExpenseCsvParser::wageLike($cat)) return 'protected_wage';
   if(str_starts_with($ref,'TRANSFER-')) return 'protected_transfer';
   if($t->order_id||str_starts_with($ref,'MAT-')||preg_match('/^(ORDER|TAILORING|STEADFAST|COURIER)-/i',$ref)) return 'protected_linked';
   return 'would_remove';
  };
  $reason=function($t)use($employeeTxnIds,$classify){
   $ref=(string)$t->reference; $cat=$t->category?->name??'Uncategorized';
   if(str_starts_with($ref,'EMPPAY-')) return 'Employee wage payment reference (EMPPAY-) is protected';
   if($employeeTxnIds->has($t->id)) return 'Linked to an employee payment; wage payment is protected';
   if(ExpenseCsvParser::wageLike($cat)) return 'Wage/production-like category is protected';
   if(str_starts_with($ref,'TRANSFER-')) return 'Account transfer is protected';
   if($t->order_id) return 'Linked to an order; order data is protected';
   if(str_starts_with($ref,'MAT-')) return 'Linked to a material purchase (MAT-); production/material data is protected';
   if(preg_match('/^(ORDER|TAILORING|STEADFAST|COURIER)-/i',$ref)) return 'Linked operational reference is protected';
   return 'No exact CSV match and no wage/link protection; would be removed if replacement is approved';
  };
  $groups=['would_remove'=>collect(),'protected_wage'=>collect(),'protected_transfer'=>collect(),'protected_linked'=>collect()];
  foreach($current as $t)$groups[$classify($t)]->push($t);
  $summarize=fn($g)=>['count'=>$g->count(),'total'=>round($g->sum('amount'),2)];
  $currentCats=$current->groupBy(fn($t)=>$t->category?->name??'Uncategorized')->map(fn($g,$name)=>['category'=>$name,'count'=>$g->count(),'total'=>round($g->sum('amount'),2),'would_remove_count'=>$g->filter(fn($t)=>$classify($t)==='would_remove')->count(),'would_remove_total'=>round($g->filter(fn($t)=>$classify($t)==='would_remove')->sum('amount'),2)])->values()->sortByDesc('total')->values()->all();
  $outside=Transaction::where('business_id',$bizId)->where('type','expense')->where(fn($q)=>$q->where('transaction_date','<',$from)->orWhere('transaction_date','>',$to));
  $csvOutside=array_values(array_filter($csv['rows'],fn($r)=>$r['date']<$from||$r['date']>$to));
  $currentKeys=$current->map(fn($t)=>implode('|',[$t->transaction_date->toDateString(),mb_strtolower(trim($t->title)),number_format($t->amount,2,'.','')]))->flip();
  $exactMatches=array_values(array_filter($csv['rows'],fn($r)=>$currentKeys->has(implode('|',[$r['date'],mb_strtolower(trim($r['title'])),number_format($r['amount'],2,'.','')]))));
  $currentRows=$current->map(function($t)use($classify,$reason){
   $status=$classify($t);
   return ['date'=>$t->transaction_date->toDateString(),'title'=>$t->title,'category'=>$t->category?->name??'Uncategorized',
    'amount'=>round((float)$t->amount,2),'method'=>$t->payment_method,'reference'=>$t->reference,
    'status'=>str_replace('_','-',$status==='protected_transfer'?'protected_linked':$status),'reason'=>$reason($t)];
  })->all();
  $notInCsv=self::buildNotInCsv($csv['rows'],$currentRows);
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
   'csv_outside_period'=>$csvOutside,'exact_matches'=>$exactMatches,'not_in_csv'=>$notInCsv,'methods'=>$methods,'protected_table_counts'=>$protectedCounts,
   'net_expense_delta'=>round($csv['total']-$groups['would_remove']->sum('amount'),2),
   'warnings'=>array_filter([
     $csv['declared_total']!==null&&abs($csv['declared_total']-$csv['total'])>0.01?'CSV declared total does not match parsed rows.':null,
     count($csv['duplicates'])?count($csv['duplicates']).' exact duplicate row(s) inside CSV.':null,
     collect($csv['rows'])->where('wage_like',true)->count()?collect($csv['rows'])->where('wage_like',true)->count().' wage/production-like CSV row(s) need manual decision; employee wage payments are protected and will not be replaced.':null,
     collect($methods)->where('mapping_needed',true)->count()?'Some CSV payment methods have no matching account; mapping needed before apply.':null,
     'Preview only: no data was changed. Apply protects salary, advance, production wages, order-linked and material-linked rows; orders, employee payments and production data are never touched.',
   ])];
 }

 public static function exactKey(array $r): string {
  return implode('|',[$r['date'],mb_strtolower(trim((string)$r['title'])),number_format((float)$r['amount'],2,'.','')]);
 }
 public static function buildNotInCsv(array $csvRows,array $currentRows): array {
  $available=[];
  foreach($csvRows as $r){$k=self::exactKey($r);$available[$k]=($available[$k]??0)+1;}
  $rows=[];
  foreach($currentRows as $r){
   $k=self::exactKey($r);
   if(($available[$k]??0)>0){$available[$k]--;continue;}
   $rows[]=$r;
  }
  $byStatus=collect($rows)->groupBy('status')->map(fn($g,$status)=>['status'=>$status,'count'=>$g->count(),'total'=>round($g->sum('amount'),2)])
   ->values()->sortBy('status')->values()->all();
  $byCategoryStatus=collect($rows)->groupBy(fn($r)=>$r['category'].'|'.$r['status'])
   ->map(fn($g)=>['category'=>$g[0]['category'],'status'=>$g[0]['status'],'count'=>$g->count(),'total'=>round($g->sum('amount'),2)])
   ->values()->sortBy([['category','asc'],['status','asc']])->values()->all();
  return ['count'=>count($rows),'total'=>round(array_sum(array_column($rows,'amount')),2),
   'by_status'=>$byStatus,'by_category_status'=>$byCategoryStatus,'rows'=>$rows];
 }
 public static function notInCsvCsv(array $notInCsv): string {
  $stream=fopen('php://temp','r+');
  // BOM helps Excel render Bangla titles correctly.
  fwrite($stream,"\xEF\xBB\xBF");
  fputcsv($stream,['date','title','category','amount','method','reference','status','reason']);
  foreach($notInCsv['rows']??[] as $r){
   fputcsv($stream,[$r['date'],self::csvSafe($r['title']),self::csvSafe($r['category']),number_format((float)$r['amount'],2,'.',''),
    self::csvSafe($r['method']??''),self::csvSafe($r['reference']??''),$r['status'],self::csvSafe($r['reason'])]);
  }
  rewind($stream); $csv=stream_get_contents($stream); fclose($stream);
  return $csv;
 }
 private static function csvSafe($value): string {
  $value=(string)($value??'');
  return preg_match('/^[=+\-@\t\r]/',$value)?"'".$value:$value;
 }
}
