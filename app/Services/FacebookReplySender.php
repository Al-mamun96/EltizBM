<?php

namespace App\Services;

use App\Models\BusinessAutomation;
use App\Models\FacebookInboxEvent;
use App\Models\FacebookReply;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Sends one approved/automatic reply per Facebook event, with duplicate and
 * uncertain-delivery protection.
 *
 * Modes:
 *  - message event: Messenger reply inside the 24h window.
 *  - comment event, no confirmation text: public comment reply (historical
 *    manual Approve & Send behaviour, unchanged).
 *  - comment event WITH confirmation text: details are sent as a private
 *    reply DM (POST /{comment-id}/private_replies, one per comment) and a
 *    short public confirmation is posted under the comment. If Meta
 *    explicitly rejects the private reply, the details fall back to a public
 *    comment reply. If the private send outcome is uncertain (timeout/5xx),
 *    nothing else is sent — a duplicate DM is worse than a missed one.
 */
class FacebookReplySender
{
    public function send(int $business, int $eventId, string $text, ?int $actor, string $source = 'human', ?string $publicConfirmation = null): FacebookReply
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 2000) {
            throw ValidationException::withMessages(['reply' => 'Write a reply of 1 to 2000 characters.']);
        }
        $publicConfirmation = $publicConfirmation !== null ? trim($publicConfirmation) : null;
        if ($publicConfirmation !== null && ($publicConfirmation === '' || mb_strlen($publicConfirmation) > 500)) {
            throw ValidationException::withMessages(['reply' => 'Public confirmation must be 1 to 500 characters.']);
        }

        [$reply, $event, $token] = DB::transaction(function () use ($business, $eventId, $text, $actor, $source, $publicConfirmation) {
            DB::table('businesses')->where('id', $business)->lockForUpdate()->first();
            $e = FacebookInboxEvent::where('business_id', $business)->whereKey($eventId)->lockForUpdate()->firstOrFail();
            $old = FacebookReply::where('event_id', $e->id)->first();
            if ($old && $old->status !== 'failed') {
                throw ValidationException::withMessages(['reply' => 'This reply was already sent or its delivery is uncertain. Check Meta Business Suite before taking further action.']);
            }
            if (! in_array($e->status, ['review', 'handover'], true)) {
                throw ValidationException::withMessages(['reply' => 'Wait for processing to finish before approving this reply.']);
            }
            $c = BusinessAutomation::where('business_id', $business)->first();
            if (! $c || ($c->settings['facebook_page_id'] ?? '') !== $e->page_id || empty($c->secrets['facebook_page_token'])) {
                throw ValidationException::withMessages(['reply' => 'Reconnect this event’s original Facebook Page before replying.']);
            }
            $payload = $e->payload;
            $external = (string) ($payload['external_id'] ?? '');
            $sender = (string) ($payload['sender_id'] ?? '');
            if (str_starts_with($external, 'setup-test-') || $sender === '0') {
                throw ValidationException::withMessages(['reply' => 'Setup test events cannot send real replies.']);
            }
            if ($e->kind === 'message') {
                if (! ctype_digit($sender) || $sender === $e->page_id) {
                    throw ValidationException::withMessages(['reply' => 'This event has no valid customer recipient.']);
                }
                $time = $e->created_at->timestamp;
                if (is_numeric($payload['occurred_at'] ?? null)) {
                    $time = min($time, (int) $payload['occurred_at']);
                }
                if ($time < now()->subHours(24)->timestamp) {
                    throw ValidationException::withMessages(['reply' => 'The standard Messenger reply window has expired. Handle this conversation in Meta Business Suite.']);
                }
            } elseif ($e->kind !== 'comment' || ! preg_match('/^\d+(?:_\d+)?$/D', $external)) {
                throw ValidationException::withMessages(['reply' => 'This event cannot receive a supported reply.']);
            }
            $mode = $e->kind === 'message'
                ? 'messenger'
                : ($publicConfirmation !== null ? 'private_dm_plus_public' : 'public_comment');
            $r = $old ?? new FacebookReply(['business_id' => $business, 'event_id' => $e->id]);
            $r->fill([
                'approved_by' => $actor, 'source' => $source, 'text' => $text,
                'status' => 'sending', 'note' => null, 'delivery_mode' => $mode,
                'provider_id' => null, 'secondary_status' => null,
                'secondary_provider_id' => null,
                'secondary_text' => $mode === 'private_dm_plus_public' ? $publicConfirmation : null,
            ])->save();
            $e->update(['status' => 'sending']);

            return [$r, $e, $c->secrets['facebook_page_token']];
        });

        $payload = $event->payload;
        $external = (string) ($payload['external_id'] ?? '');

        if ($event->kind === 'message') {
            [$state, $provider, $note] = $this->graphPost(
                $event->page_id.'/messages',
                ['recipient' => ['id' => (string) $payload['sender_id']], 'messaging_type' => 'RESPONSE', 'message' => ['text' => $text]],
                $token,
                'message_id'
            );
            $this->finish($reply, $event, $state, $provider, $note);

            return $reply->fresh();
        }

        if ($publicConfirmation === null) {
            [$state, $provider, $note] = $this->graphPost($external.'/comments', ['message' => $text], $token, 'id');
            $this->finish($reply, $event, $state, $provider, $note);

            return $reply->fresh();
        }

        // Two-step comment reply: private details first, then confirmation.
        [$state, $provider, $note] = $this->graphPost($external.'/private_replies', ['message' => $text], $token, 'id');

        if ($state === 'failed') {
            // Meta explicitly rejected the private reply (e.g. already used,
            // window passed): fall back to a public reply with the details.
            [$fbState, $fbProvider, $fbNote] = $this->graphPost($external.'/comments', ['message' => $text], $token, 'id');
            $this->finish($reply, $event, $fbState, $fbProvider,
                $fbState === 'sent' ? 'Private reply was rejected by Facebook; details were posted as a public comment instead.' : $fbNote,
                secondaryStatus: 'failed', deliveryMode: 'public_fallback');

            return $reply->fresh();
        }

        if ($state !== 'sent') {
            // Uncertain private delivery: never risk a duplicate.
            $this->finish($reply, $event, $state, $provider, $note);

            return $reply->fresh();
        }

        [$pubState, $pubProvider, $pubNote] = $this->graphPost($external.'/comments', ['message' => $publicConfirmation], $token, 'id');
        $this->finish($reply, $event, 'sent', $provider,
            $pubState === 'sent' ? null : 'Private reply sent, but the public confirmation could not be confirmed: '.$pubNote,
            secondaryStatus: $pubState, secondaryProvider: $pubProvider);

        return $reply->fresh();
    }

    /** @return array{0:string,1:?string,2:?string} [sent|failed|unknown, provider id, note] */
    private function graphPost(string $path, array $body, string $token, string $idField): array
    {
        $secret = (string) config('services.facebook.client_secret');
        $base = 'https://graph.facebook.com/'.config('services.facebook.version');
        $body['appsecret_proof'] = hash_hmac('sha256', $token, $secret);
        try {
            $res = Http::acceptJson()->withToken($token)->connectTimeout(5)->timeout(20)->withoutRedirecting()->post($base.'/'.$path, $body);
            $provider = $res->json($idField);
            if ($res->successful() && is_string($provider) && $provider !== '') {
                return ['sent', $provider, null];
            }
            if ($res->clientError() && is_array($res->json('error'))) {
                return ['failed', null, 'Facebook rejected the reply (code '.(int) $res->json('error.code').'). Check Page access and permissions before retrying.'];
            }
        } catch (Throwable) {/* A timeout may follow delivery. Never retry an uncertain send. */
        }

        return ['unknown', null, 'Delivery could not be confirmed. Check Meta Business Suite; do not resend automatically.'];
    }

    private function finish(FacebookReply $reply, FacebookInboxEvent $event, string $state, ?string $provider, ?string $note, ?string $secondaryStatus = null, ?string $secondaryProvider = null, ?string $deliveryMode = null): void
    {
        DB::transaction(function () use ($reply, $event, $state, $provider, $note, $secondaryStatus, $secondaryProvider, $deliveryMode) {
            $r = FacebookReply::whereKey($reply->id)->lockForUpdate()->firstOrFail();
            if ($r->status !== 'sending') {
                return;
            }
            $r->update([
                'status' => $state,
                'provider_id' => $state === 'sent' && $provider !== null ? mb_substr($provider, 0, 255) : null,
                'note' => $note,
                'sent_at' => $state === 'sent' ? now() : null,
                'secondary_status' => $secondaryStatus,
                'secondary_provider_id' => $secondaryProvider !== null ? mb_substr($secondaryProvider, 0, 255) : null,
                'delivery_mode' => $deliveryMode ?? $r->delivery_mode,
            ]);
            FacebookInboxEvent::whereKey($event->id)->update([
                'status' => $state === 'sent' ? 'sent' : ($state === 'unknown' ? 'send_unknown' : 'handover'),
                'reason' => $note,
            ]);
        });
    }
}
