<?php
namespace Tests\Unit;
use App\Services\BusinessBackupService;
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
}
