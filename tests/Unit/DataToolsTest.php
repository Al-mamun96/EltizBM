<?php
namespace Tests\Unit;
use App\Services\BusinessBackupService;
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
}
