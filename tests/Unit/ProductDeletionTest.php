<?php

namespace Tests\Unit;

use App\Support\ProductDeletion;
use PHPUnit\Framework\TestCase;

class ProductDeletionTest extends TestCase
{
    public function test_no_stock_no_references_can_delete(): void
    {
        $this->assertSame('delete', ProductDeletion::decide(0, [
            'order_items' => 0, 'transactions' => 0, 'woo_linked' => 0,
        ]));
    }

    public function test_references_archive_instead(): void
    {
        $this->assertSame('archive', ProductDeletion::decide(0, ['order_items' => 2]));
        $this->assertSame('archive', ProductDeletion::decide(0, ['stock_adjustments' => 1]));
        $this->assertSame('archive', ProductDeletion::decide(0, ['woo_linked' => 1]));
    }

    public function test_stock_blocks_even_without_references(): void
    {
        $this->assertSame('blocked_stock', ProductDeletion::decide(3, []));
        $this->assertSame('blocked_stock', ProductDeletion::decide(1, ['order_items' => 5]));
    }

    public function test_reasons_only_for_existing_references(): void
    {
        $reasons = ProductDeletion::reasons(['order_items' => 2, 'purchase_items' => 0, 'woo_linked' => 1]);
        $this->assertCount(2, $reasons);
        $this->assertStringContainsString('2 order item(s)', $reasons[0]);
    }
}
