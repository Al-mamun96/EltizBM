<?php

namespace App\Http\Controllers;

use App\Jobs\NotifyN8nFacebookEvent;
use App\Models\BusinessAutomation;
use App\Models\FacebookInboxEvent;
use App\Services\FacebookPageConnection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FacebookWebhookController extends Controller
{
    public function verify(Request $request)
    {
        $expected = config('services.facebook.webhook_verify_token');
        $provided = $request->query('hub_verify_token', $request->query('hub.verify_token'));
        $mode = $request->query('hub_mode', $request->query('hub.mode'));
        $challenge = $request->query('hub_challenge', $request->query('hub.challenge'));
        abort_unless(is_string($expected) && strlen($expected) >= 32 && is_string($provided) && hash_equals($expected, $provided) && $mode === 'subscribe' && is_string($challenge) && strlen($challenge) <= 512, 403);

        return response($challenge)->header('Content-Type', 'text/plain')->header('Cache-Control', 'no-store');
    }

    public function receive(Request $request)
    {
        $raw = $request->getContent();
        abort_if(strlen($raw) > 2097152, 413);
        $secret = config('services.facebook.client_secret');
        $signature = $request->header('X-Hub-Signature-256');
        abort_unless(is_string($secret) && $secret !== '' && is_string($signature) && hash_equals('sha256='.hash_hmac('sha256', $raw, $secret), $signature), 403);
        try {
            $body = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            abort(400);
        }
        abort_unless(is_array($body), 400);
        if (($body['object'] ?? '') !== 'page') {
            return response()->json(['received' => true]);
        }
        $entries = $body['entry'] ?? [];
        abort_unless(is_array($entries) && count($entries) <= 100, 400);
        $created = [];
        DB::transaction(function () use ($entries, &$created) {
            foreach ($entries as $entry) {
                if (! is_array($entry) || ! is_scalar($entry['id'] ?? null) || strlen((string) $entry['id']) > 64 || ! ctype_digit((string) $entry['id'])) {
                    continue;
                }
                $page = (string) $entry['id'];
                $matches = BusinessAutomation::where('settings->facebook_page_id', $page)->where('settings->facebook_receive_enabled', true)->get();
                // Ambiguous Page ownership must never leak events across clients.
                if ($matches->count() !== 1 || empty($matches[0]->secrets['facebook_page_token'])) {
                    continue;
                }
                $record = $matches[0];
                foreach ((is_array($entry['messaging'] ?? null) ? $entry['messaging'] : []) as $item) {
                    if (! is_array($item) || ! empty($item['message']['is_echo']) || (string) ($item['sender']['id'] ?? '') === $page) {
                        continue;
                    }
                    if ((string) ($item['recipient']['id'] ?? '') !== $page) {
                        continue;
                    }
                    $sender = (string) ($item['sender']['id'] ?? '');
                    $ad = (string) ($item['message']['referral']['ad_id'] ?? $item['referral']['ad_id'] ?? '');
                    if (ctype_digit($sender) && strlen($sender) <= 64) {
                        $key = ['business_id' => $record->business_id, 'page_id' => $page, 'sender_hash' => hash('sha256', $sender)];
                        if (ctype_digit($ad) && strlen($ad) <= 64) {
                            DB::table('facebook_conversation_contexts')->updateOrInsert($key, ['ad_id' => $ad, 'seen_at' => now()]);
                        } elseif ($ad === '') {
                            $ad = (string) (DB::table('facebook_conversation_contexts')->where($key)->where('seen_at', '>=', now()->subHours(24))->value('ad_id') ?? '');
                        }
                    }

                    if (isset($item['message']['mid'])) {
                        $text = $item['message']['text'] ?? '';
                        [$attachments, $rejected] = $this->attachments($item['message']);
                        $created[] = $this->store($record, $page, 'message', (string) $item['message']['mid'], [
                            'text' => is_string($text) ? mb_substr($text, 0, 8000) : '',
                            'attachments' => $attachments,
                            'attachment_rejected' => $rejected,
                            'sender_id' => (string) ($item['sender']['id'] ?? ''),
                            'ad_id' => $ad,
                            'occurred_at' => is_numeric($item['timestamp'] ?? null) ? (int) floor((float) $item['timestamp'] / 1000) : null,
                            'post_id' => '', 'external_id' => (string) $item['message']['mid'],
                        ]);
                    }
                }
                foreach ((is_array($entry['changes'] ?? null) ? $entry['changes'] : []) as $change) {
                    if (! is_array($change) || ! is_array($change['value'] ?? null)) {
                        continue;
                    }
                    $v = $change['value'];
                    if (($change['field'] ?? '') !== 'feed' || ($v['item'] ?? '') !== 'comment' || ($v['verb'] ?? '') !== 'add' || empty($v['comment_id']) || (string) ($v['from']['id'] ?? '') === $page) {
                        continue;
                    }
                    $text = $v['message'] ?? '';
                    [$attachments, $rejected] = $this->attachments($v);
                    $created[] = $this->store($record, $page, 'comment', (string) $v['comment_id'], [
                        'text' => is_string($text) ? mb_substr($text, 0, 8000) : '',
                        'attachments' => $attachments,
                        'attachment_rejected' => $rejected,
                        'sender_id' => (string) ($v['from']['id'] ?? ''), 'ad_id' => '',
                        'post_id' => (string) ($v['post_id'] ?? ''), 'external_id' => (string) $v['comment_id'],
                    ]);
                }
            }
        });

        $this->enrichCommentPostText(array_filter($created));

        // Near-real-time push to the configured n8n workflow; the minute
        // poll in the workflow remains the fallback if this is not set up.
        foreach (array_filter($created) as [$businessId, $eventId]) {
            NotifyN8nFacebookEvent::dispatch($businessId, $eventId);
        }

        return response()->json(['received' => true]);
    }

    /**
     * Attach the commented post's caption (post_text) to newly stored
     * comment events so unmapped posts still give the draft model product
     * context. Fail-open and cached per post within the request; runs
     * before the n8n push so the claimed payload already carries it.
     *
     * @param  array<int, array{0:int,1:int}>  $created
     */
    private function enrichCommentPostText(array $created): void
    {
        $cache = [];
        foreach ($created as [$businessId, $eventId]) {
            try {
                $event = FacebookInboxEvent::where('business_id', $businessId)->whereKey($eventId)->first();
                if (! $event || $event->kind !== 'comment') {
                    continue;
                }
                $postId = (string) ($event->payload['post_id'] ?? '');
                if ($postId === '' || ! empty($event->payload['post_text'])) {
                    continue;
                }
                $key = $businessId.'|'.$postId;
                if (! array_key_exists($key, $cache)) {
                    $record = BusinessAutomation::where('business_id', $businessId)->first();
                    $token = (string) ($record->secrets['facebook_page_token'] ?? '');
                    $cache[$key] = $token !== '' ? app(FacebookPageConnection::class)->postText($postId, $token) : '';
                }
                if ($cache[$key] !== '') {
                    $payload = $event->payload;
                    $payload['post_text'] = $cache[$key];
                    $event->update(['payload' => $payload]);
                }
            } catch (\Throwable) {
                // Caption enrichment must never break webhook intake.
                continue;
            }
        }
    }

    /**
     * Extract media attachments from a Messenger message or a feed comment
     * change value. Only https URLs on Meta CDN hosts are kept (SSRF guard:
     * n8n later downloads voice notes / passes image URLs to the model).
     * URLs are signed and expiring, so they live only inside the encrypted
     * payload and are never logged.
     *
     * @return array{0: array<int, array{type:string,url:string}>, 1: bool}
     *         [kept attachments (max 3), whether any attachment was rejected]
     */
    private function attachments(array $source): array
    {
        $raw = [];
        foreach ((is_array($source['attachments'] ?? null) ? $source['attachments'] : []) as $a) {
            if (is_array($a)) {
                $raw[] = [(string) ($a['type'] ?? ''), $a['payload']['url'] ?? ($a['url'] ?? null)];
            }
        }
        // Defensive: comment feed values have carried photo/video in flat
        // fields across Graph versions.
        foreach (['photo' => 'image', 'photo_url' => 'image', 'image_url' => 'image', 'video' => 'video', 'video_url' => 'video'] as $field => $type) {
            if (is_string($source[$field] ?? null) && $source[$field] !== '') {
                $raw[] = [$type, $source[$field]];
            }
        }
        if (! empty($source['sticker_id'])) {
            $raw[] = ['sticker', null];
        }

        $kept = [];
        $rejected = false;
        foreach ($raw as [$type, $url]) {
            $type = strtolower(trim($type));
            if (! in_array($type, ['image', 'audio', 'video', 'file', 'sticker', 'location', 'fallback'], true)) {
                $rejected = true;
                continue;
            }
            if ($type === 'sticker' || $type === 'location' || $type === 'fallback') {
                // No downloadable media; recorded so the event routes to a
                // human with an accurate reason instead of looking like text.
                if (count($kept) < 3) {
                    $kept[] = ['type' => $type, 'url' => ''];
                }
                continue;
            }
            if (! is_string($url) || ! $this->isMetaMediaUrl($url)) {
                $rejected = true;
                continue;
            }
            if (count($kept) < 3) {
                $kept[] = ['type' => $type, 'url' => $url];
            }
        }

        return [$kept, $rejected];
    }

    private function isMetaMediaUrl(string $url): bool
    {
        if (strlen($url) > 2048) {
            return false;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        foreach (['fbcdn.net', 'fbsbx.com', 'cdninstagram.com'] as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{0:int,1:int}|null [business_id, event_id] when newly stored */
    private function store(BusinessAutomation $record, string $page, string $kind, string $id, array $payload): ?array
    {
        if ($id === '' || strlen($id) > 512) {
            return null;
        }
        $sender = (string) ($payload['sender_id'] ?? '');
        // Image/screenshot and voice-note events are queued for the n8n media
        // branch; video/file/sticker/location and rejected-host media stay
        // with a human. Text always queues as before.
        $processable = collect($payload['attachments'] ?? [])
            ->contains(fn ($a) => in_array($a['type'] ?? '', ['image', 'audio'], true));
        $queued = ($payload['text'] ?? '') !== '' || $processable;
        $reason = null;
        if (! $queued) {
            $reason = ! empty($payload['attachment_rejected'])
                ? 'Attachment from an unrecognised host requires human review.'
                : (! empty($payload['attachments'])
                    ? 'Unsupported attachment type requires human review.'
                    : 'Non-text event requires human review.');
        }
        $event = new FacebookInboxEvent(['business_id' => $record->business_id, 'page_id' => $page,
            'sender_hash' => $sender !== '' && $sender !== '0' ? hash('sha256', $sender) : null,
            'event_key' => hash('sha256', $page.'|'.$kind.'|'.$id), 'kind' => $kind, 'payload' => $payload,
            'status' => $queued ? 'queued' : 'handover',
            'reason' => $reason]);
        $event->created_at = now();
        $event->updated_at = now();
        // Model casts encrypt customer content before the atomic duplicate check.
        $inserted = DB::table('facebook_inbox_events')->insertOrIgnore($event->getAttributes());
        if (!$inserted) {
            return null;
        }
        $eventId = FacebookInboxEvent::where('business_id', $record->business_id)
            ->where('event_key', $event->event_key)->value('id');

        return $eventId ? [$record->business_id, (int) $eventId] : null;
    }
}
