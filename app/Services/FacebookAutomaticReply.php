<?php

namespace App\Services;

use App\Models\FacebookInboxEvent;
use App\Models\FacebookProductMapping;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Owner-enabled automatic replies for mapped Ad/Post products.
 *
 * The reply text is ALWAYS generated here from current ERP facts (price,
 * variant names/attributes, stock status). Arbitrary AI text is never sent
 * automatically. Anything outside the allowlisted intents below — discounts,
 * delivery, complaints, order/payment requests, ambiguous product — fails
 * closed to human review.
 *
 * Customers never see an exact stock count: availability is reported as
 * available / limited / out of stock using the product's low_stock_alert
 * threshold (see Product::stockStatus()).
 */
class FacebookAutomaticReply
{
    /** Words that never change the intent of a short product question. */
    private const FILLER = [
        'bhai', 'vai', 'apu', 'please', 'pls', 'plz', 'kindly', 'hello', 'hi',
        'assalamu', 'alaikum', 'assalamualaikum', 'janaben', 'bolben', 'bolun',
        'ektu', 'ki', 'ta', 'ti', 'the', 'is', 'it', 'this', 'that', 'me',
        'ভাই', 'আপু', 'প্লিজ', 'জানাবেন', 'বলবেন', 'কি', 'টা', 'টি',
    ];

    /** Topics with no authoritative ERP data or needing a human decision. */
    private const BLOCKED = [
        'discount', 'offer', 'kom', 'delivery', 'charge', 'courier', 'pathaben',
        'pathano', 'kobe', 'refund', 'exchange', 'return', 'complaint', 'kharap',
        'order', 'kinbo', 'kinte', 'nibo', 'nite', 'book', 'payment', 'bkash',
        'nagad', 'cod', 'cash', 'wholesale', 'warranty', 'guarantee', 'address',
        'location', 'shop', 'showroom', 'phone', 'number', 'call',
        'ডিসকাউন্ট', 'অফার', 'ডেলিভারি', 'চার্জ', 'কুরিয়ার', 'রিফান্ড',
        'এক্সচেঞ্জ', 'অর্ডার', 'কিনবো', 'কিনতে', 'নিবো', 'পেমেন্ট', 'বিকাশ',
    ];

    public function context(FacebookInboxEvent $e): ?FacebookProductMapping
    {
        $matches = [];
        foreach (['ad' => 'ad_id', 'post' => 'post_id'] as $type => $field) {
            $external = $e->payload[$field] ?? '';
            if ($external === '') {
                continue;
            }
            $m = FacebookProductMapping::with('product.variants')->where('business_id', $e->business_id)->where('page_id', $e->page_id)->where('source_type', $type)->where('external_id', $external)->first();
            if ($m && $m->product && $m->product->business_id === $e->business_id && $m->product->is_active) {
                $matches[] = $m;
            }
        }
        if (count(array_unique(array_map(fn ($m) => $m->product_id, $matches))) !== 1) {
            return null;
        }
        foreach ($matches as $m) {
            if (! $m->auto_reply) {
                return $m;
            }
        }

        return $matches[0] ?? null;
    }

    public function attempt(int $business, int $id): array
    {
        $e = FacebookInboxEvent::where('business_id', $business)->whereKey($id)->firstOrFail();
        if (! in_array($e->status, ['review', 'handover'], true)) {
            return ['sent' => false, 'reason' => 'Event is not ready for an automatic reply.'];
        }
        $mapping = $this->context($e);
        if (! $mapping || ! $mapping->auto_reply) {
            return ['sent' => false, 'reason' => 'No enabled and unambiguous product rule.'];
        }

        // Voice notes: the n8n media branch stores its transcript in the
        // encrypted payload (draft endpoint, audio events only). It is
        // matched against the exact same allowlist as typed text, and the
        // reply is still generated here from ERP facts. Image extractions
        // are never stored for this path, so no auto-reply can be based
        // solely on what a model thinks a screenshot shows.
        $question = trim((string) ($e->payload['text'] ?? '').' '.(string) ($e->payload['media_transcript'] ?? ''));
        $text = $this->buildReply($mapping->product, $question);
        if ($text === null) {
            return ['sent' => false, 'reason' => 'Question requires human review.'];
        }

        try {
            // Comments: details go privately (one private reply per comment),
            // with only a short confirmation under the public comment.
            $confirmation = $e->kind === 'comment'
                ? 'Assalamu alaikum, details inbox e pathiyechi. / বিস্তারিত আপনার ইনবক্সে পাঠানো হয়েছে।'
                : null;
            $r = app(FacebookReplySender::class)->send($business, $id, $text, null, 'mapping:'.$mapping->id, $confirmation);

            return ['sent' => $r->status === 'sent', 'status' => $r->status, 'delivery_mode' => $r->delivery_mode];
        } catch (ValidationException) {
            return ['sent' => false, 'reason' => 'Reply needs manual review or the messaging window has expired.'];
        }
    }

