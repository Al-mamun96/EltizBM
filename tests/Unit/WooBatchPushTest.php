<?php

namespace Tests\Unit;

use App\Services\WooCommerceService;
use PHPUnit\Framework\TestCase;

class WooBatchPushTest extends TestCase
{
    public function test_batch_response_counts_success_and_per_item_errors(): void
    {
        [$ok, $errors] = WooCommerceService::parseBatchUpdateResponse([
            'update' => [
                ['id' => 761, 'sku' => 'W50/21'],
                ['id' => 1113, 'error' => ['code' => 'woocommerce_rest_product_invalid_sku', 'message' => 'SKU already exists']],
            ],
        ], [761, 1113]);

        $this->assertSame([761], $ok);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('1113', $errors[0]);
    }

    public function test_missing_batch_result_counts_as_failure(): void
    {
        [$ok, $errors] = WooCommerceService::parseBatchUpdateResponse(
            ['update' => [['id' => 1]]], [1, 2, 3]);
        $this->assertSame([1], $ok);
        $this->assertCount(2, $errors);
    }

    public function test_empty_batch_response_all_fail(): void
    {
        [$ok, $errors] = WooCommerceService::parseBatchUpdateResponse([], [5]);
        $this->assertSame([], $ok);
        $this->assertCount(1, $errors);
    }
}
