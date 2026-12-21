<?php
namespace Tests\Unit;
use App\Support\ProductFamily;
use PHPUnit\Framework\TestCase;

class ProductFamilyTest extends TestCase
{
    public function test_base_name_strips_variation_suffix_and_colour_size(): void
    {
        $this->assertSame('Al Baseet Arabian Jubba', ProductFamily::baseName('Al Baseet Arabian Jubba - White / 52'));
        $this->assertSame('Al Baseet Arabian Jubba', ProductFamily::baseName('Al Baseet Arabian Jubba Black'));
        $this->assertSame('Premium Panjabi', ProductFamily::baseName('Premium Panjabi Maroon 42'));
    }
    public function test_variation_label(): void
    {
        $this->assertSame('White · 52', ProductFamily::variationLabel('Al Baseet Jubba - White / 52'));
        $this->assertSame('', ProductFamily::variationLabel('Al Baseet Jubba'));
    }
    public function test_group_counts_variations_and_stock(): void
    {
        $mk = fn ($name, $stock, $price, $type = 'simple') => (object) [
            'name' => $name, 'stock' => $stock, 'current_price' => $price, 'type' => $type];
        $families = ProductFamily::group(collect([
            $mk('Al Baseet Jubba', 99, 2000, 'variable'),
            $mk('Al Baseet Jubba - White / 52', 5, 2000),
            $mk('Al Baseet Jubba - Black / 52', 0, 2000),
            $mk('Rayyan Classic Jubba - Ash / 54', 3, 2500),
        ]));
        $this->assertCount(2, $families);
        $this->assertSame(2, $families[0]['variation_count']);
        $this->assertSame(5, $families[0]['total_stock']); // parent not double-counted
        $this->assertSame(1, $families[0]['in_stock_count']);
    }
}
