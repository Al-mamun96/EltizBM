<?php

namespace App\Services;

use App\Models\AiKnowledgeSheet;
use App\Models\Product;

/**
 * Server-side gate for AI direct sends. The model may draft, but a reply is
 * only sent automatically when the intent is allowlisted, confidence is high
 * and every number in the reply exists in ERP/sheet data (or in the
 * customer's own message). Anything else becomes a human handover.
 */
class AiDirectReplyGuard
{
    public const ALLOWED_INTENTS = ['price', 'size', 'stock', 'delivery', 'faq', 'clarify', 'screenshot_ask', 'continue'];

    public const BLOCKED_INTENTS = ['complaint', 'payment', 'order', 'order_status', 'discount', 'support', 'unknown'];

    /** @return array{ok: bool, reason: ?string} */
    public function check(int $business, string $intent, float $confidence, string $reply, string $customerText = ''): array
    {
        if (! in_array($intent, self::ALLOWED_INTENTS, true)) {
            return ['ok' => false, 'reason' => 'Intent "'.$intent.'" is not allowlisted for direct send.'];
        }
        if ($confidence < 0.85) {
            return ['ok' => false, 'reason' => 'Confidence below 0.85 for direct send.'];
        }
        if (trim($reply) === '') {
            return ['ok' => false, 'reason' => 'Empty reply cannot be sent directly.'];
        }
        // Screenshot/clarify/continue replies must never quote a price.
        if (in_array($intent, ['screenshot_ask', 'clarify', 'continue'], true)
            && preg_match('/(টাকা|taka|tk|৳)/iu', $reply)) {
            return ['ok' => false, 'reason' => 'Clarifying reply must not quote money.'];
        }

        $allowed = $this->allowedNumbers($business, $customerText);
        foreach ($this->numbersIn($reply) as $number) {
            if (! isset($allowed[$number])) {
                return ['ok' => false, 'reason' => 'Number '.$number.' in reply is not in ERP/sheet data.'];
            }
        }

        return ['ok' => true, 'reason' => null];
    }

    /** @return array<string, true> normalized number => true */
    public function allowedNumbers(int $business, string $customerText = ''): array
    {
        $allowed = [];
        // Small counts ("2 ta color ache") are safe.
        for ($i = 0; $i <= 12; $i++) {
            $allowed[(string) $i] = true;
        }
        foreach ($this->numbersIn($customerText) as $n) {
            $allowed[$n] = true;
        }

        $sheet = AiKnowledgeSheet::activeFor($business);
        if ($sheet) {
            $this->collectNumbers($sheet->payload, $allowed);
        }

        Product::where('business_id', $business)->where('is_active', true)
            ->select(['id', 'price', 'sale_price'])
            ->chunk(200, function ($products) use (&$allowed) {
                foreach ($products as $product) {
                    foreach ([$product->price, $product->sale_price] as $price) {
                        if ($price !== null) {
                            $allowed[$this->normalizeNumber((string) $price)] = true;
                        }
                    }
                }
            });

        return $allowed;
    }

    private function collectNumbers(mixed $value, array &$allowed): void
    {
        if (is_int($value) || is_float($value)) {
            $allowed[$this->normalizeNumber((string) $value)] = true;

            return;
        }
        if (is_string($value)) {
            // Skip stock snapshots: exact stock counts must come from live ERP
            // reads in the workflow and are never quoted from the sheet.
            foreach ($this->numbersIn($value) as $n) {
                $allowed[$n] = true;
            }

            return;
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_string($key) && str_contains($key, 'stock')) {
                    continue;
                }
                $this->collectNumbers($item, $allowed);
            }
        }
    }

    /** @return string[] normalized numbers found in text (Bangla digits folded) */
    public function numbersIn(string $text): array
    {
        $folded = strtr($text, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        $folded = str_replace(',', '', $folded);
        preg_match_all('/\d+(?:\.\d+)?/', $folded, $matches);

        return array_values(array_unique(array_map(fn ($n) => $this->normalizeNumber($n), $matches[0])));
    }

    private function normalizeNumber(string $number): string
    {
        $float = (float) $number;

        return $float === floor($float) ? (string) (int) $float : rtrim(rtrim(number_format($float, 2, '.', ''), '0'), '.');
    }
}
