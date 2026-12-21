<?php
namespace App\Support;
use Carbon\Carbon;
class ExpenseCsvParser {
 public static function parse(string $content): array {
  $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
  $lines = preg_split('/\r\n|\r|\n/', $content);
  $period=null;$declaredTotal=null;$category=null;$rows=[];$sections=[];$errors=[];
  foreach($lines as $i=>$line){
   if(trim($line)==='') continue;
   $cols=array_map(fn($v)=>trim((string)$v), str_getcsv($line));
   $first=$cols[0]??'';
   if($first==='Period' && isset($cols[1]) && preg_match('/(\d{2} \w{3} \d{4})\s*-\s*(\d{2} \w{3} \d{4})/',$cols[1],$m)){
     $period=['from'=>Carbon::createFromFormat('d M Y',$m[1])->toDateString(),'to'=>Carbon::createFromFormat('d M Y',$m[2])->toDateString()]; continue;
   }
   if(in_array($first,['Operating Expenses','Total Expenses'],true) && isset($cols[1])) $declaredTotal=self::amount($cols[1]);
   if(preg_match('/^=== (.+?) === \((\d+) transactions\s*\|\s*BDT ([\d,]+\.\d{2})/u',$first,$m)){
     $category=trim($m[1]); $sections[$category]=['category'=>$category,'declared_count'=>(int)$m[2],'declared_total'=>self::amount($m[3]),'count'=>0,'total'=>0.0]; continue;
   }
   if($first==='Date'||($cols[3]??'')==='Subtotal'||str_starts_with($first,'Production Wages')||str_starts_with($first,'GRAND TOTAL')||$first==='Expense by Category — Detailed') continue;
   if($category && count($cols)>=5 && preg_match('/^\d{2}\/\d{2}\/\d{4}$/',$first)){
     try{$date=Carbon::createFromFormat('d/m/Y',$first)->toDateString();}catch(\Throwable){$errors[]='Line '.($i+1).': invalid date';continue;}
     $amount=self::amount($cols[4]);
     $row=['category'=>$category,'date'=>$date,'title'=>$cols[1],'method'=>$cols[2],'reference'=>in_array($cols[3],['—','-',''],true)?null:$cols[3],'amount'=>$amount,'line'=>$i+1];
     $row['wage_like']=self::wageLike($category.' '.$row['title']);
     $rows[]=$row; $sections[$category]['count']++; $sections[$category]['total']=round($sections[$category]['total']+$amount,2);
   }
  }
  $total=round(array_sum(array_column($rows,'amount')),2);
  $seen=[];$duplicates=[];
  foreach($rows as $r){$k=implode('|',[$r['category'],$r['date'],mb_strtolower($r['title']),mb_strtolower($r['method']),number_format($r['amount'],2,'.','')]); if(isset($seen[$k]))$duplicates[]=$r+['duplicate_of_line'=>$seen[$k]]; else $seen[$k]=$r['line'];}
  return ['period'=>$period,'declared_total'=>$declaredTotal,'total'=>$total,'count'=>count($rows),'rows'=>$rows,'sections'=>array_values($sections),'duplicates'=>$duplicates,'errors'=>$errors,
   'methods'=>collect($rows)->groupBy(fn($r)=>mb_strtolower($r['method']))->map(fn($g)=>['method'=>$g[0]['method'],'count'=>$g->count(),'total'=>round($g->sum('amount'),2)])->values()->all()];
 }
 public static function amount(string $v): float { return round((float)str_replace([',','BDT',' '],'',$v),2); }
 public static function wageLike(string $s): bool { return (bool)preg_match('/wage|salary|labou?r|worker|employee|staff pay|beton|বেতন|মজুরি|partial production/i',$s); }
}