    /**
     * Build a server-generated reply, or null when the question is outside
     * the allowlist and must go to a human.
     */
    public function buildReply(Product $p, string $raw): ?string
    {
        $tokens = $this->tokens($raw);
        $meaningful = array_values(array_diff($tokens, self::FILLER));
        if ($meaningful === [] || count($meaningful) > 16) {
            return null;
        }
        if (array_intersect($meaningful, self::BLOCKED) !== []) {
            return null;
        }

        // A named colour/size that this product does not have must not be
        // answered with product-level availability.
        $knownColours = ['black', 'white', 'grey', 'gray', 'ash', 'maroon', 'red', 'blue', 'green', 'cream', 'brown', 'navy', 'olive', 'pink', 'purple', 'yellow', 'orange', 'beige', 'golden', 'silver',
            'কালো', 'সাদা', 'ধূসর', 'মেরুন', 'লাল', 'নীল', 'সবুজ', 'ক্রিম', 'বাদামি'];
        $variantTokenSet = [];
        foreach ($p->variants ?? [] as $v) {
            $variantTokenSet = array_merge($variantTokenSet, $this->variantTokens($v));
        }
        foreach ($meaningful as $token) {
            if ((in_array($token, $knownColours, true) || preg_match('/^\d{2,3}(?:\/\d{1,2})?$/', $token))
                && ($p->variants ?? collect())->isNotEmpty()
                && !in_array($token, $variantTokenSet, true)) {
                return null;
            }
        }

        $lang = $this->language($raw, $meaningful);
        $variants = $p->variants ?? collect();
        $mentioned = $this->mentionedVariantTokens($variants, $meaningful);
        $candidates = $mentioned === [] ? collect() : $variants->filter(
            fn ($v) => array_diff($mentioned, $this->variantTokens($v)) === []
        )->values();

        $asksPrice = $this->hasAny($meaningful, ['price', 'dam', 'koto', 'taka', 'rate', 'দাম', 'কত', 'টাকা', 'প্রাইস']);
        $asksStock = $this->hasAny($meaningful, ['available', 'stock', 'ache', 'ase', 'pawa', 'paoa', 'hobe', 'আছে', 'স্টক', 'পাওয়া', 'পাওয়া', 'হবে']);
        // "black 42 size ache?" names a variant: that is an availability
        // question, not a request to list every size.
        $asksSizes = $mentioned === [] && $this->hasAny($meaningful, ['size', 'sizes', 'সাইজ', 'মাপ'])
            && ($this->hasAny($meaningful, ['ache', 'ase', 'available', 'options', 'আছে']) || count($meaningful) <= 3);
        $asksColours = $mentioned === [] && $this->hasAny($meaningful, ['color', 'colour', 'colors', 'colours', 'rong', 'কালার', 'রং', 'রঙ'])
            && ($this->hasAny($meaningful, ['ache', 'ase', 'available', 'options', 'আছে']) || count($meaningful) <= 3);

        // A bare variant mention ("black 42") implies an availability check.
        if (!$asksPrice && !$asksStock && !$asksSizes && !$asksColours) {
            if ($mentioned !== [] && $candidates->isNotEmpty()) {
                $asksStock = true;
            } else {
                return null;
            }
        }

        $parts = [];
        if ($asksSizes) {
            $sizes = $this->attributeOptions($variants, ['size', 'সাইজ'], numeric: true);
            if ($sizes === []) {
                return null; // No size data in ERP: never invent options.
            }
            $parts[] = $this->t($lang, 'Available sizes: ', 'Size gulo: ', 'সাইজগুলো: ').implode(', ', $sizes).'.';
        }
        if ($asksColours) {
            $colours = $this->attributeOptions($variants, ['colour', 'color', 'কালার', 'রং'], numeric: false);
            if ($colours === []) {
                return null;
            }
            $parts[] = $this->t($lang, 'Available colours: ', 'Colour gulo: ', 'কালারগুলো: ').implode(', ', $colours).'.';
        }
        if ($asksPrice) {
            $parts[] = $this->priceText($p, $candidates, $lang);
        }
        if ($asksStock) {
            $stock = $this->stockText($p, $candidates, $mentioned, $lang);
            if ($stock === null) {
                return null;
            }
            $parts[] = $stock;
        }

        return $p->name.' — '.implode(' ', $parts);
    }

