<?php
namespace Tests\Unit;
use App\Models\Order;
use PHPUnit\Framework\TestCase;
class OrderSteadfastVisibilityTest extends TestCase
{
    public function test_pos_orders_cannot_be_sent_to_steadfast(): void
    {
        $this->assertFalse((new Order(['source' => 'pos', 'order_number' => 'POS-2612-001']))->canSendToSteadfast());
        $this->assertFalse((new Order(['source' => 'manual', 'order_number' => 'POS-2612-002']))->canSendToSteadfast());
    }
    public function test_custom_web_and_connector_orders_can_be_sent(): void
    {
        foreach ([['manual','ORD-2612-001'],['woocommerce','WOO-2612-001'],['messenger','ORD-ABC123']] as [$s,$n]) {
            $this->assertTrue((new Order(['source' => $s, 'order_number' => $n]))->canSendToSteadfast());
        }
    }
}
