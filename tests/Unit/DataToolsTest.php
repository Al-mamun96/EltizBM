<?php
namespace Tests\Unit;
use App\Services\BusinessBackupService;
use App\Services\ExpenseCategoryConversionService;
use App\Services\ExpenseDuplicateCleanupService;
use App\Services\ExpenseReplacementApplyService;
use App\Services\ExpenseReplacementPreviewService;
use App\Services\SimilarExpenseDuplicateReportService;
use App\Support\ExpenseCsvParser;
use PHPUnit\Framework\TestCase;
class DataToolsTest extends TestCase {
 public function test_parse_category_section_csv(): void {
  $csv="\"Expense by Category — Detailed\"\nPeriod,\"01 Jun 2026 - 21 Dec 2026\"\n\"Operating Expenses\",\"BDT 1,500.00\"\n\n\"=== Fabric === (2 transactions  |  BDT 1,500.00  |  100%)\"\n\"  Date\",\"  Title\",\"  Method\",\"  Reference\",\"  Amount (BDT)\"\n\"  12/06/2026\",\"  Kapor\",\"  Cash\",\"  —\",\"  1,000.00\"\n\"  12/06/2026\",\"  Kapor\",\"  Cash\",\"  —\",\"  1,000.00\"\n\"  \",\"  \",\"  \",\"  Subtotal\",\"  2,000.00\"\n";
  $r=ExpenseCsvParser::parse($csv);
  $this->assertSame('2026-06-01',$r['period']['from']); $this->assertSame('2026-12-21',$r['period']['to']);
  $this->assertSame(2,$r['count']); $this->assertSame(2000.0,$r['total']); $this->assertCount(1,$r['duplicates']);
 }
 public function test_wage_like_and_sensitive_columns(): void {
  $this->assertTrue(ExpenseCsvParser::wageLike('Partial Production'));
  $this->assertTrue(ExpenseCsvParser::wageLike('Worker salary'));
  $this->assertFalse(ExpenseCsvParser::wageLike('Fabric'));
  foreach(['password','api_token','consumer_secret','credentials','payload'] as $c)$this->assertTrue(BusinessBackupService::sensitiveColumn($c));
  $this->assertFalse(BusinessBackupService::sensitiveColumn('total'));
 }
 public function test_not_in_csv_is_exact_and_duplicate_aware(): void {
  $csv=[
   ['date'=>'2026-06-12','title'=>'Kapor','amount'=>1000],
   ['date'=>'2026-06-12','title'=>'Kapor','amount'=>1000],
  ];
  $current=[
   ['date'=>'2026-06-12','title'=>' kapor ','category'=>'Fabric','amount'=>1000,'method'=>'Cash','reference'=>null,'status'=>'would-remove','reason'=>'x'],
   ['date'=>'2026-06-12','title'=>'Kapor','category'=>'Fabric','amount'=>1000,'method'=>'Cash','reference'=>null,'status'=>'would-remove','reason'=>'x'],
   ['date'=>'2026-06-12','title'=>'Kapor','category'=>'Fabric','amount'=>1000,'method'=>'Cash','reference'=>null,'status'=>'would-remove','reason'=>'third copy has no CSV match'],
   ['date'=>'2026-06-13','title'=>'=Worker pay','category'=>'Salary & Wages','amount'=>500,'method'=>'Cash','reference'=>'EMPPAY-1','status'=>'protected-wage','reason'=>'wage protected'],
   ['date'=>'2026-06-14','title'=>'Courier','category'=>'Logistics','amount'=>200,'method'=>'Cash','reference'=>'COURIER-1','status'=>'protected-linked','reason'=>'linked protected'],
  ];
  $r=ExpenseReplacementPreviewService::buildNotInCsv($csv,$current);
  $this->assertSame(3,$r['count']); $this->assertSame(1700.0,$r['total']);
  $this->assertSame(['protected-linked','protected-wage','would-remove'],array_column($r['by_status'],'status'));
  $this->assertCount(3,$r['by_category_status']);
  $download=ExpenseReplacementPreviewService::notInCsvCsv($r);
  $this->assertStringContainsString('date,title,category,amount,method,reference,status,reason',$download);
  $this->assertStringContainsString("'=Worker pay",$download);
  $this->assertStringContainsString('protected-wage',$download);
 }
 public function test_apply_protection_rules(): void {
  $p=fn($row,$linked=false)=>ExpenseReplacementApplyService::protectionReason($row,$linked);
  $this->assertNotNull($p(['reference'=>'EMPPAY-9','title'=>'x','category'=>'Other']));
  $this->assertNotNull($p(['reference'=>null,'title'=>'x','category'=>'Other'],true));
  $this->assertNotNull($p(['reference'=>'TRANSFER-1','title'=>'x','category'=>'Other']));
  $this->assertNotNull($p(['reference'=>null,'title'=>'x','category'=>'Other','order_id'=>5]));
  $this->assertNotNull($p(['reference'=>'MAT-43','title'=>'x','category'=>'Materials']));
  $this->assertNotNull($p(['reference'=>'COURIER-12','title'=>'x','category'=>'Logistics / Delivery']));
  $this->assertNotNull($p(['reference'=>'TAILORING-3','title'=>'x','category'=>'Other']));
  $this->assertNotNull($p(['reference'=>null,'title'=>'x','category'=>'Salary & Wages']));
  $this->assertNotNull($p(['reference'=>null,'title'=>'x','category'=>'Partial Production']));
  $this->assertNotNull($p(['reference'=>null,'title'=>'Salary payment to Jumman','category'=>'Uncategorized']));
  $this->assertNotNull($p(['reference'=>null,'title'=>'Advance payment to Masum','category'=>'Uncategorized']));
  $this->assertNotNull($p(['reference'=>null,'title'=>'Production wage','category'=>'Uncategorized']));
  $this->assertNotNull($p(['reference'=>'CSVEXP-20261221-1-abc','title'=>'Kapor','category'=>'Fabric']));
  // Plain operating expenses stay removable, incl. generic Materials/courier titles.
  $this->assertNull($p(['reference'=>null,'title'=>'Kapor','category'=>'Fabric / Kapor']));
  $this->assertNull($p(['reference'=>null,'title'=>'Zipper','category'=>'Materials']));
  $this->assertNull($p(['reference'=>null,'title'=>'courier','category'=>'Logistics / Delivery']));
 }
 public function test_apply_plan_exact_match_and_idempotency(): void {
  $csv=[
   ['category'=>'Fabric','date'=>'2026-06-12','title'=>'Kapor','amount'=>1000],
   ['category'=>'Fabric','date'=>'2026-06-12','title'=>'Kapor','amount'=>1000],
   ['category'=>'Rent','date'=>'2026-06-30','title'=>'office rent','amount'=>9500],
   ['category'=>'Partial Production','date'=>'2026-07-23','title'=>'Paijama sewing','amount'=>16920],
  ];
  $current=[
   // Protected exact match: first Kapor CSV row skips.
   ['id'=>1,'date'=>'2026-06-12','title'=>' kapor ','amount'=>1000,'protected'=>true],
   // Removable exact match: deleted, second Kapor CSV row still imports.
   ['id'=>2,'date'=>'2026-06-12','title'=>'Kapor','amount'=>1000,'protected'=>false],
   ['id'=>3,'date'=>'2026-08-01','title'=>'Old expense','amount'=>500,'protected'=>false],
   ['id'=>4,'date'=>'2026-06-01','title'=>'Salary payment to Al Mamun','amount'=>14134,'protected'=>true],
  ];
  $plan=ExpenseReplacementApplyService::plan($csv,$current,[]);
  $this->assertSame([2,3],$plan['remove_ids']);
  $this->assertSame(1500.0,$plan['removed_total']);
  $this->assertCount(3,$plan['import']);
  $this->assertSame(27420.0,$plan['imported_total']);
  $this->assertSame(1,$plan['skipped_exact_protected']);
  $this->assertSame(0,$plan['skipped_already_imported']);
  $this->assertSame(2,$plan['protected_count']);
  // References are deterministic and unique per row index.
  $refs=array_column($plan['import'],'reference');
  $this->assertSame($refs,array_unique($refs));
  foreach($refs as $ref)$this->assertStringStartsWith('CSVEXP-20261221-',$ref);
  $this->assertSame($refs[0],ExpenseReplacementApplyService::referenceFor(2,$csv[1]));
  // Re-run: imported references exist and imported rows are protected,
  // so nothing is imported or removed again; exact protected still skips.
  $existing=array_flip(array_map(
   fn($i)=>ExpenseReplacementApplyService::referenceFor($i+1,$csv[$i]),array_keys($csv)));
  $rerunCurrent=[
   ['id'=>1,'date'=>'2026-06-12','title'=>'Kapor','amount'=>1000,'protected'=>true],
   ['id'=>4,'date'=>'2026-06-01','title'=>'Salary payment to Al Mamun','amount'=>14134,'protected'=>true],
   ['id'=>5,'date'=>'2026-06-12','title'=>'Kapor','amount'=>1000,'protected'=>true],
   ['id'=>6,'date'=>'2026-06-30','title'=>'office rent','amount'=>9500,'protected'=>true],
   ['id'=>7,'date'=>'2026-07-23','title'=>'Paijama sewing','amount'=>16920,'protected'=>true],
  ];
  $rerun=ExpenseReplacementApplyService::plan($csv,$rerunCurrent,$existing);
  $this->assertSame([],$rerun['remove_ids']);
  $this->assertCount(0,$rerun['import']);
  $this->assertSame(4,$rerun['skipped_count']);
 }

