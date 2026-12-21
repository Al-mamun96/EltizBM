<?php

namespace Tests\Unit;

use App\Support\JubbaSkuAssignment;
use PHPUnit\Framework\TestCase;

class JubbaSkuAssignmentTest extends TestCase
{
    public function test_sku_formats(): void
    {
        $this->assertSame('W50/21', JubbaSkuAssignment::skuFor('al_baseet', 'White', '50/21'));
        $this->assertSame('B56/25', JubbaSkuAssignment::skuFor('al_baseet', 'Black', '56/25'));
        $this->assertSame('RC W50/21', JubbaSkuAssignment::skuFor('rayaan', 'White', '50/21'));
        $this->assertSame('RC C54/23', JubbaSkuAssignment::skuFor('rayaan', 'Cream', '54/23'));
        $this->assertSame('A52/22', JubbaSkuAssignment::skuFor('al_baseet', 'Ash', '52/22'));
    }

    public function test_parse_variation_names(): void
    {
        $this->assertSame(
            ['family' => 'al_baseet', 'colour' => 'White', 'size' => '50/21'],
            JubbaSkuAssignment::parse('Al Baseet Arabian Jubba White - 50 / 21')
        );
        $this->assertSame(
            ['family' => 'rayaan', 'colour' => 'Black', 'size' => '54/24'],
            JubbaSkuAssignment::parse('Rayaan Classic Shirt Collar Jubba Black - 54 / 24')
        );
    }

    public function test_out_of_scope_and_parent(): void
    {
        $this->assertNull(JubbaSkuAssignment::parse('AL Baseet & Rayaan Classic Mixed'));
        $this->assertNull(JubbaSkuAssignment::parse('Safa Wear Arabian Jubba White - 50 / 21'));
        $parent = JubbaSkuAssignment::parse('Al Baseet Arabian Jubba');
        $this->assertSame('al_baseet', $parent['family']);
        $this->assertNull($parent['colour']);
        $this->assertNull($parent['size']);
    }

    public function test_invalid_size_not_matched(): void
    {
        $p = JubbaSkuAssignment::parse('Al Baseet Arabian Jubba White - 50 / 25');
        $this->assertNull($p['size']); // 50/25 is not in the 13-size list
    }

    public function test_expected_combo_count(): void
    {
        $this->assertCount(13, JubbaSkuAssignment::SIZES);
        $this->assertCount(4, JubbaSkuAssignment::COLOURS);
    }
}
