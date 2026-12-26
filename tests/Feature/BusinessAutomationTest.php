<?php

namespace Tests\Feature;

use App\Models\AccountCategory;
use App\Models\Business;
use App\Models\BusinessAutomation;
use App\Models\Employee;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessAutomationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $otherOwner;

    private string $token = 'eltiz_test-token-for-business-one';

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->ownerFor('One');
        $this->otherOwner = $this->ownerFor('Two');
    }

    private function ownerFor(string $name): User
    {
        $business = Business::create(['name' => $name, 'slug' => strtolower($name), 'trial_ends_at' => now()->addWeek()]);

        return User::create(['business_id' => $business->id, 'name' => $name, 'email' => strtolower($name).'@example.test',
            'password' => 'password', 'role' => 'owner', 'is_active' => true, 'is_approved' => true]);
    }

    private function configure(array $abilities = ['catalog:read']): BusinessAutomation
    {
        return BusinessAutomation::create(['business_id' => $this->owner->business_id, 'issued_by' => $this->owner->id,
            'enabled' => true, 'token_hash' => hash('sha256', $this->token), 'abilities' => $abilities]);
    }

    private function headers(?string $key = null): array
    {
        return array_filter(['Authorization' => 'Bearer '.$this->token, 'Idempotency-Key' => $key]);
    }

    private function product(User $owner): Product
    {
        return Product::create(['business_id' => $owner->business_id, 'name' => 'Fabric '.$owner->name,
            'slug' => 'fabric-'.$owner->id, 'sku' => 'FAB-'.$owner->id, 'type' => 'simple', 'price' => 116, 'cost_price' => 50,
            'stock' => 5, 'track_stock' => true, 'is_active' => true]);
    }

    private function expense(): array
    {
        $category = AccountCategory::firstOrCreate(['business_id' => $this->owner->business_id, 'name' => 'Rent', 'type' => 'expense']);

        return ['type' => 'expense', 'title' => 'Office rent', 'category_id' => $category->id, 'amount' => '5000.00',
            'transaction_date' => '2026-10-23', 'payment_method' => 'cash'];
    }

    public function test_owner_can_save_encrypted_secrets_and_blank_keeps_them(): void
    {
        $this->actingAs($this->owner)->post(route('settings.automation.update'), [
            'openrouter_api_key' => 'private-value-one', 'openrouter_model' => 'provider/model:free',
            'abilities' => ['catalog:read'], 'enabled' => 1, 'business_id' => $this->otherOwner->business_id,
        ])->assertRedirect(route('settings.automation'));
        $record = BusinessAutomation::firstOrFail();
        $this->assertSame($this->owner->business_id, $record->business_id);
        $this->assertSame('private-value-one', $record->secrets['openrouter_api_key']);
        $this->assertStringNotContainsString('private-value-one', $record->getRawOriginal('secrets'));
        $this->get(route('settings.automation'))->assertOk()->assertSee('Saved')->assertDontSee('private-value-one');
        $this->post(route('settings.automation.update'), ['openrouter_api_key' => '', 'enabled' => 0]);
        $this->assertSame('private-value-one', $record->fresh()->secrets['openrouter_api_key']);
        $this->post(route('settings.automation.update'), ['clear_secrets' => ['openrouter_api_key']]);
        $this->assertArrayNotHasKey('openrouter_api_key', $record->fresh()->secrets);
    }

    public function test_validation_never_flashes_secret_input(): void
    {
        $this->actingAs($this->owner)->post(route('settings.automation.update'), [
            'n8n_webhook_url' => 'http://unsafe.example', 'openrouter_api_key' => 'never-flash-me',
            'facebook_app_secret' => 'never-flash-this', 'abilities' => ['made-up'],
        ])->assertSessionHasErrors(['n8n_webhook_url', 'abilities.0'])
            ->assertSessionMissing('_old_input.openrouter_api_key')->assertSessionMissing('_old_input.facebook_app_secret');
        $this->assertDatabaseCount('business_automations', 0);
    }

    public function test_staff_cannot_read_or_change_credentials_even_with_settings_permission(): void
    {
        $this->owner->update(['role' => 'staff', 'permissions' => ['settings']]);
        $this->actingAs($this->owner)->get(route('settings.automation'))->assertForbidden();
        $this->post(route('settings.automation.update'), [])->assertForbidden();
        $this->post(route('settings.automation.token'))->assertForbidden();
        $this->delete(route('settings.automation.revoke'))->assertForbidden();
    }

    public function test_new_token_is_shown_once_hashed_and_can_be_rotated_and_revoked(): void
    {
        $this->configure();
        $response = $this->actingAs($this->owner)->post(route('settings.automation.token'))->assertOk();
        $token = $response->viewData('newToken');
        $record = BusinessAutomation::firstOrFail();
        $this->assertSame(hash('sha256', $token), $record->token_hash);
        $this->get(route('settings.automation'))->assertDontSee($token);
        $this->getJson('/api/v1/bot/health', $this->headers())->assertUnauthorized();
        $this->withToken($token)->getJson('/api/v1/bot/health')->assertOk();
        $this->delete(route('settings.automation.revoke'))->assertRedirect();
        $this->getJson('/api/v1/bot/health', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
    }

    public function test_settings_are_isolated_between_businesses(): void
    {
        $this->configure()->update(['settings' => ['facebook_page_id' => '123123123'], 'secrets' => ['telegram_bot_token' => 'private-token']]);
        $this->actingAs($this->otherOwner)->get(route('settings.automation'))->assertOk()->assertDontSee('123123123')->assertDontSee('private-token');
        $this->post(route('settings.automation.update'), ['facebook_page_id' => '555']);
        $this->assertSame('123123123', BusinessAutomation::where('business_id', $this->owner->business_id)->first()->settings['facebook_page_id']);
    }

    public function test_token_scope_ignores_supplied_business_id_and_denies_cross_business_product(): void
    {
        $this->configure();
        $own = $this->product($this->owner);
        $other = $this->product($this->otherOwner);
        $this->getJson('/api/v1/bot/products?business_id='.$this->otherOwner->business_id, $this->headers())
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
        $this->getJson('/api/v1/bot/products/'.$other->id, $this->headers())->assertNotFound();
        $this->getJson('/api/v1/bot/stock?product_id='.$other->id, $this->headers())->assertNotFound();
    }

    public function test_legacy_environment_token_is_not_allowed_to_choose_a_business(): void
    {
        config(['services.bot.token' => 'old-global-token', 'services.bot.business_id' => $this->owner->business_id]);
        $this->getJson('/api/v1/bot/health', ['Authorization' => 'Bearer old-global-token'])->assertUnauthorized();
        $this->getJson('/api/v1/bot/health')->assertUnauthorized();
    }

    public function test_disabled_token_or_inactive_issuer_cannot_access_api(): void
    {
        $record = $this->configure();
        $this->getJson('/api/v1/bot/health', $this->headers())->assertOk()->assertJsonPath('business_id', $this->owner->business_id);
        $record->update(['enabled' => false]);
        $this->getJson('/api/v1/bot/health', $this->headers())->assertUnauthorized();
        $record->update(['enabled' => true]);
        $this->owner->update(['is_active' => false]);
        $this->getJson('/api/v1/bot/health', $this->headers())->assertUnauthorized();
    }

    public function test_read_token_cannot_write_or_fetch_provider_credentials(): void
    {
        $this->configure();
        $this->postJson('/api/v1/bot/orders', [], $this->headers())->assertForbidden();
        $this->getJson('/api/v1/bot/reports/summary', $this->headers())->assertForbidden();
        $this->getJson('/api/v1/bot/automation/config', $this->headers())->assertForbidden();
    }

    public function test_explicit_credential_permission_only_returns_own_configuration(): void
    {
        $this->configure(['automation:read'])->update(['secrets' => ['openrouter_api_key' => 'my-secret']]);
        $response = $this->getJson('/api/v1/bot/automation/config', $this->headers())->assertOk()->assertJsonPath('credentials.openrouter_api_key', 'my-secret');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $response->assertJsonMissingPath('token_hash');
    }

    public function test_accounting_writes_replay_without_duplicate_and_reject_changed_request(): void
    {
        $this->configure(['transactions:write']);
        $data = $this->expense();
        $first = $this->postJson('/api/v1/bot/transactions', $data, $this->headers('expense-001'))->assertCreated();
        $this->postJson('/api/v1/bot/transactions', $data, $this->headers('expense-001'))->assertCreated()
            ->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('id', $first->json('id'));
        $data['amount'] = '6000.00';
        $this->postJson('/api/v1/bot/transactions', $data, $this->headers('expense-001'))->assertConflict();
        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_accounting_rejects_foreign_category_missing_key_and_fractional_poisha(): void
    {
        $this->configure(['transactions:write']);
        $data = $this->expense();
        $this->postJson('/api/v1/bot/transactions', $data, $this->headers())->assertUnprocessable();
        $data['category_id'] = AccountCategory::create(['business_id' => $this->otherOwner->business_id, 'name' => 'Rent', 'type' => 'expense'])->id;
        $this->postJson('/api/v1/bot/transactions', $data, $this->headers('expense-002'))->assertUnprocessable();
        $data = $this->expense();
        $data['amount'] = '1.005';
        $this->postJson('/api/v1/bot/transactions', $data, $this->headers('expense-003'))->assertUnprocessable();
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('bot_api_requests', 0);
    }

    public function test_orders_are_business_scoped_and_retries_only_deduct_stock_once(): void
    {
        $this->configure(['orders:write']);
        $product = $this->product($this->owner);
        $data = ['customer' => ['name' => 'Customer', 'phone' => '01700000000'],
            'items' => [['product_id' => $product->id, 'quantity' => 2]], 'source' => 'telegram'];
        $first = $this->postJson('/api/v1/bot/orders', $data, $this->headers('order-0001'))->assertCreated();
        $this->postJson('/api/v1/bot/orders', $data, $this->headers('order-0001'))->assertCreated()->assertJsonPath('order_number', $first->json('order_number'));
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('stock_adjustments', 1);
        $this->assertSame(3, $product->fresh()->stock);
        app(StockService::class)->restoreForOrder(Order::first()->load('items'));
        $this->assertSame(5, $product->fresh()->stock);
        $other = $this->product($this->otherOwner);
        $data['items'][0]['product_id'] = $other->id;
        $this->postJson('/api/v1/bot/orders', $data, $this->headers('order-0002'))->assertUnprocessable();
    }

    public function test_duplicate_order_lines_cannot_oversell_and_overpayment_is_rejected(): void
    {
        $this->configure(['orders:write']);
        $product = $this->product($this->owner);
        $data = ['customer' => ['name' => 'Customer', 'phone' => '01700000000'],
            'items' => [['product_id' => $product->id, 'quantity' => 3], ['product_id' => $product->id, 'quantity' => 3]]];
        $this->postJson('/api/v1/bot/orders', $data, $this->headers('order-0003'))->assertConflict();
        $data['items'] = [['product_id' => $product->id, 'quantity' => 1]];
        $data['paid_amount'] = 500;
        $this->postJson('/api/v1/bot/orders', $data, $this->headers('order-0004'))->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(5, $product->fresh()->stock);
    }

    public function test_rate_limits_are_independent_for_businesses_on_the_same_ip(): void
    {
        $this->configure();
        $secondToken = 'eltiz_other-business-token';
        BusinessAutomation::create(['business_id' => $this->otherOwner->business_id, 'issued_by' => $this->otherOwner->id,
            'enabled' => true, 'token_hash' => hash('sha256', $secondToken), 'abilities' => ['catalog:read']]);
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/v1/bot/health', $this->headers())->assertOk();
        }
        $this->getJson('/api/v1/bot/health', $this->headers())->assertStatus(429);
        $this->getJson('/api/v1/bot/health', ['Authorization' => 'Bearer '.$secondToken])->assertOk();
    }

    public function test_malformed_accounting_type_returns_validation_error_not_server_error(): void
    {
        $this->configure(['transactions:write']);
        $data = $this->expense();
        $data['type'] = ['expense'];
        $this->postJson('/api/v1/bot/transactions', $data, $this->headers('expense-malformed'))->assertUnprocessable();
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_historical_import_backdates_overrides_price_and_skips_duplicates(): void
    {
        $this->configure(['orders:write']);
        $hist = Product::create(['business_id' => $this->owner->business_id, 'name' => 'Historical Order',
            'slug' => 'historical-order', 'sku' => 'HIST', 'type' => 'simple', 'price' => 1, 'cost_price' => 0,
            'stock' => 100, 'track_stock' => true, 'is_active' => true]);
        $data = ['historical' => true, 'external_reference' => 'steadfast:327828150',
            'order_date' => '2026-12-01', 'status' => 'delivered', 'source' => 'manual',
            'customer' => ['name' => 'HIJBULLAH', 'phone' => '01609963200', 'address' => 'Rajbari'],
            'items' => [['product_id' => $hist->id, 'sku' => 'HIST', 'quantity' => 1, 'price' => 120]],
            'payment_method' => 'cod', 'paid_amount' => 120, 'shipping_charge' => 0, 'discount' => 0,
            'note' => 'Steadfast direct entry | Consignment ID: 327828150'];
        $first = $this->postJson('/api/v1/bot/orders', $data, $this->headers('steadfast-327828150'))
            ->assertCreated()->assertJsonPath('status', 'delivered')->assertJsonPath('total', 120)
            ->assertJsonPath('paid_amount', 120)->assertJsonPath('due_amount', 0)
            ->assertJsonPath('external_reference', 'steadfast:327828150');
        $order = Order::firstOrFail();
        $this->assertSame('2026-12-01', $order->created_at->toDateString());
        $this->assertSame(99, $hist->fresh()->stock);
        $this->assertDatabaseHas('transactions', ['order_id' => $order->id, 'amount' => 120,
            'transaction_date' => '2026-12-01 00:00:00']);
        // Same consignment under a new idempotency key: skipped, never overwritten.
        $data['paid_amount'] = 0;
        $this->postJson('/api/v1/bot/orders', $data, $this->headers('steadfast-327828150-retry'))
            ->assertConflict()->assertJsonPath('error.order_number', $first->json('order_number'));
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(120.0, (float) $order->fresh()->paid_amount);
        $this->assertSame(99, $hist->fresh()->stock);
    }

    public function test_historical_cancelled_order_deducts_no_stock_and_carries_no_due(): void
    {
        $this->configure(['orders:write']);
        $hist = Product::create(['business_id' => $this->owner->business_id, 'name' => 'Historical Order',
            'slug' => 'historical-order-2', 'sku' => 'HIST', 'type' => 'simple', 'price' => 1, 'cost_price' => 0,
            'stock' => 10, 'track_stock' => true, 'is_active' => true]);
        $this->postJson('/api/v1/bot/orders', ['historical' => true,
            'external_reference' => 'steadfast:111', 'order_date' => '2026-06-15', 'status' => 'cancelled',
            'customer' => ['name' => 'Customer', 'phone' => '01700000001'],
            'items' => [['sku' => 'HIST', 'quantity' => 1, 'price' => 1720]],
            'payment_method' => 'cod', 'paid_amount' => 0], $this->headers('steadfast-111'))
            ->assertCreated()->assertJsonPath('status', 'cancelled')->assertJsonPath('due_amount', 0);
        $this->assertSame(10, $hist->fresh()->stock);
        $this->assertDatabaseCount('stock_adjustments', 0);
    }

    public function test_historical_fields_require_flag_and_normal_orders_keep_catalogue_price(): void
    {
        $this->configure(['orders:write']);
        $product = $this->product($this->owner);
        $base = ['customer' => ['name' => 'Customer', 'phone' => '01700000000'],
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'price' => 1]]];
        $this->postJson('/api/v1/bot/orders', $base, $this->headers('hist-flag-1'))->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
        unset($base['items'][0]['price']);
        $this->postJson('/api/v1/bot/orders', $base, $this->headers('hist-flag-2'))
            ->assertCreated()->assertJsonPath('status', 'pending')->assertJsonPath('total', 116);
    }

    public function test_historical_reconcile_updates_total_paid_note_and_customer_without_deleting_history(): void
    {
        $this->configure(['orders:write']);
        $product = $this->product($this->owner); // price 116, stock 5
        $created = $this->postJson('/api/v1/bot/orders', [
            'customer' => ['name' => 'Customer', 'phone' => '01700000000'],
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'paid_amount' => 116, 'payment_method' => 'cod',
        ], $this->headers('reconcile-create'))->assertCreated();
        $number = $created->json('order_number');
        $order = Order::firstOrFail();
        $this->assertSame(4, $product->fresh()->stock);

        // Courier collected only 20 (delivery charge): total+paid align down.
        $payload = ['historical' => true, 'total' => 20, 'paid_amount' => 20,
            'status' => 'delivered', 'external_reference' => 'steadfast:999',
            'note' => 'Steadfast reconcile | Consignment ID: 999 | COD 20'];
        $this->patchJson('/api/v1/bot/orders/'.$number, $payload, $this->headers('reconcile-999'))
            ->assertOk()->assertJsonPath('total', 20)->assertJsonPath('paid_amount', 20)
            ->assertJsonPath('due_amount', 0)->assertJsonPath('payment_status', 'paid')
            ->assertJsonPath('status', 'delivered')->assertJsonPath('discount', 96)
            ->assertJsonPath('external_reference', 'steadfast:999')
            ->assertJsonPath('reconcile.paid_delta', -96);
        // Idempotent replay: no second adjustment.
        $this->patchJson('/api/v1/bot/orders/'.$number, $payload, $this->headers('reconcile-999'))
            ->assertOk()->assertHeader('Idempotency-Replayed', 'true');
        $order->refresh();
        $this->assertSame(116.0, (float) $order->subtotal); // items untouched
        $this->assertStringContainsString('Consignment ID: 999', $order->notes);
        $this->assertSame(4, $product->fresh()->stock);
        // Original income retained + reversal expense, nothing deleted.
        $this->assertDatabaseCount('transactions', 2);
        $this->assertDatabaseHas('transactions', ['order_id' => $order->id, 'type' => 'income', 'amount' => 116]);
        $this->assertDatabaseHas('transactions', ['order_id' => $order->id, 'type' => 'expense', 'amount' => 96]);
        $customer = \App\Models\Customer::firstOrFail();
        $this->assertSame(20.0, (float) $customer->total_purchase);
        $this->assertSame(0.0, (float) $customer->due_amount);
    }

    public function test_historical_reconcile_requires_flag_and_is_business_scoped(): void
    {
        $this->configure(['orders:write']);
        $product = $this->product($this->owner);
        $created = $this->postJson('/api/v1/bot/orders', [
            'customer' => ['name' => 'Customer', 'phone' => '01700000000'],
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ], $this->headers('reconcile-scope-create'))->assertCreated();
        $number = $created->json('order_number');
        $this->patchJson('/api/v1/bot/orders/'.$number, ['total' => 1], $this->headers('reconcile-noflag'))
            ->assertUnprocessable();
        $this->patchJson('/api/v1/bot/orders/ORD-NOPE', ['historical' => true, 'total' => 1],
            $this->headers('reconcile-404'))->assertNotFound();
        $this->patchJson('/api/v1/bot/orders/'.$number, ['historical' => true, 'paid_amount' => 9999],
            $this->headers('reconcile-overpay'))->assertUnprocessable();
        $this->assertSame(116.0, (float) Order::firstOrFail()->total);
    }

    public function test_bot_can_find_employee_and_record_payroll_payment(): void
    {
        $this->configure(['transactions:write']);
        $employee = Employee::create(['business_id' => $this->owner->business_id, 'name' => 'MD Kawsar Khan', 'status' => 'active']);
        Employee::create(['business_id' => $this->otherOwner->business_id, 'name' => 'MD Kawsar Khan', 'status' => 'active']);

        $this->getJson('/api/v1/bot/employees?search=Kawsar', $this->headers())
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $employee->id);

        $payload = ['type' => 'salary', 'amount' => '57465', 'payment_date' => '2026-10-31', 'payment_method' => 'cash'];
        $this->postJson("/api/v1/bot/employees/{$employee->id}/payments", $payload, $this->headers('payroll-kawsar-oct'))
            ->assertCreated()->assertJsonPath('employee_name', 'MD Kawsar Khan')->assertJsonPath('type', 'salary');
        // Idempotent replay does not duplicate.
        $this->postJson("/api/v1/bot/employees/{$employee->id}/payments", $payload, $this->headers('payroll-kawsar-oct'))->assertCreated();
        $this->assertDatabaseCount('employee_payments', 1);
        $this->assertDatabaseHas('transactions', ['title' => 'Salary payment to MD Kawsar Khan', 'amount' => 57465]);

        $this->getJson("/api/v1/bot/employees/{$employee->id}/payments?from=2026-10-01&to=2026-10-31", $this->headers())
            ->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/bot/employees/999999/payments', $payload, $this->headers('payroll-missing'))->assertNotFound();
    }

    public function test_bot_can_set_exact_stock_batch_with_guards_and_mirror(): void
    {
        $this->configure(['catalog:write']);
        $parent = Product::create(['business_id' => $this->owner->business_id, 'name' => 'Al Baseet Arabian Jubba Black',
            'slug' => 'baseet-black', 'sku' => 'B54/21', 'type' => 'variable', 'price' => 1600, 'stock' => 9,
            'track_stock' => false, 'is_active' => true]);
        $size = Product::create(['business_id' => $this->owner->business_id, 'name' => 'Al Baseet Arabian Jubba Black - 52 / 22',
            'slug' => 'baseet-black-52-22', 'sku' => 'B52/22', 'type' => 'simple', 'price' => 1600, 'stock' => 9,
            'track_stock' => false, 'is_active' => true]);
        ProductVariant::create(['product_id' => $parent->id, 'name' => '52 / 22', 'sku' => 'B52/22', 'price' => 1600, 'stock' => 9]);

        $payload = [
            'reason' => 'Stock count 2026-12-23',
            'items' => [
                ['product_id' => $size->id, 'expected_name' => 'Al Baseet Arabian Jubba Black - 52 / 22',
                    'expected_sku' => 'B52/22', 'stock' => 6, 'track_stock' => true,
                    'mirror' => ['parent_product_id' => $parent->id, 'expected_parent_name' => 'Al Baseet Arabian Jubba Black',
                        'variant_name' => '52 / 22', 'variant_sku' => 'B52/22',
                        'attributes' => ['Length' => '52', 'Chest' => '22']]],
                ['stock' => 4, 'create_product' => ['name' => 'Al Baseet Arabian Jubba Black - 54 / 21',
                    'sku' => 'B54/21-X', 'price' => 1600, 'clone_product_id' => $size->id],
                    'mirror' => ['parent_product_id' => $parent->id, 'variant_name' => '54 / 21',
                        'variant_sku' => 'B54/21-X', 'attributes' => ['Length' => '54', 'Chest' => '21']]],
            ],
            'parent_stock_updates' => [
                ['product_id' => $parent->id, 'expected_name' => 'Al Baseet Arabian Jubba Black', 'stock' => 10],
            ],
        ];
        $this->patchJson('/api/v1/bot/stock/batch', $payload, $this->headers('stock-batch-001'))
            ->assertOk()->assertJsonPath('updated_count', 2)->assertJsonPath('total_stock', 10)
            ->assertJsonPath('data.0.stock', 6)->assertJsonPath('data.1.created', true);
        $this->assertSame(6, $size->fresh()->stock);
        $this->assertTrue((bool) $size->fresh()->track_stock);
        $this->assertSame(10, $parent->fresh()->stock);
        $this->assertSame(6, ProductVariant::where('product_id', $parent->id)->where('name', '52 / 22')->value('stock'));
        $this->assertSame(4, ProductVariant::where('product_id', $parent->id)->where('name', '54 / 21')->value('stock'));
        $this->assertDatabaseHas('products', ['name' => 'Al Baseet Arabian Jubba Black - 54 / 21', 'stock' => 4, 'track_stock' => true]);

        // Replay is idempotent: no second created row, stock unchanged.
        $this->patchJson('/api/v1/bot/stock/batch', $payload, $this->headers('stock-batch-001'))->assertOk();
        $this->assertSame(1, Product::where('sku', 'B54/21-X')->count());
    }

    public function test_stock_batch_name_mismatch_changes_nothing_and_legacy_token_scope_works(): void
    {
        // Legacy trusted write token (orders:write, no catalog:write) may set stock.
        $this->configure(['orders:write']);
        $own = $this->product($this->owner);
        $other = $this->product($this->otherOwner);

        $this->patchJson('/api/v1/bot/stock/batch', ['items' => [
            ['product_id' => $own->id, 'expected_name' => 'Wrong Size Name', 'stock' => 0],
        ]], $this->headers('stock-batch-bad-name'))->assertUnprocessable();
        $this->assertSame(5, $own->fresh()->stock);

        $this->patchJson('/api/v1/bot/stock/batch', ['items' => [
            ['product_id' => $other->id, 'stock' => 0],
        ]], $this->headers('stock-batch-foreign'))->assertUnprocessable();
        $this->assertSame(5, $other->fresh()->stock);

        $this->patchJson('/api/v1/bot/stock/batch', ['items' => [
            ['product_id' => $own->id, 'expected_name' => $own->name, 'expected_sku' => $own->sku, 'stock' => 3],
        ]], $this->headers('stock-batch-ok'))->assertOk()->assertJsonPath('data.0.stock', 3);
        $this->assertSame(3, $own->fresh()->stock);
    }

    public function test_bot_product_delete_is_guarded_and_follows_safe_policy(): void
    {
        $this->configure(['catalog:write']);
        $own = $this->product($this->owner);
        $other = $this->product($this->otherOwner);
        $guard = ['expected_name' => $own->name, 'expected_sku' => $own->sku, 'confirmed' => true];

        // Stock on hand blocks deletion; nothing changes.
        $this->deleteJson("/api/v1/bot/products/{$own->id}", $guard, $this->headers('product-delete-stock'))
            ->assertUnprocessable()->assertJsonPath('error.code', 'blocked_stock');
        $this->assertNotNull($own->fresh());

        // Wrong name/SKU guard and foreign product are refused.
        $own->update(['stock' => 0]);
        $this->deleteJson("/api/v1/bot/products/{$own->id}",
            ['expected_name' => 'Wrong', 'expected_sku' => $own->sku, 'confirmed' => true],
            $this->headers('product-delete-mismatch'))->assertUnprocessable();
        $this->deleteJson("/api/v1/bot/products/{$other->id}",
            ['expected_name' => $other->name, 'expected_sku' => $other->sku, 'confirmed' => true],
            $this->headers('product-delete-foreign'))->assertNotFound();
        $this->assertNotNull($own->fresh());
        $this->assertNotNull($other->fresh());

        // No stock, no references: permanent delete; replay is idempotent.
        $this->deleteJson("/api/v1/bot/products/{$own->id}", $guard, $this->headers('product-delete-ok'))
            ->assertOk()->assertJsonPath('decision', 'deleted');
        $this->assertNull(Product::withTrashed()->find($own->id));
        $this->deleteJson("/api/v1/bot/products/{$own->id}", $guard, $this->headers('product-delete-ok'))
            ->assertOk()->assertJsonPath('decision', 'deleted');
    }
}