    private function priceText(Product $p, Collection $candidates, string $lang): string
    {
        if ($candidates->count() === 1) {
            $v = $candidates->first();
            $price = (float) ($v->price ?? $p->current_price);

            return $this->t($lang, "{$v->name} price BDT ", "{$v->name} er dam ", "{$v->name} — দাম ")
                .number_format($price, 2).$this->t($lang, '.', ' taka.', ' টাকা।');
        }
        $prices = $p->variants->map(fn ($v) => (float) ($v->price ?? $p->current_price))->unique();
        if ($prices->count() > 1) {
            return $this->t($lang, 'Price BDT ', 'Dam ', 'দাম ')
                .number_format($prices->min(), 2).'–'.number_format($prices->max(), 2)
                .$this->t($lang, ' depending on size/colour.', ' taka (size/colour onujayi).', ' টাকা (সাইজ/কালার অনুযায়ী)।');
        }

        return $this->t($lang, 'Price BDT ', 'Dam ', 'দাম ')
            .number_format((float) $p->current_price, 2)
            .$this->t($lang, '.', ' taka.', ' টাকা।');
    }

    private function stockText(Product $p, Collection $candidates, array $mentioned, string $lang): ?string
    {
        if ($mentioned !== [] && $candidates->isEmpty()) {
            // Customer named a size/colour that does not exist for this
            // product. Fail closed to a human rather than claiming stock-out.
            return null;
        }
        if ($candidates->count() === 1) {
            $v = $candidates->first();

            return $v->name.' — '.$this->availabilityWording($p->variantStockStatus($v), $lang);
        }
        if ($candidates->count() > 1) {
            // e.g. "42 ache?" -> report each matching colour's availability.
            return $candidates->take(6)
                ->map(fn ($v) => $v->name.': '.$this->availabilityWording($p->variantStockStatus($v), $lang, short: true))
                ->implode('; ').'.';
        }

        return $this->availabilityWording($p->stockStatus(), $lang);
    }

    private function availabilityWording(string $status, string $lang, bool $short = false): string
    {
        return match ($status) {
            'out_of_stock' => $this->t($lang, 'currently out of stock.', 'ekhon stock out.', 'বর্তমানে স্টকে নেই।'),
            'low_stock' => $this->t($lang, 'available, but stock is limited.', 'ache, tobe stock limited.', 'আছে, তবে স্টক সীমিত।'),
            default => $short
                ? $this->t($lang, 'available', 'ache', 'আছে')
                : $this->t($lang, 'currently available.', 'ekhon available ache.', 'বর্তমানে পাওয়া যাচ্ছে।'),
        };
    }

    /** Distinct size/colour options from variant attributes, else names. */
    private function attributeOptions(Collection $variants, array $keys, bool $numeric): array
    {
        $values = [];
        foreach ($variants as $v) {
            foreach ((array) ($v->attributes ?? []) as $key => $value) {
                if (in_array(mb_strtolower((string) $key), $keys, true) && is_scalar($value) && trim((string) $value) !== '') {
                    $values[] = trim((string) $value);
                }
            }
        }
        if ($values === [] && $numeric) {
            // Fall back to numeric tokens in variant names ("Black 42").
            foreach ($variants as $v) {
                foreach ($this->variantTokens($v) as $token) {
                    if (preg_match('/^\d+(?:\/\d+)?$/', $token)) {
                        $values[] = $token;
                    }
                }
            }
        }

        return array_values(array_unique($values));
    }

    private function mentionedVariantTokens(Collection $variants, array $meaningful): array
    {
        $all = [];
        foreach ($variants as $v) {
            $all = array_merge($all, $this->variantTokens($v));
        }

        return array_values(array_intersect($meaningful, array_unique($all)));
    }

    /** Significant tokens of a variant: name words + attribute values. */
    private function variantTokens(ProductVariant $v): array
    {
        $text = $v->name;
        foreach ((array) ($v->attributes ?? []) as $value) {
            if (is_scalar($value)) {
                $text .= ' '.$value;
            }
        }

        return array_values(array_filter(
            $this->tokens($text),
            fn ($t) => mb_strlen($t) >= 2 && !in_array($t, ['size', 'colour', 'color', 'সাইজ', 'কালার'], true)
        ));
    }

    private function tokens(string $text): array
    {
        $text = mb_strtolower(trim($text));
        $parts = preg_split('/[^\p{L}\p{N}\/]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_map(fn ($t) => trim($t, '/'), $parts));
    }

    private function hasAny(array $tokens, array $words): bool
    {
        return array_intersect($tokens, $words) !== [];
    }

    private function language(string $raw, array $tokens): string
    {
        if (preg_match('/[\x{0980}-\x{09FF}]/u', $raw)) {
            return 'bn';
        }
        $banglish = ['dam', 'koto', 'ache', 'ase', 'taka', 'rong', 'pawa', 'hobe', 'bhai', 'vai', 'apu', 'ki'];
        $english = ['price', 'available', 'size', 'sizes', 'color', 'colour', 'colors', 'colours', 'stock'];

        return $this->hasAny($tokens, $banglish) || !$this->hasAny($tokens, $english) ? 'banglish' : 'en';
    }

    private function t(string $lang, string $en, string $banglish, string $bn): string
    {
        return match ($lang) {
            'bn' => $bn,
            'en' => $en,
            default => $banglish,
        };
    }
}
