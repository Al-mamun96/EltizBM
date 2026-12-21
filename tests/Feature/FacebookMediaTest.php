<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessAutomation;
use App\Models\FacebookInboxEvent;
use App\Models\FacebookProductMapping;
use App\Models\Product;
use App\Models\User;
use App\Services\FacebookAutomaticReply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FacebookMediaTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.facebook.client_secret' => 'app-secret', 'services.facebook.version' => 'v24.0']);
        $b = Business::create(['name' => 'One', 'slug' => 'one', 'trial_ends_at' => now()->addWeek()]);
        $this->owner = User::create(['business_id' => $b->id, 'name' => 'Owner', 'email' => 'one@test.example', 'password' => 'password', 'role' => 'owner', 'is_active' => true, 'is_approved' => true]);
        BusinessAutomation::create(['business_id' => $b->id, 'issued_by' => $this->owner->id, 'enabled' => true, 'token_hash' => hash('sha256', 'erp-test'), 'abilities' => ['automation:write'],
            'settings' => ['facebook_page_id' => '1234', 'facebook_connection_mode' => 'oauth', 'facebook_receive_enabled' => true], 'secrets' => ['facebook_page_token' => 'page-secret']]);
        Http::preventStrayRequests();
    }

    private function deliver(array $body)
    {
        $raw = json_encode($body);

        return $this->call('POST', '/api/webhooks/facebook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'app-secret')], $raw);
    }

    private function message(string $mid, array $message): array
    {
        return ['object' => 'page', 'entry' => [['id' => '1234', 'messaging' => [[
            'sender' => ['id' => '999'], 'recipient' => ['id' => '1234'],
            'message' => array_merge(['mid' => $mid], $message),
        ]]]]];
    }

    public function test_image_and_voice_events_are_queued_with_encrypted_attachments(): void
    {
        $this->deliver($this->message('img1', ['attachments' => [
            ['type' => 'image', 'payload' => ['url' => 'https://scontent.xx.fbcdn.net/v/shot.jpg?oh=secret']],
        ]]))->assertOk();
        $this->deliver($this->message('aud1', ['attachments' => [
            ['type' => 'audio', 'payload' => ['url' => 'https://lookaside.fbsbx.com/voice.mp4']],
        ]]))->assertOk();
        // Duplicate delivery stays deduped.
        $this->deliver($this->message('img1', ['attachments' => [
            ['type' => 'image', 'payload' => ['url' => 'https://scontent.xx.fbcdn.net/v/shot.jpg?oh=secret']],
        ]]))->assertOk();

        $this->assertDatabaseCount('facebook_inbox_events', 2);
        [$image, $audio] = FacebookInboxEvent::orderBy('id')->get();
        $this->assertSame('queued', $image->status);
        $this->assertSame('queued', $audio->status);
        $this->assertSame('image', $image->payload['attachments'][0]['type']);
        $this->assertSame('audio', $audio->payload['attachments'][0]['type']);
        $this->assertStringNotContainsString('fbcdn', $image->getRawOriginal('payload'));
        Http::assertNothingSent();
    }

    public function test_video_file_sticker_and_bad_hosts_go_to_handover(): void
    {
        $this->deliver($this->message('vid1', ['attachments' => [
            ['type' => 'video', 'payload' => ['url' => 'https://video.xx.fbcdn.net/v/clip.mp4']],
        ]]))->assertOk();
        $this->deliver($this->message('file1', ['attachments' => [
            ['type' => 'file', 'payload' => ['url' => 'https://lookaside.fbsbx.com/doc.pdf']],
        ]]))->assertOk();
        $this->deliver($this->message('stk1', ['sticker_id' => 369239263222822]))->assertOk();
        $this->deliver($this->message('evil1', ['attachments' => [
            ['type' => 'image', 'payload' => ['url' => 'https://169.254.169.254/latest/meta-data']],
        ]]))->assertOk();
        $this->deliver($this->message('evil2', ['attachments' => [
            ['type' => 'audio', 'payload' => ['url' => 'https://fbcdn.net.evil.example/voice.mp4']],
        ]]))->assertOk();

        $events = FacebookInboxEvent::orderBy('id')->get();
        $this->assertCount(5, $events);
        foreach ($events as $event) {
            $this->assertSame('handover', $event->status, $event->payload['external_id']);
        }
        // Rejected hosts are dropped, never stored for n8n to fetch.
        $this->assertSame([], $events[3]->payload['attachments']);
        $this->assertTrue($events[3]->payload['attachment_rejected']);
        $this->assertSame([], $events[4]->payload['attachments']);
    }

    public function test_comment_photo_is_queued_and_claim_includes_attachments_and_media_history(): void
    {
        // Prior voice turn from the same sender, then a comment with a photo.
        $this->deliver($this->message('aud0', ['attachments' => [
            ['type' => 'audio', 'payload' => ['url' => 'https://lookaside.fbsbx.com/voice.mp4']],
        ]]))->assertOk();
        FacebookInboxEvent::firstOrFail()->update(['status' => 'handover']);
        $this->deliver(['object' => 'page', 'entry' => [['id' => '1234', 'changes' => [[
            'field' => 'feed', 'value' => ['item' => 'comment', 'verb' => 'add', 'comment_id' => 'c9', 'post_id' => 'p9',
                'message' => '', 'from' => ['id' => '999'],
                'photo' => 'https://scontent.xx.fbcdn.net/v/comment.jpg?oh=secret'],
        ]]]]])->assertOk();

        $comment = FacebookInboxEvent::latest('id')->firstOrFail();
        $this->assertSame('queued', $comment->status);
        $this->assertSame('image', $comment->payload['attachments'][0]['type']);

        $claim = $this->withToken('erp-test')->postJson('/api/v1/bot/facebook-events/claim')->assertOk()->json();
        $this->assertSame($comment->id, $claim['event']['id']);
        $this->assertSame('image', $claim['event']['payload']['attachments'][0]['type']);
        $history = $claim['event']['conversation_history'];
        $this->assertSame('[Customer sent a voice note]', $history[0]['text']);
        $this->assertStringNotContainsString('fbsbx', json_encode($history));
    }

    public function test_voice_transcript_is_stored_only_for_audio_and_can_trigger_product_rule(): void
    {
        $product = Product::create(['business_id' => $this->owner->business_id, 'name' => 'Fabric', 'slug' => 'fabric', 'sku' => 'FAB', 'price' => 116, 'stock' => 4, 'is_active' => true, 'track_stock' => true]);
        FacebookProductMapping::create(['business_id' => $this->owner->business_id, 'page_id' => '1234', 'source_type' => 'ad', 'external_id' => '555', 'product_id' => $product->id, 'auto_reply' => true]);
        Http::fake(['graph.facebook.com/*' => Http::response(['message_id' => 'out'])]);

        // Voice event: transcript saved via draft endpoint, rule may fire.
        $this->deliver($this->message('aud9', [
            'attachments' => [['type' => 'audio', 'payload' => ['url' => 'https://lookaside.fbsbx.com/voice.mp4']]],
            'referral' => ['ad_id' => '555'],
        ]))->assertOk();
        $claim = $this->withToken('erp-test')->postJson('/api/v1/bot/facebook-events/claim')->assertOk()->json();
        $this->withToken('erp-test')->postJson('/api/v1/bot/facebook-events/'.$claim['event']['id'].'/draft', [
            'lease_token' => $claim['lease_token'], 'decision' => 'handover', 'draft' => '', 'reason' => 'Voice price question',
            'confidence' => 0.5, 'media_transcript' => 'dam koto bhai',
        ])->assertOk();
        $event = FacebookInboxEvent::firstOrFail();
        $this->assertSame('dam koto bhai', $event->payload['media_transcript']);
        $this->assertStringNotContainsString('dam koto bhai', $event->getRawOriginal('payload'));
        $this->assertTrue(app(FacebookAutomaticReply::class)->attempt($this->owner->business_id, $event->id)['sent']);
        Http::assertSent(fn ($r) => str_contains($r['message']['text'], '116.00'));

        // Image event: a supplied "transcript" is ignored, so no auto-reply
        // can be based on what a model thinks a screenshot shows.
        $this->deliver($this->message('img9', [
            'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://scontent.xx.fbcdn.net/v/shot.jpg']]],
            'referral' => ['ad_id' => '555'],
        ]))->assertOk();
        $claim = $this->withToken('erp-test')->postJson('/api/v1/bot/facebook-events/claim')->assertOk()->json();
        $this->withToken('erp-test')->postJson('/api/v1/bot/facebook-events/'.$claim['event']['id'].'/draft', [
            'lease_token' => $claim['lease_token'], 'decision' => 'handover', 'draft' => '', 'reason' => 'Image price guess',
            'confidence' => 0.5, 'media_transcript' => 'dam koto',
        ])->assertOk();
        $image = FacebookInboxEvent::latest('id')->firstOrFail();
        $this->assertArrayNotHasKey('media_transcript', $image->payload);
        $this->assertFalse(app(FacebookAutomaticReply::class)->attempt($this->owner->business_id, $image->id)['sent']);
    }
}
