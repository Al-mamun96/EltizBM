<?php
namespace Tests\Unit;
use App\Services\BusinessBackupService;
use App\Services\ExpenseReplacementApplyService;
use App\Services\ExpenseReplacementPreviewService;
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
}
