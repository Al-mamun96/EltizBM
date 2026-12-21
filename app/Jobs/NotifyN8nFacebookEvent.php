<?php

namespace App\Jobs;

use App\Models\BusinessAutomation;
use App\Models\FacebookInboxEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Push notification to the business's configured n8n workflow webhook when a
 * Facebook comment/message arrives, so the workflow can claim immediately
 * instead of waiting for its minute poll. Polling remains the fallback.
 *
 * The payload deliberately contains NO customer text or sender id: n8n must
 * claim the event through the authenticated bot API. The body is signed
 * with the stored webhook secret (X-Eltiz-Signature: sha256=<hmac>).
 */
class NotifyN8nFacebookEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 20;

    /** @var array<int,int> */
    public array $backoff = [10, 60, 300];

    public function __construct(
        private readonly int $businessId,
        private readonly int $eventId,
    ) {
        $this->onQueue('automation');
    }

    public function handle(): void
    {
        $automation = BusinessAutomation::where('business_id', $this->businessId)->first();
        $url = $automation?->settings['n8n_webhook_url'] ?? null;
        if (! $automation || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            return;
        }
        $event = FacebookInboxEvent::where('business_id', $this->businessId)->whereKey($this->eventId)->first();
        if (! $event) {
            return;
        }

        $body = json_encode([
            'event' => 'facebook.event_received',
            'business_id' => $this->businessId,
            'event_id' => $event->id,
            'kind' => $event->kind,
            'page_id' => $event->page_id,
            'received_at' => optional($event->created_at)->toIso8601String(),
        ], JSON_UNESCAPED_SLASHES);

        $headers = ['Content-Type' => 'application/json', 'X-Eltiz-Event' => 'facebook.event_received'];
        $secret = $automation->secrets['n8n_webhook_secret'] ?? null;
        if (is_string($secret) && $secret !== '') {
            $headers['X-Eltiz-Signature'] = 'sha256='.hash_hmac('sha256', $body, $secret);
        }

        $response = Http::withHeaders($headers)->connectTimeout(5)->timeout(10)
            ->withoutRedirecting()
            ->withBody($body, 'application/json')
            ->post($url);

        if (! $response->successful()) {
            throw new RuntimeException('n8n webhook returned HTTP '.$response->status());
        }
    }
}
