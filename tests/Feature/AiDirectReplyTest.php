<?php

namespace Tests\Feature;

use App\Models\AiConversationMemory;
use App\Models\AiKnowledgeSheet;
use App\Models\Business;
use App\Models\BusinessAutomation;
use App\Models\FacebookInboxEvent;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiDirectReplyTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private BusinessAutomation $connection;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.facebook.client_secret' => 'app-secret', 'services.facebook.version' => 'v21.0']);
        $this->business = Business::create(['name' => 'One', 'slug' => 'one', 'trial_ends_at' => now()->addWeek()]);
        $owner = User::create(['business_id' => $this->business->id, 'name' => 'Owner', 'email' => 'one@test.example', 'password' => 'password', 'role' => 'owner', 'is_active' => true, 'is_approved' => true]);
        $this->connection = BusinessAutomation::create([
            'business_id' => $this->business->id, 'issued_by' => $owner->id, 'enabled' => true,
            'token_hash' => hash('sha256', 'erp-test'),
            'abilities' => ['automation:write', 'facebook:send', 'catalog:read'],
            'settings' => ['facebook_page_id' => '1234', 'facebook_connection_mode' => 'oauth', 'facebook_receive_enabled' => true],
            'secrets' => ['facebook_page_token' => 'page-secret'],
        ]);
        AiKnowledgeSheet::create([
            'business_id' => $this->business->id, 'version' => 1, 'source' => 'test', 'active' => true,
            'payload' => [
                'products' => [['canonical_name' => 'Al Arab Lux', 'price_bdt' => 2350, 'sizes' => '50/21, 52/22']],
                'faq' => [['question' => 'delivery', 'answer' => 'Inside Dhaka 80, outside 120']],
                'price_keywords' => ['banglish' => ['dam koto', 'price koto']],
            ],
        ]);
        Product::create(['business_id' => $this->business->id, 'name' => 'Al Arab Lux', 'slug' => 'al-arab-lux', 'sku' => 'AL1', 'price' => 2350, 'stock' => 5, 'is_active' => true, 'track_stock' => true]);
        Http::preventStrayRequests();
    }

    private function claimedEvent(string $kind = 'message', array $payload = []): array
    {
        $event = FacebookInboxEvent::create([
            'business_id' => $this->business->id, 'page_id' => '1234',
            'event_key' => uniqid('k'), 'kind' => $kind, 'status' => 'queued',
            'payload' => array_merge([
                'text' => 'dam koto', 'sender_id' => '999',
                'external_id' => $kind === 'comment' ? '1234_555' : 'mid1',
                'attachments' => [],
            ], $payload),
        ]);
        $claim = $this->withToken('erp-test')->postJson('/api/v1/bot/facebook-events/claim')->assertOk();

        return [$event->fresh(), $claim->json('lease_token')];
    }

    private function draftSend($event, string $lease, array $overrides = [])
    {
        return $this->withToken('erp-test')->postJson('/api/v1/bot/facebook-events/'.$event->id.'/draft', array_merge([
            'lease_token' => $lease, 'decision' => 'send', 'intent' => 'price',
            'draft' => 'আসসালামু আলাইকুম, Al Arab Lux এর দাম ২,৩৫০ টাকা।',
            'reason' => 'Sheet price match', 'confidence' => 0.95,
            'matched_product' => 'Al Arab Lux', 'match_score' => 1,
        ], $overrides));
    }

    public function test_sheet_endpoint_returns_active_version(): void
    {
        $this->withToken('erp-test')->getJson('/api/v1/bot/ai-sheet')
            ->assertOk()->assertJsonPath('version', 1)
            ->assertJsonPath('sheet.products.0.canonical_name', 'Al Arab Lux');
    }

    public function test_direct_price_send_and_conversation_memory(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['message_id' => 'mid-out'])]);
        [$event, $lease] = $this->claimedEvent();
        $this->draftSend($event, $lease)->assertOk()->assertJsonPath('sent', true);
        $this->assertSame('sent', $event->fresh()->status);
        $this->assertDatabaseHas('ai_conversation_memories', ['event_id' => $event->id, 'direction' => 'customer', 'outcome' => 'claimed']);
        $this->assertDatabaseHas('ai_conversation_memories', ['event_id' => $event->id, 'direction' => 'page', 'outcome' => 'sent', 'intent' => 'price']);
    }

    public function test_invented_number_blocks_direct_send_to_handover(): void
    {
        [$event, $lease] = $this->claimedEvent();
        $this->draftSend($event, $lease, ['draft' => 'দাম ১,৯৯৯ টাকা।'])
            ->assertOk()->assertJsonPath('sent', false)->assertJsonPath('status', 'handover');
        Http::assertNothingSent();
    }

    public function test_screenshot_ask_sends_without_price(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['message_id' => 'mid-out'])]);
        [$event, $lease] = $this->claimedEvent();
        $this->draftSend($event, $lease, [
            'intent' => 'screenshot_ask',
            'draft' => 'আসসালামু আলাইকুম, কোন প্রোডাক্টটির দাম জানতে চাচ্ছেন? অনুগ্রহ করে স্ক্রিনশট পাঠান।',
        ])->assertOk()->assertJsonPath('sent', true);
    }

    public function test_comment_with_caption_price_goes_to_private_inbox(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['id' => 'priv1'])]);
        [$event, $lease] = $this->claimedEvent('comment', ['post_text' => 'Al Arab Lux premium jubba, size 50/21 52/22']);
        $this->draftSend($event, $lease)->assertOk()->assertJsonPath('sent', true);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'private_replies'));
    }

    public function test_complaint_intent_never_direct_sends(): void
    {
        [$event, $lease] = $this->claimedEvent();
        $this->draftSend($event, $lease, ['intent' => 'complaint'])
            ->assertOk()->assertJsonPath('sent', false)->assertJsonPath('status', 'handover');
        Http::assertNothingSent();
    }

    public function test_handover_with_empty_draft_saves_without_sending(): void
    {
        [$event, $lease] = $this->claimedEvent();
        $this->draftSend($event, $lease, ['decision' => 'handover', 'draft' => '', 'confidence' => 0.8, 'intent' => 'unknown'])
            ->assertOk()->assertJsonPath('sent', false)->assertJsonPath('status', 'handover');
        $this->assertSame('handover', $event->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_send_with_empty_draft_is_blocked_to_handover_not_error(): void
    {
        [$event, $lease] = $this->claimedEvent();
        $this->draftSend($event, $lease, ['draft' => ''])
            ->assertOk()->assertJsonPath('sent', false)->assertJsonPath('status', 'handover');
        Http::assertNothingSent();
    }

    public function test_human_correction_is_recorded_for_learning(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['message_id' => 'mid-out'])]);
        [$event, $lease] = $this->claimedEvent();
        $this->draftSend($event, $lease)->assertOk();
        $memory = AiConversationMemory::where('event_id', $event->id)->where('direction', 'page')->firstOrFail();
        $this->withToken('erp-test')->postJson('/api/v1/bot/ai-conversations/'.$memory->id.'/correction', [
            'correction' => 'Customer meant Al Baseet, not Al Arab Lux',
            'corrected_product' => 'Al Baseet Arabian Jubba',
        ])->assertOk()->assertJsonPath('outcome', 'corrected');
        $this->assertSame('Al Baseet Arabian Jubba', $memory->fresh()->matched_product);
    }
}
