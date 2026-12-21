<?php
namespace Tests\Unit;
use App\Services\WooCommerceService;
use PHPUnit\Framework\TestCase;
class WooPriceFieldsTest extends TestCase
{
    public function test_sale_price_is_effective_and_regular_preserved(): void
    {
        $wp = ['regular_price' => '2500', 'sale_price' => '2000', 'price' => '2000'];
        $this->assertSame(['price' => 2500.0, 'sale_price' => 2000.0], WooCommerceService::wooPriceFields($wp));
        $this->assertSame(2000.0, WooCommerceService::effectivePrice($wp));
    }
    public function test_no_sale_uses_regular(): void
    {
        $wp = ['regular_price' => '2500', 'sale_price' => '', 'price' => '2500'];
        $this->assertSame(['price' => 2500.0, 'sale_price' => null], WooCommerceService::wooPriceFields($wp));
        $this->assertSame(2500.0, WooCommerceService::effectivePrice($wp));
    }
    public function test_only_effective_price_falls_back(): void
    {
        $wp = ['regular_price' => '', 'sale_price' => '', 'price' => '1800'];
        $this->assertSame(['price' => 1800.0, 'sale_price' => null], WooCommerceService::wooPriceFields($wp));
    }
    public function test_sale_not_below_regular_is_dropped(): void
    {
        $wp = ['regular_price' => '2000', 'sale_price' => '2000', 'price' => '2000'];
        $this->assertSame(['price' => 2000.0, 'sale_price' => null], WooCommerceService::wooPriceFields($wp));
    }
    public function test_pull_then_diff_effective_matches_current_price(): void
    {
        // After pull, ERP current_price = sale_price ?? price must equal
        // the Woo effective price diff compares against.
        foreach ([
            ['regular_price'=>'2500','sale_price'=>'2000','price'=>'2000'],
            ['regular_price'=>'2500','sale_price'=>'','price'=>'2500'],
            ['regular_price'=>'','sale_price'=>'1500','price'=>'1500'],
        ] as $wp) {
            $f = WooCommerceService::wooPriceFields($wp);
            $current = $f['sale_price'] ?? $f['price'];
            $this->assertSame(WooCommerceService::effectivePrice($wp), $current);
        }
    }
}
