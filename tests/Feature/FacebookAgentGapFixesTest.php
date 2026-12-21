<?php

namespace Tests\Feature;

use App\Jobs\NotifyN8nFacebookEvent;
use App\Models\Business;
use App\Models\BusinessAutomation;
use App\Models\FacebookInboxEvent;
use App\Models\FacebookProductMapping;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\FacebookAutomaticReply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class FacebookAgentGapFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Product $product;

    private ProductVariant $black42;

    private ProductVariant $white42;

    private string $token = 'gap-test-token';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.facebook.client_secret' => 'secret', 'services.facebook.version' => 'v24.0',
            'services.facebook.webhook_verify_token' => str_repeat('v', 40)]);
        $b = Business::create(['name' => 'Leen', 'slug' => 'leen-gap', 'trial_ends_at' => now()->addWeek()]);
        $this->owner = User::create(['business_id' => $b->id, 'name' => 'Owner', 'email' => 'gap@test.example',
            'password' => 'password', 'role' => 'owner', 'is_active' => true, 'is_approved' => true]);
        BusinessAutomation::create([
            'business_id' => $b->id, 'issued_by' => $this->owner->id, 'enabled' => true,
            'token_hash' => hash('sha256', $this->token),
            'abilities' => ['catalog:read', 'orders:write', 'automation:write', 'facebook:send'],
            'settings' => ['facebook_page_id' => '1234', 'facebook_receive_enabled' => true,
                'n8n_webhook_url' => 'https://n8n.example/webhook/eltiz'],
            'secrets' => ['facebook_page_token' => 'page-secret', 'n8n_webhook_secret' => 'push-secret'],
        ]);
        $this->product = Product::create(['business_id' => $b->id, 'name' => 'Premium Panjabi', 'slug' => 'premium-panjabi',
            'sku' => 'PP', 'price' => 2500, 'cost_price' => 1200, 'stock' => 20, 'low_stock_alert' => 3,
            'is_active' => true, 'track_stock' => true]);
        $this->black42 = ProductVariant::create(['product_id' => $this->product->id, 'name' => 'Black 42', 'sku' => 'PP-BLK-42',
            'price' => 2500, 'stock' => 2, 'attributes' => ['colour' => 'Black', 'size' => '42']]);
        $this->white42 = ProductVariant::create(['product_id' => $this->product->id, 'name' => 'White 42', 'sku' => 'PP-WHT-42',
            'price' => 2400, 'stock' => 0, 'attributes' => ['colour' => 'White', 'size' => '42']]);
        Http::preventStrayRequests();
    }

    private function enableVariantStock(): void
    {
        $this->product->update(['track_variant_stock' => true, 'stock' => 2]);
        $this->product->refresh();
    }

    private function event(string $text, string $kind = 'message', array $payload = []): FacebookInboxEvent
    {
        return FacebookInboxEvent::create([
            'business_id' => $this->owner->business_id, 'page_id' => '1234',
            'sender_hash' => hash('sha256', '999'),
            'event_key' => bin2hex(random_bytes(32)), 'kind' => $kind, 'status' => 'handover',
            'payload' => array_merge(['sender_id' => '999', 'external_id' => $kind === 'comment' ? '1234_555' : 'mid-'.bin2hex(random_bytes(4)),
                'text' => $text, 'post_id' => '1234_777', 'occurred_at' => now()->timestamp], $payload),
        ]);
    }

    private function mapping(): FacebookProductMapping
    {
        return FacebookProductMapping::create(['business_id' => $this->owner->business_id, 'page_id' => '1234',
            'source_type' => 'post', 'external_id' => '1234_777', 'product_id' => $this->product->id, 'auto_reply' => true]);
    }

    // ---- Gap 1: variant stock opt-in ----

    public function test_variant_stock_is_product_level_until_owner_opts_in(): void
    {
        $this->withToken($this->token)->getJson('/api/v1/bot/stock?variant_id='.$this->black42->id)
            ->assertOk()->assertJson(['stock' => 20, 'track_variant_stock' => false, 'stock_status' => 'in_stock']);

        $this->enableVariantStock();
        $this->withToken($this->token)->getJson('/api/v1/bot/stock?variant_id='.$this->black42->id)
            ->assertOk()->assertJson(['stock' => 2, 'track_variant_stock' => true, 'stock_status' => 'low_stock']);
        $this->withToken($this->token)->getJson('/api/v1/bot/stock?variant_id='.$this->white42->id)
            ->assertOk()->assertJson(['stock' => 0, 'in_stock' => false, 'stock_status' => 'out_of_stock']);
    }

    public function test_stock_lookup_by_sku_and_size_colour(): void
    {
        $this->enableVariantStock();
        $this->withToken($this->token)->getJson('/api/v1/bot/stock?sku=PP-BLK-42')
            ->assertOk()->assertJson(['variant_id' => $this->black42->id, 'stock' => 2]);
        $this->withToken($this->token)->getJson('/api/v1/bot/stock?product_id='.$this->product->id.'&size=42&colour=Black')
            ->assertOk()->assertJson(['variant_id' => $this->black42->id]);
        // Ambiguous size alone matches two variants: fail closed.
        $this->withToken($this->token)->getJson('/api/v1/bot/stock?product_id='.$this->product->id.'&size=42')
            ->assertNotFound();
        $this->withToken($this->token)->getJson('/api/v1/bot/stock?size=42')->assertUnprocessable();
    }

    public function test_bot_order_requires_and_deducts_variant_stock(): void
    {
        $this->enableVariantStock();
        $body = ['customer' => ['name' => 'A', 'phone' => '01700000000'],
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]]];
        $this->withToken($this->token)->postJson('/api/v1/bot/orders', $body, ['Idempotency-Key' => 'gap-order-1'])
            ->assertUnprocessable()->assertJsonPath('error.code', 'variant_required');

        $body['items'][0]['variant_id'] = $this->white42->id;
        $this->withToken($this->token)->postJson('/api/v1/bot/orders', $body, ['Idempotency-Key' => 'gap-order-2'])
            ->assertStatus(409)->assertJsonPath('error.code', 'out_of_stock');

        $body['items'][0]['variant_id'] = $this->black42->id;
        $this->withToken($this->token)->postJson('/api/v1/bot/orders', $body, ['Idempotency-Key' => 'gap-order-3'])
            ->assertCreated();
        $this->assertSame(1, (int) $this->black42->fresh()->stock);
        $this->assertSame(1, (int) $this->product->fresh()->stock, 'product stock stays the variant sum');
    }

    public function test_owner_can_set_variant_stock_from_product_page(): void
    {
        $this->enableVariantStock();
        $this->actingAs($this->owner)
            ->post(route('products.variants.stock', [$this->product, $this->white42->id]), ['stock' => 7])
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSame(7, (int) $this->white42->fresh()->stock);
        $this->assertSame(9, (int) $this->product->fresh()->stock);
    }

    // ---- Gap 4: catalog API ----

    public function test_catalog_search_pagination_and_updated_since(): void
    {
        Product::create(['business_id' => $this->owner->business_id, 'name' => 'Other', 'slug' => 'other-gap',
            'price' => 100, 'stock' => 1, 'is_active' => true, 'track_stock' => true]);

        // Variant term finds the parent product.
        $this->withToken($this->token)->getJson('/api/v1/bot/products?search=PP-BLK')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->product->id)
            ->assertJsonMissing(['cost_price' => 1200]);

        $page = $this->withToken($this->token)->getJson('/api/v1/bot/products?per_page=1&page=2')->assertOk()->json();
        $this->assertSame(2, $page['meta']['total']);
        $this->assertFalse($page['meta']['has_more']);
        $this->assertArrayHasKey('stock_status', $page['data'][0]);
        $this->assertArrayHasKey('updated_at', $page['data'][0]);

        $this->withToken($this->token)->getJson('/api/v1/bot/products?updated_since=not-a-date')->assertUnprocessable();
        $this->withToken($this->token)->getJson('/api/v1/bot/products?updated_since='.urlencode(now()->addDay()->toIso8601String()))
            ->assertOk()->assertJsonCount(0, 'data');
    }

    // ---- Gap 2: auto-reply intents ----

    public function test_auto_reply_natural_intents(): void
    {
        $this->enableVariantStock();
        $this->mapping();
        $svc = app(FacebookAutomaticReply::class);
        $p = $this->product->fresh()->load('variants');

        $this->assertStringContainsString('2,500.00', $svc->buildReply($p, 'dam koto bhai?'));
        $black = $svc->buildReply($p, 'black 42 ache?');
        $this->assertStringContainsString('Black 42', $black);
        $this->assertStringContainsString('limited', $black);
        $this->assertStringNotContainsString('2', str_replace('42', '', $black), 'exact stock count must not leak');
        $this->assertStringContainsString('White 42', $svc->buildReply($p, '42 size ache?'));
        $this->assertStringContainsString('42', $svc->buildReply($p, 'size ki ki ache'));
        $this->assertStringContainsString('Black', $svc->buildReply($p, 'colour ki ki ache?'));
        $this->assertStringContainsString('দাম', $svc->buildReply($p, 'দাম কত?'));

        // Fail closed: no ERP data / human topics / unknown variant.
        $this->assertNull($svc->buildReply($p, 'discount diye dam koto?'));
        $this->assertNull($svc->buildReply($p, 'delivery charge koto?'));
        $this->assertNull($svc->buildReply($p, 'order korte chai, dam koto?'));
        $this->assertNull($svc->buildReply($p, 'green 42 ache?'));
        $this->assertNull($svc->buildReply($p, '99 size ache?'));
    }

    // ---- Gap 3: comment private DM ----

    public function test_comment_auto_reply_sends_private_dm_plus_public_confirmation(): void
    {
        $this->enableVariantStock();
        $this->mapping();
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['id' => 'dm-1'])->push(['id' => '1234_999'])]);
        $e = $this->event('dam koto?', 'comment');
        $result = app(FacebookAutomaticReply::class)->attempt($this->owner->business_id, $e->id);
        $this->assertTrue($result['sent']);
        $this->assertSame('private_dm_plus_public', $result['delivery_mode']);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/1234_555/private_replies') && str_contains($r['message'], '2,500'));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/1234_555/comments') && !str_contains($r['message'], '2,500'));
        $this->assertSame('sent', $e->fresh()->reply->secondary_status);
    }

    public function test_comment_private_rejection_falls_back_to_public_but_unknown_does_not(): void
    {
        $this->mapping();
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['error' => ['code' => 100]], 400)->push(['id' => '1234_999'])]);
        $e = $this->event('price?', 'comment');
        $result = app(FacebookAutomaticReply::class)->attempt($this->owner->business_id, $e->id);
        $this->assertTrue($result['sent']);
        $this->assertSame('public_fallback', $result['delivery_mode']);
        Http::assertSentCount(2);

        Http::fake(fn () => throw new ConnectionException('timeout'));
        $e = $this->event('price?', 'comment');
        $result = app(FacebookAutomaticReply::class)->attempt($this->owner->business_id, $e->id);
        $this->assertFalse($result['sent']);
        $this->assertSame('send_unknown', $e->fresh()->status);
        $this->assertNull($e->fresh()->reply->secondary_status, 'no public fallback after an uncertain private send');
    }

    // ---- Gap 5+6: batch claim, history, push, order from event ----

    public function test_batch_claim_and_conversation_history(): void
    {
        $first = $this->event('black ache?');
        $first->update(['status' => 'sent']);
        \App\Models\FacebookReply::create(['business_id' => $this->owner->business_id, 'event_id' => $first->id,
            'status' => 'sent', 'source' => 'human', 'text' => 'Ji ache', 'sent_at' => now()]);
        $second = $this->event('dam koto?');
        $second->update(['status' => 'queued']);
        $third = $this->event('size?');
        $third->update(['status' => 'queued']);

        $claim = $this->withToken($this->token)->postJson('/api/v1/bot/facebook-events/claim', ['limit' => 10])
            ->assertOk()->json();
        $this->assertCount(2, $claim['events']);
        $this->assertSame($claim['events'][0]['event']['id'], $claim['event']['id'], 'single-event shape stays compatible');
        $history = $claim['events'][0]['event']['conversation_history'];
        $this->assertSame('black ache?', $history[0]['text']);
        $this->assertSame('page', $history[1]['direction']);
    }

    public function test_webhook_dispatches_signed_push_without_customer_text(): void
    {
        Queue::fake();
        $body = ['object' => 'page', 'entry' => [['id' => '1234', 'messaging' => [[
            'sender' => ['id' => '999'], 'recipient' => ['id' => '1234'],
            'message' => ['mid' => 'mid-push', 'text' => 'Secret customer words'],
        ]]]]];
        $raw = json_encode($body);
        config(['services.facebook.client_secret' => 'secret']);
        $this->call('POST', '/api/webhooks/facebook', [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'secret')], $raw)
            ->assertOk();
        Queue::assertPushed(NotifyN8nFacebookEvent::class);

        Http::fake(['n8n.example/*' => Http::response(['ok' => true])]);
        $event = FacebookInboxEvent::firstOrFail();
        (new NotifyN8nFacebookEvent($this->owner->business_id, $event->id))->handle();
        Http::assertSent(function ($r) {
            $body = $r->body();

            return !str_contains($body, 'Secret customer words')
                && $r->header('X-Eltiz-Signature')[0] === 'sha256='.hash_hmac('sha256', $body, 'push-secret');
        });
    }

    public function test_order_from_event_requires_human_approval_and_is_single(): void
    {
        $this->enableVariantStock();
        $e = $this->event('order korte chai');
        $body = ['customer' => ['name' => 'A', 'phone' => '01700000000', 'address' => 'Dhaka'],
            'items' => [['product_id' => $this->product->id, 'variant_id' => $this->black42->id, 'quantity' => 1]]];

        $this->withToken($this->token)->postJson("/api/v1/bot/facebook-events/{$e->id}/order", $body,
            ['Idempotency-Key' => 'fb-order-1'])->assertUnprocessable();

        $body['human_approved'] = true;
        $body['approved_by'] = 'Owner';
        $this->withToken($this->token)->postJson("/api/v1/bot/facebook-events/{$e->id}/order", $body,
            ['Idempotency-Key' => 'fb-order-2'])->assertCreated()->assertJsonPath('event_id', $e->id);
        $this->assertNotNull($e->fresh()->order_id);
        $this->assertSame(1, Order::count());
        $this->assertSame(1, (int) $this->black42->fresh()->stock);

        // A different idempotency key cannot create a second order.
        $this->withToken($this->token)->postJson("/api/v1/bot/facebook-events/{$e->id}/order", $body,
            ['Idempotency-Key' => 'fb-order-3'])->assertStatus(409);
        $this->assertSame(1, Order::count());
    }
}
