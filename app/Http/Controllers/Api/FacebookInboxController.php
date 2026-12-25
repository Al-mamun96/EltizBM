<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiConversationMemory;
use App\Models\FacebookInboxEvent;
use App\Services\AiDirectReplyGuard;
use App\Services\FacebookReplySender;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FacebookInboxController extends Controller
{
    /**
     * Claim up to `limit` (1–10, default 1) queued events with leases.
     *
     * Backward compatible: the response always contains `event` +
     * `lease_token` for the first claimed event (or null), and additionally
     * an `events` array with every claimed event for batch consumers.
     */
    public function claim(Request $request)
    {
        $data = $request->validate([
            'limit' => 'nullable|integer|min:1|max:10',
        ]);
        $limit = (int) ($data['limit'] ?? 1);
        $business = $request->attributes->get('business_id');
        $connection = $request->attributes->get('bot_automation');
        if (empty($connection->settings['facebook_receive_enabled']) || empty($connection->secrets['facebook_page_token'])) {
            return response()->json(['event' => null, 'lease_token' => null, 'events' => []]);
        }

        $claimed = DB::transaction(function () use ($business, $connection, $limit) {
            DB::table('businesses')->where('id', $business)->lockForUpdate()->first();
            FacebookInboxEvent::where('business_id', $business)->where('status', 'processing')->where('lease_until', '<', now())->where('attempts', '>=', 3)
                ->update(['status' => 'handover', 'reason' => 'AI processing did not finish after three attempts.', 'lease_hash' => null, 'lease_until' => null]);

            $events = FacebookInboxEvent::where('business_id', $business)->where('page_id', $connection->settings['facebook_page_id'])
                ->where('attempts', '<', 3)
                ->where(fn ($q) => $q->where('status', 'queued')->orWhere(fn ($q) => $q->where('status', 'processing')->where('lease_until', '<', now())))
                ->orderBy('id')->limit($limit)->lockForUpdate()->get();

            $out = [];
            foreach ($events as $event) {
                $lease = bin2hex(random_bytes(32));
                $senderHash = $event->sender_hash ?: $this->senderHash($event);
                $event->update([
                    'status' => 'processing', 'attempts' => $event->attempts + 1,
                    'lease_hash' => hash('sha256', $lease), 'lease_until' => now()->addMinutes(30),
                    'sender_hash' => $senderHash,
                ]);
                if (! AiConversationMemory::where('event_id', $event->id)->where('direction', 'customer')->exists()) {
                    AiConversationMemory::log([
                        'business_id' => $business, 'page_id' => $event->page_id,
                        'sender_hash' => $senderHash, 'event_id' => $event->id,
                        'direction' => 'customer', 'kind' => $event->kind,
                        'text' => mb_substr((string) ($event->payload['text'] ?? ''), 0, 2000) ?: null,
                        'outcome' => 'claimed',
                    ]);
                }
                $out[] = ['event' => $this->eventPayload($event->fresh(), $senderHash), 'lease_token' => $lease];
            }

            return $out;
        });

        return response()->json([
            'event' => $claimed[0]['event'] ?? null,
            'lease_token' => $claimed[0]['lease_token'] ?? null,
            'events' => $claimed,
        ]);
    }

    private function eventPayload(FacebookInboxEvent $event, ?string $senderHash): array
    {
        $mapping = app(\App\Services\FacebookAutomaticReply::class)->context($event);
        $product = $mapping?->product;
        $context = null;
        if ($product) {
            $context = [
                'id' => $product->id, 'name' => $product->name, 'sku' => $product->sku,
                'price' => (float) $product->current_price,
                'in_stock' => !$product->track_stock || $product->effectiveStock() > 0,
                'stock_status' => $product->stockStatus(),
                'track_variant_stock' => $product->usesVariantStock(),
                'variants' => $product->variants->map(fn ($v) => [
                    'id' => $v->id, 'name' => $v->name, 'sku' => $v->sku,
                    'attributes' => $v->attributes,
                    'price' => (float) ($v->price ?? $product->current_price),
                    'in_stock' => !$product->track_stock || $product->stockForVariant($v) > 0,
                    'stock_status' => $product->variantStockStatus($v),
                ])->values(),
            ];
        }

        return [
            'id' => $event->id, 'kind' => $event->kind, 'page_id' => $event->page_id,
            'payload' => $event->payload, 'product_context' => $context,
            'conversation_history' => $this->conversationHistory($event, $senderHash),
        ];
    }

    /**
     * Recent turns with the same sender on the same Page/business, oldest
     * first, capped at 10. Only customer text and replies actually sent are
     * included — never drafts, sender ids, or other customers' content.
     */
    private function conversationHistory(FacebookInboxEvent $event, ?string $senderHash): array
    {
        if (!$senderHash) {
            return [];
        }
        $prior = FacebookInboxEvent::with('reply')
            ->where('business_id', $event->business_id)
            ->where('page_id', $event->page_id)
            ->where('sender_hash', $senderHash)
            ->where('id', '<', $event->id)
            ->orderByDesc('id')->limit(10)->get()->reverse();

        $history = [];
        foreach ($prior as $item) {
            $text = trim((string) ($item->payload['text'] ?? ''));
            // Media turns are noted without ever exposing the signed,
            // expiring attachment URL in history.
            $media = collect($item->payload['attachments'] ?? [])
                ->map(fn ($a) => match ($a['type'] ?? '') {
                    'image' => '[Customer sent an image/screenshot]',
                    'audio' => '[Customer sent a voice note]',
                    'video' => '[Customer sent a video]',
                    'file' => '[Customer sent a file]',
                    default => null,
                })->filter()->implode(' ');
            $combined = trim($text.' '.$media);
            if ($combined !== '') {
                $history[] = ['direction' => 'customer', 'kind' => $item->kind, 'text' => mb_substr($combined, 0, 1000),
                    'at' => optional($item->created_at)->toIso8601String()];
            }
            if ($item->reply && $item->reply->status === 'sent') {
                $history[] = ['direction' => 'page', 'kind' => $item->kind, 'text' => mb_substr((string) $item->reply->text, 0, 1000),
                    'at' => optional($item->reply->sent_at)->toIso8601String()];
            }
        }

        return array_slice($history, -10);
    }

    private function senderHash(FacebookInboxEvent $event): ?string
    {
        $sender = (string) ($event->payload['sender_id'] ?? '');

        return $sender !== '' && $sender !== '0' ? hash('sha256', $sender) : null;
    }

    public function draft(Request $request, int $id, AiDirectReplyGuard $guard, FacebookReplySender $sender)
    {
        $data = $request->validate(['lease_token' => 'required|string|size:64', 'decision' => ['required', Rule::in(['review', 'handover', 'send'])],
            'draft' => 'nullable|string|max:2000', 'reason' => 'required|string|max:500', 'confidence' => 'required|numeric|min:0|max:1',
            'intent' => 'nullable|string|max:48', 'matched_product' => 'nullable|string|max:255',
            'match_score' => 'nullable|numeric|min:0|max:1', 'slots' => 'nullable|array',
            // Voice-note transcript from the n8n media branch. Stored in the
            // encrypted payload so the owner-enabled product rule can match
            // it against the same allowlisted intents as typed text. Image
            // extractions are never accepted here: no auto-reply may be
            // based solely on what a model thinks an image shows.
            'media_transcript' => 'nullable|string|max:2000']);

        $business = (int) $request->attributes->get('business_id');
        $abilities = $request->attributes->get('bot_automation')->abilities ?? [];

        $prepared = DB::transaction(function () use ($request, $id, $data, $business, $abilities, $guard) {
            $event = FacebookInboxEvent::where('business_id', $business)->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless($event->status === 'processing' && $event->lease_until?->isFuture() && hash_equals($event->lease_hash ?? '', hash('sha256', $data['lease_token'])), 409, 'Event lease expired or already processed.');

            $intent = (string) ($data['intent'] ?? 'unknown');
            $send = false;
            $reason = $data['reason'];
            if ($data['decision'] === 'send') {
                if (! in_array('facebook:send', $abilities, true)) {
                    $reason = 'Direct send blocked: facebook:send ability is not enabled. '.$reason;
                } else {
                    $check = $guard->check($business, $intent, (float) $data['confidence'],
                        (string) ($data['draft'] ?? ''), (string) ($event->payload['text'] ?? ''));
                    $send = $check['ok'];
                    if (! $send) {
                        $reason = 'Direct send blocked: '.$check['reason'].' '.$reason;
                    }
                }
            }

            $status = $send ? 'review'
                : ($data['decision'] === 'review' && $data['confidence'] >= 0.85 && ! empty($data['draft']) ? 'review' : 'handover');
            $update = ['status' => $status, 'draft' => $data['draft'] ?? null, 'reason' => mb_substr($reason, 0, 500), 'lease_hash' => null, 'lease_until' => null];
            $transcript = trim((string) ($data['media_transcript'] ?? ''));
            $hasAudio = collect($event->payload['attachments'] ?? [])
                ->contains(fn ($a) => ($a['type'] ?? '') === 'audio');
            if ($transcript !== '' && $hasAudio) {
                $payload = $event->payload;
                $payload['media_transcript'] = mb_substr($transcript, 0, 2000);
                $update['payload'] = $payload;
            }
            $event->update($update);

            AiConversationMemory::log([
                'business_id' => $business, 'page_id' => $event->page_id,
                'sender_hash' => $event->sender_hash, 'event_id' => $event->id,
                'direction' => 'page', 'kind' => $event->kind,
                'text' => $data['draft'] ?? null, 'intent' => $intent,
                'matched_product' => $data['matched_product'] ?? null,
                'match_score' => $data['match_score'] ?? null,
                'slots' => $data['slots'] ?? null,
                'outcome' => $send ? 'direct_send_pending' : $status,
            ]);

            return ['event' => $event->fresh(), 'send' => $send, 'status' => $status];
        });

        if (! $prepared['send']) {
            return response()->json(['id' => $id, 'status' => $prepared['status'], 'sent' => false]);
        }

        // Comment events: details go to the commenter's inbox via private
        // reply (one per comment), with only a short public confirmation.
        $confirmation = $prepared['event']->kind === 'comment'
            ? 'আসসালামু আলাইকুম, বিস্তারিত আপনার ইনবক্সে পাঠানো হয়েছে। অনুগ্রহ করে ইনবক্স চেক করুন।'
            : null;
        try {
            $reply = $sender->send($business, $id, (string) $data['draft'], null, 'ai_direct', $confirmation);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Send-side validation (expired 24h window, empty/oversize text,
            // already replied) must never error the batch: park as handover.
            $message = collect($e->errors())->flatten()->first() ?: 'Direct send was not possible.';
            FacebookInboxEvent::where('business_id', $business)->whereKey($id)
                ->whereIn('status', ['review', 'handover', 'sending'])
                ->update(['status' => 'handover', 'reason' => mb_substr('Direct send blocked: '.$message, 0, 500)]);
            AiConversationMemory::where('business_id', $business)->where('event_id', $id)
                ->where('outcome', 'direct_send_pending')->update(['outcome' => 'handover']);

            return response()->json(['id' => $id, 'status' => 'handover', 'sent' => false]);
        }
        $sent = $reply->status === 'sent';
        AiConversationMemory::where('business_id', $business)->where('event_id', $id)
            ->where('outcome', 'direct_send_pending')
            ->update(['outcome' => $sent ? 'sent' : 'send_'.$reply->status]);

        return response()->json(['id' => $id, 'status' => $sent ? 'sent' : $prepared['event']->fresh()->status, 'sent' => $sent]);
    }

    public function automatic(Request $request, int $id, \App\Services\FacebookAutomaticReply $replies)
    {
        return response()->json($replies->attempt((int) $request->attributes->get('business_id'), $id));
    }

    /**
     * Create an ERP order from a Facebook event. Human-approved only: the
     * caller must assert a human approved this exact order (e.g. an approval
     * step in n8n) — AI-drafted text alone must never create an order.
     * Requires orders:write + Idempotency-Key (route middleware). Prices and
     * stock resolve server-side via the shared bot order path, and one event
     * can produce at most one order.
     */
    public function order(Request $request, int $id, BotApiController $orders)
    {
        $business = (int) $request->attributes->get('business_id');
        $data = $request->validate([
            'human_approved' => 'required|accepted',
            'approved_by' => 'nullable|string|max:120',
            'customer.name' => 'required|string|max:120',
            'customer.phone' => 'required|string|max:20',
            'customer.address' => 'nullable|string|max:255',
            'customer.area' => 'nullable|string|max:120',
            'customer.district' => 'nullable|string|max:120',
            'items' => 'required|array|min:1|max:100',
            'items.*.product_id' => 'required|integer',
            'items.*.variant_id' => 'nullable|integer',
            'items.*.quantity' => 'required|integer|min:1|max:1000000',
            'payment_method' => 'nullable|in:cash,card,bkash,nagad,rocket,bank,cod,other',
            'shipping_charge' => 'nullable|numeric|min:0|max:9999999999.99|decimal:0,2',
            'paid_amount' => 'nullable|numeric|min:0|max:9999999999.99|decimal:0,2',
            'notes' => 'nullable|string|max:1000',
        ]);

        $event = FacebookInboxEvent::where('business_id', $business)->whereKey($id)->firstOrFail();
        if ($event->order_id) {
            return response()->json(['error' => ['code' => 'order_already_created', 'message' => 'An order was already created from this event.', 'order_id' => $event->order_id]], 409);
        }
        if (!in_array($event->status, ['review', 'handover', 'sent'], true)) {
            return response()->json(['error' => ['code' => 'event_not_ready', 'message' => 'Wait for processing/review to finish before creating an order from this event.']], 409);
        }

        $data['source'] = 'messenger';
        $data['notes'] = trim(($data['notes'] ?? '').' [Facebook event #'.$event->id
            .(!empty($data['approved_by']) ? ', approved by '.$data['approved_by'] : '').']');
        unset($data['human_approved'], $data['approved_by']);

        $response = $orders->createOrder($data, $business, $request->attributes->get('bot_actor_id'));
        if ($response->getStatusCode() === 201) {
            $payload = json_decode($response->getContent(), true);
            $orderId = \App\Models\Order::where('business_id', $business)
                ->where('order_number', $payload['order_number'] ?? '')->value('id');
            // Guard against a concurrent second order for the same event.
            $linked = FacebookInboxEvent::whereKey($event->id)->whereNull('order_id')
                ->update(['order_id' => $orderId, 'reason' => 'Order '.($payload['order_number'] ?? '').' created after human approval.']);
            $payload['event_id'] = $event->id;
            $payload['event_linked'] = (bool) $linked;

            return response()->json($payload, 201);
        }

        return $response;
    }
}
