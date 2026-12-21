<?php
namespace Tests\Unit;
use App\Support\ProductSearch;
use PHPUnit\Framework\TestCase;

class ProductSearchTest extends TestCase
{
    private function product($name, $sku, $variants = [])
    {
        return (object) ['name' => $name, 'sku' => $sku, 'barcode' => null, 'variants' => $variants];
    }

    public function test_exact_sku_with_slash_ranks_highest(): void
    {
        $exact = $this->product('Al Baseet Arabian Jubba - White / 50', 'w50/21');
        $partial = $this->product('Al Baseet Arabian Jubba - White / 50', 'ALB-W50/21-X');
        $this->assertSame(1000, ProductSearch::score($exact, 'w50/21'));
        $this->assertGreaterThan(0, ProductSearch::score($partial, 'w50/21'));
        $this->assertGreaterThan(ProductSearch::score($partial, 'w50/21'), ProductSearch::score($exact, 'w50/21'));
    }

    public function test_sku_substring_and_separator_variants_match(): void
    {
        foreach (['ALB-W50/21', 'ALB-W-50/21', 'W 50/21', 'w5021'] as $sku) {
            $p = $this->product('Al Baseet Arabian Jubba - White / 50', $sku);
            $this->assertGreaterThan(0, ProductSearch::score($p, 'w50/21'), "SKU {$sku} should match w50/21");
        }
    }

    public function test_variant_sku_matches(): void
    {
        $p = $this->product('Al Baseet Arabian Jubba', 'ALB', [
            (object) ['name' => 'White / 50', 'sku' => 'w50/21', 'attributes' => null],
        ]);
        $this->assertSame(1000, ProductSearch::score($p, 'W50/21'));
    }

    public function test_name_tokens_still_match_and_unrelated_does_not(): void
    {
        $p = $this->product('Al Baseet Arabian Jubba - White / 52', 'ALB-W52');
        $this->assertGreaterThan(0, ProductSearch::score($p, 'baseet white 52'));
        $this->assertSame(0, ProductSearch::score($p, 'rayyan black'));
    }

    public function test_terms_include_sku_parts(): void
    {
        $this->assertContains('w50/21', ProductSearch::terms('w50/21'));
        $this->assertContains('w50', ProductSearch::terms('w50/21'));
        $this->assertContains('21', ProductSearch::terms('w50/21'));
    }
}
