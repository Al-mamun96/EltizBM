<?php

namespace Tests\Unit;

use App\Support\FamilyPriceUpdate;
use PHPUnit\Framework\TestCase;

class FamilyPriceUpdateTest extends TestCase
{
    public function test_targets(): void
    {
        $this->assertSame(1600, FamilyPriceUpdate::targetFor('al_baseet'));
        $this->assertSame(1800, FamilyPriceUpdate::targetFor('rayaan'));
        $this->assertSame(2000, FamilyPriceUpdate::targetFor('al_arab_elite'));
    }

    public function test_classify_families_and_variations(): void
    {
        $this->assertSame('al_baseet', FamilyPriceUpdate::classify('Al Baseet Arabian Jubba'));
        $this->assertSame('al_baseet', FamilyPriceUpdate::classify('Al Baseet Arabian Jubba White - 50 / 21'));
        $this->assertSame('al_baseet', FamilyPriceUpdate::classify('Al Baseet Shirt Collar Jubba Black - 54 / 24'));
        $this->assertSame('rayaan', FamilyPriceUpdate::classify('Rayaan Classic Shirt Collar Jubba Cream - 52 / 22'));
        $this->assertSame('al_arab_elite', FamilyPriceUpdate::classify('AL Arab Elite Arabian Jubba'));
        $this->assertSame('al_arab_elite', FamilyPriceUpdate::classify('AL Arab Elite Arabian Jubba Olive - 50 / 21'));
    }

    public function test_excludes_mixed_deep_and_others(): void
    {
        $this->assertNull(FamilyPriceUpdate::classify('AL Baseet & Rayaan Classic Mixed'));
        $this->assertNull(FamilyPriceUpdate::classify('AL Arab Elite Arabian Jubba Deep'));
        $this->assertNull(FamilyPriceUpdate::classify('AL Arab Elite Arabian Jubba Deep White - 50 / 21'));
        $this->assertNull(FamilyPriceUpdate::classify('Safa Wear Arabian Jubba White - 50 / 21'));
        $this->assertNull(FamilyPriceUpdate::classify('SULTAN PRIME ARABIAN THOBE White - 50 / 21'));
    }
}