 public function test_exact_fabric_duplicate_cleanup_plan(): void {
  $imp=fn($id,$date,$title,$amount,$cat='Fabric / Kapor')=>['id'=>$id,'date'=>$date,'title'=>$title,'amount'=>$amount,'category'=>$cat,'reference'=>'CSVEXP-20261221-'.$id.'-abc'];
  $mat=fn($id,$date,$title,$amount,$ref,$cat='Fabric / Kapor')=>['id'=>$id,'date'=>$date,'title'=>$title,'amount'=>$amount,'category'=>$cat,'reference'=>$ref];
  $rows=[
   // The 5 approved exact duplicates (imported copy + kept MAT- original).
   $imp(101,'2026-06-12','Fabrics',84000,'Fabrics'), $mat(1,'2026-06-12','Arabian Micro Fabrics — Hanif Fabrics',84000,'MAT-2'),
   $imp(102,'2026-07-22','Sample kapor',1200), $mat(2,'2026-07-22','Sample Fabrics',1200,'MAT-24'),
   $imp(103,'2026-07-26','Kapor',101085), $mat(3,'2026-07-26','Jubba Fabrics — Hanif fabrics',101085,'MAT-26'),
   $imp(104,'2026-09-08','Jubba Fabrics #MAT-47',15800), $mat(4,'2026-09-08','Jubba Fabrics',15800,'MAT-47'),
   $imp(105,'2026-09-08','Panjabi Fabrics #MAT-48',69280), $mat(5,'2026-09-08','Panjabi Fabrics',69280,'MAT-48'),
   // Similar but NOT exact: must never match.
   $imp(106,'2026-07-02','Fabric',45465,'Fabrics'), $mat(6,'2026-07-02','JUBBA FABRICS — Hanif Fabrics',45500,'MAT-20'),
   $imp(107,'2026-06-22','Kapor sample',350), $mat(7,'2026-06-22','Sample Fabrics+Sota',1190,'MAT-7'),
   // Exact date+amount outside fabric scope: not approved, must not match.
   $imp(108,'2026-08-15','Pocketing 550/-',550), $mat(8,'2026-08-15','Thread',550,'MAT-36','Accessory (Zipper, Button...)'),
   $imp(109,'2026-06-27','Button',3500,'Accessory (Zipper, Button...)'), $mat(9,'2026-06-27','button',3500,'MAT-9','Accessory (Zipper, Button...)'),
   // Imported fabric row with no MAT- twin stays.
   $imp(110,'2026-11-02','dubi fabrics',45800),
  ];
  $plan=ExpenseDuplicateCleanupService::plan($rows);
  $this->assertSame(5,$plan['count']);
  $this->assertSame(271365.0,$plan['total']);
  $this->assertSame([101,102,103,104,105],array_column(array_column($plan['pairs'],'imported'),'id'));
  $this->assertSame(['MAT-2','MAT-24','MAT-26','MAT-47','MAT-48'],array_column(array_column($plan['pairs'],'kept'),'reference'));
  // Idempotent: after soft-deleting the imported copies, preview finds none.
  $remaining=array_values(array_filter($rows,fn($r)=>!in_array($r['id'],[101,102,103,104,105],true)));
  $rerun=ExpenseDuplicateCleanupService::plan($remaining);
  $this->assertSame(0,$rerun['count']); $this->assertSame(0.0,$rerun['total']);
  // Duplicate-aware: two imported copies, one MAT- row -> only one pair.
  $dup=ExpenseDuplicateCleanupService::plan([
   $imp(201,'2026-07-22','Sample kapor',1200),
   $imp(202,'2026-07-22','Sample kapor',1200),
   $mat(10,'2026-07-22','Sample Fabrics',1200,'MAT-24'),
  ]);
  $this->assertSame(1,$dup['count']);
  $this->assertSame(201,$dup['pairs'][0]['imported']['id']);
 }

