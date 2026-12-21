<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ZipArchive;
class BusinessBackupService {
 private array $direct=['accounts','account_categories','activity_logs','attendance','attributes','bill_of_materials','brands','categories','customers','employees','employee_notifications','employee_payments','employee_salaries','facebook_product_mappings','material_purchases','orders','payroll_periods','products','production_entries','production_logs','production_rates','production_tasks','purchase_orders','shipments','stock_adjustments','tailoring_orders','tasks','transactions','users','vendors','warehouses','warehouse_stocks'];
 private array $children=[
  'product_variants'=>['products','product_id'],'order_items'=>['orders','order_id'],'purchase_order_items'=>['purchase_orders','purchase_order_id'],
  'attribute_values'=>['attributes','attribute_id'],'task_submissions'=>['production_tasks','production_task_id']];
 public static function sensitiveColumn(string $c): bool { return (bool)preg_match('/password|token|secret|api_?key|consumer_?key|credentials|remember|otp|private|payload|webhook/i',$c); }
 public function create(int $bizId,string $businessName): string {
  if(!class_exists(ZipArchive::class)) throw new \RuntimeException('ZipArchive extension is not available on server.');
  $dir=storage_path('app/backups'); if(!is_dir($dir))mkdir($dir,0775,true);
  $zipPath=$dir.'/business-'.$bizId.'-backup-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(4)).'.zip';
  $zip=new ZipArchive(); if($zip->open($zipPath,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)throw new \RuntimeException('Could not create backup zip.');
  $manifest=['generated_at'=>now()->toIso8601String(),'business_id'=>$bizId,'business_name'=>$businessName,'format'=>'CSV + JSON per table','secrets_excluded'=>true,'tables'=>[]];
  $tables=array_merge(['businesses'],$this->direct,array_keys($this->children));
  foreach($tables as $table){
   if(!Schema::hasTable($table))continue;
   $columns=array_values(array_filter(Schema::getColumnListing($table),fn($c)=>!self::sensitiveColumn($c)));
   $query=DB::table($table)->select($columns);
   if($table==='businesses')$query->where('id',$bizId);
   elseif(isset($this->children[$table])){[$parent,$fk]=$this->children[$table];$query->whereIn($fk,DB::table($parent)->where('business_id',$bizId)->select('id'));}
   elseif(Schema::hasColumn($table,'business_id'))$query->where('business_id',$bizId);
   else continue;
   if(Schema::hasColumn($table,'id'))$query->orderBy('id');
   $rows=$query->get()->map(fn($r)=>(array)$r)->all();
   $json=json_encode($rows,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
   $csv=$this->csv($columns,$rows);
   $zip->addFromString("data/$table.json",$json); $zip->addFromString("data/$table.csv",$csv);
   $manifest['tables'][$table]=['rows'=>count($rows),'columns'=>$columns,'json_sha256'=>hash('sha256',$json),'csv_sha256'=>hash('sha256',$csv)];
  }
  $manifest['excluded']=['passwords','tokens','API keys/secrets','integration credentials','Facebook encrypted payloads','sessions/cache/jobs'];
  $zip->addFromString('manifest.json',json_encode($manifest,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
  $zip->addFromString('README.txt',"Business data backup\nSecrets/passwords/tokens are excluded.\nVerify files using SHA-256 checksums in manifest.json.\n");
  $zip->close(); return $zipPath;
 }
 private function csv(array $columns,array $rows): string {
  $h=fopen('php://temp','r+'); fputcsv($h,$columns);
  foreach($rows as $row){$vals=[];foreach($columns as $c){$v=$row[$c]??null;$vals[]=is_array($v)||is_object($v)?json_encode($v):$v;}fputcsv($h,$vals);}
  rewind($h);$out=stream_get_contents($h);fclose($h);return $out;
 }
}