 public function test_similar_fabric_duplicate_cleanup_plan(): void {
  $rows=[
   ['id'=>136,'date'=>'2026-07-02','title'=>'Fabric','amount'=>45465,'category'=>'Fabrics','reference'=>'CSVEXP-20261221-136-6f7ebaa506'],
   ['id'=>20,'date'=>'2026-07-02','title'=>'JUBBA FABRICS — Hanif Fabrics','amount'=>45500,'category'=>'Fabric / Kapor','reference'=>'MAT-20'],
   ['id'=>16,'date'=>'2026-06-22','title'=>'Kapor sample','amount'=>350,'category'=>'Fabric / Kapor','reference'=>'CSVEXP-20261221-16-340648479d'],
   ['id'=>7,'date'=>'2026-06-22','title'=>'Sample Fabrics+Sota (350+840)','amount'=>1190,'category'=>'Fabric / Kapor','reference'=>'MAT-7'],
   // Same reference prefix but changed title/amount must never pair.
   ['id'=>999,'date'=>'2026-07-02','title'=>'Fabric changed','amount'=>45465,'category'=>'Fabrics','reference'=>'CSVEXP-20261221-136-other'],
  ];
  $plan=ExpenseDuplicateCleanupService::similarPlan($rows);
  $this->assertSame(2,$plan['count']);
  $this->assertSame(45815.0,$plan['total']);
  $this->assertSame([136,16],array_column(array_column($plan['pairs'],'imported'),'id'));
  $this->assertSame(['MAT-20','MAT-7'],array_column(array_column($plan['pairs'],'kept'),'reference'));
  // Idempotent: imported copies gone -> 0.
  $remaining=array_values(array_filter($rows,fn($r)=>!in_array($r['id'],[136,16],true)));
  $rerun=ExpenseDuplicateCleanupService::similarPlan($remaining);
  $this->assertSame(0,$rerun['count']); $this->assertSame(0.0,$rerun['total']);
  // Missing MAT- original -> that pair does not form (apply guard aborts on 1).
  $missing=array_values(array_filter($rows,fn($r)=>$r['reference']!=='MAT-7'));
  $this->assertSame(1,ExpenseDuplicateCleanupService::similarPlan($missing)['count']);
 }
 public function test_similar_expense_duplicate_report_by_month(): void {
  $imp=fn($id,$date,$title,$amount,$cat)=>['id'=>$id,'date'=>$date,'title'=>$title,'amount'=>$amount,'category'=>$cat,'reference'=>'CSVEXP-20261221-'.$id.'-abc','order_id'=>null,'employee_linked'=>false];
  $orig=fn($id,$date,$title,$amount,$cat,$ref)=>['id'=>$id,'date'=>$date,'title'=>$title,'amount'=>$amount,'category'=>$cat,'reference'=>$ref,'order_id'=>null,'employee_linked'=>false];
  $rows=[
   // Exact MAT duplicate in June.
   $imp(101,'2026-06-27','Button',3500,'Accessory (Zipper, Button...)'),
   $orig(1,'2026-06-27','button',3500,'Accessory (Zipper, Button...)','MAT-9'),
   // Near: same date, 35 difference, similar title.
   $imp(102,'2026-07-02','Fabric',45465,'Fabrics'),
   $orig(2,'2026-07-02','JUBBA FABRICS — Hanif Fabrics',45500,'Fabric / Kapor','MAT-20'),
   // Near by title similarity with close amount (350 inside 1190 bill).
   $imp(103,'2026-06-22','Kapor sample',350,'Fabric / Kapor'),
   $orig(3,'2026-06-22','Sample Fabrics+Sota (350+840)',1190,'Fabric / Kapor','MAT-7'),
   // Same amount salary must NOT pair with unrelated import.
   $imp(104,'2026-12-09','Bobin opener',100,'Accessory (Zipper, Button...)'),
   $orig(4,'2026-12-09','Salary payment to Al Mamun',100,'Salary & Wages','EMPPAY-9'),
   // Same amount courier must NOT pair with unrelated import.
   $imp(105,'2026-09-14','Cutter 100',100,'Mechanichal'),
   $orig(5,'2026-09-14','Courier charge - Order #ORD-1',100,'Uncategorized','COURIER-1'),
   // Outside period ignored.
   $imp(106,'2027-01-05','Button',3500,'Accessory (Zipper, Button...)'),
   $orig(6,'2027-01-05','button',3500,'Accessory (Zipper, Button...)','MAT-99'),
   // Formula-injection title in an exact pair.
   $imp(107,'2026-08-10','=Pasting',6000,'Materials'),
   $orig(7,'2026-08-10','Pasting',6000,'Accessory (Zipper, Button...)','MAT-33'),
  ];
  $r=SimilarExpenseDuplicateReportService::build($rows);
  $this->assertSame(4,$r['count']);
  $this->assertSame(2,$r['exact_count']); $this->assertSame(9500.0,$r['exact_total']);
  $this->assertSame(2,$r['near_count']); $this->assertSame(45815.0,$r['near_total']);
  $byMonth=array_column($r['by_month'],null,'month');
  $this->assertSame(1,$byMonth['2026-06']['exact_count']);
  $this->assertSame(3500.0,$byMonth['2026-06']['exact_total']);
  $this->assertSame(1,$byMonth['2026-06']['near_count']);
  $this->assertSame(1,$byMonth['2026-07']['near_count']);
  $this->assertSame(45465.0,$byMonth['2026-07']['near_total']);
  $this->assertSame(0,$byMonth['2026-12']['count']);
  $this->assertSame(0,$byMonth['2026-09']['count']);
  $csv=SimilarExpenseDuplicateReportService::csv($r);
  $this->assertStringContainsString('month,match_type,date,imported_title,imported_category,imported_amount,imported_reference,original_title,original_category,original_amount,original_reference,amount_difference,reason',$csv);
  $this->assertStringContainsString('2026-06,exact,2026-06-27,Button',$csv);
  $this->assertStringContainsString("'=Pasting",$csv);
 }
 public function test_similar_duplicate_tick_selection_validation(): void {
  $report=['pairs'=>[
   ['match_type'=>'exact','imported'=>['reference'=>'CSVEXP-20261221-101-abc','amount'=>3500]],
   ['match_type'=>'near','imported'=>['reference'=>'CSVEXP-20261221-102-abc','amount'=>45465]],
  ]];
  // Ticked refs select only those pairs; duplicate ticks count once.
  $selected=SimilarExpenseDuplicateReportService::selectPairs($report,['CSVEXP-20261221-102-abc','CSVEXP-20261221-102-abc',' ']);
  $this->assertCount(1,$selected);
  $this->assertSame('near',$selected[0]['match_type']);
  $this->assertCount(2,SimilarExpenseDuplicateReportService::selectPairs($report,['CSVEXP-20261221-101-abc','CSVEXP-20261221-102-abc']));
  $this->assertSame([],SimilarExpenseDuplicateReportService::selectPairs($report,[]));
  // A ticked reference outside the current pair set is rejected.
  $this->expectException(\RuntimeException::class);
  SimilarExpenseDuplicateReportService::selectPairs($report,['CSVEXP-20261221-999-nope']);
 }

 public function test_expense_category_conversion_plan(): void {
  $row=fn($id,$cat,$amount,$ref=null,$catId=null)=>['id'=>$id,'category'=>$cat,'category_id'=>$catId,'amount'=>$amount,'reference'=>$ref];
  $rows=[
   $row(1,'Fabric / Kapor',100), $row(2,'Fabrics',50), $row(3,'Accessory (Zipper, Button...)',10),
   $row(4,'Materials',20), $row(5,'Partial Production',30), $row(6,'Marketing',40),
   $row(7,'Mechanichal',60), $row(8,'Utility',70),
   $row(9,'Logistics / Delivery',80), $row(10,'Transport',90), $row(11,'Packaging (Board, Poly...)',5),
   $row(12,null,15), $row(13,'Uncategorized',25), $row(14,'Other',35),
   $row(15,'Showroom Expense',100,null,90), $row(16,'Rent',200), $row(17,'Other Expense',300),
   // Salary stays separate: by category and by EMPPAY reference alike.
   $row(18,'Salary & Wages',1000,'EMPPAY-9'), $row(19,'Materials',500,'EMPPAY-9'),
   // Internal transfer leg (null category) is never recategorised.
   $row(20,null,700,'TRANSFER-123'),
   $row(21,'Mystery',999),
  ];
  $cats=[['id'=>90,'name'=>'Showroom Expense']];
  $plan=ExpenseCategoryConversionService::build($rows,$cats);
  $g=array_column($plan['groups'],null,'target');
  $this->assertSame(250.0,$g['Materials & Marketing']['total']);
  $this->assertSame(130.0,$g['Mechanical & Utility']['total']);
  $this->assertSame(250.0,$g['Transport/Logistic & Other']['total']);
  $this->assertSame(600.0,$g['Showroom Expense']['total']);
  // Existing Showroom row already in target; everything else converts.
  $this->assertSame(1,$plan['already_count']); $this->assertSame(100.0,$plan['already_total']);
  $this->assertSame(16,$plan['to_convert_count']);
  $this->assertSame(2,$plan['salary_count']); $this->assertSame(1500.0,$plan['salary_total']);
  $this->assertSame(1,$plan['transfer_count']);
  $this->assertSame(1,$plan['unmapped_count']);
  $this->assertSame('Mystery',$plan['unmapped'][0]['category']);
  // Idempotent: rows already in the four target categories convert 0.
  $done=[
   $row(1,'Materials & Marketing',250,null,91), $row(2,'Mechanical & Utility',130,null,92),
   $row(3,'Transport/Logistic & Other',250,null,93), $row(4,'Showroom Expense',600,null,90),
   $row(5,'Salary & Wages',1500,'EMPPAY-9'),
  ];
  $cats2=[['id'=>90,'name'=>'Showroom Expense'],['id'=>91,'name'=>'Materials & Marketing'],
   ['id'=>92,'name'=>'Mechanical & Utility'],['id'=>93,'name'=>'Transport/Logistic & Other']];
  $rerun=ExpenseCategoryConversionService::build($done,$cats2);
  $this->assertSame(0,$rerun['to_convert_count']);
  $this->assertSame(4,$rerun['already_count']);
  $this->assertSame(0,$rerun['unmapped_count']);
 }
}
