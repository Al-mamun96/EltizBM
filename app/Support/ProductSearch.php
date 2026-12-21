<?php
namespace App\Support;

/**
 * SKU-friendly product search scoring.
 *
 * Staff search by shorthand SKU fragments such as "w50/21" (White, size
 * 50/21). The stored SKU may be exactly that, contain it as a substring
 * ("ALB-W50/21"), or split it across separators ("ALB-W-50/21",
 * "W 50/21"). Matching therefore checks the full query, its alphanumeric
 * form, and its separator-split parts against product + variant SKUs,
 * barcodes and names, with exact SKU matches ranked first.
 */
class ProductSearch
{
    public static function normalize(?string $s): string
    {
        return mb_strtolower(trim((string) $s));
    }

    /** Alphanumeric-only form: "w50/21" -> "w5021", "ALB-W-50/21" -> "albw5021". */
    public static function compact(?string $s): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', self::normalize($s)) ?? '';
    }

    /** Query terms: whitespace tokens plus separator-split parts. */
    public static function terms(string $query): array
    {
        $query = self::normalize($query);
        $terms = preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($terms as $t) {
            foreach (preg_split('/[^\p{L}\p{N}]+/u', $t, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                $terms[] = $part;
            }
        }
        return array_values(array_unique(array_filter($terms, fn ($t) => mb_strlen($t) >= 2)));
    }

    /**
     * Score a product (object/array with name, sku, barcode and optional
     * variants each with name/sku/attributes) against a query.
     * Returns 0 when it should not be shown.
     */
    public static function score($product, string $query): int
    {
        $q = self::normalize($query);
        if ($q === '') return 1;
        $get = fn ($o, $k) => is_array($o) ? ($o[$k] ?? null) : ($o->$k ?? null);

        $skus = array_filter([$get($product, 'sku'), $get($product, 'barcode')]);
        $names = array_filter([$get($product, 'name')]);
        foreach ((array) ($get($product, 'variants') ?? []) as $v) {
            if ($get($v, 'sku')) $skus[] = $get($v, 'sku');
            if ($get($v, 'name')) $names[] = $get($v, 'name');
            $attrs = $get($v, 'attributes');
            if ($attrs) $names[] = is_string($attrs) ? $attrs : json_encode($attrs);
        }

        $compactQ = self::compact($q);
        $best = 0;
        foreach ($skus as $sku) {
            $s = self::normalize($sku);
            if ($s === $q) $best = max($best, 1000);                       // exact SKU
            elseif (str_contains($s, $q)) $best = max($best, 900);        // SKU substring incl. slashes
            elseif ($compactQ !== '' && self::compact($s) === $compactQ) $best = max($best, 950);
            elseif ($compactQ !== '' && str_contains(self::compact($s), $compactQ)) $best = max($best, 850);
        }
        if ($best > 0) return $best;

        // Otherwise every whitespace token must match somewhere, where a
        // token may match by its separator-split parts ("w50/21" matching
        // SKU "ALB-W-50/21" via parts w50 + 21, or name "White 50/21").
        $haystack = self::normalize(implode(' ', array_merge($names, $skus)));
        $compactHay = self::compact($haystack);
        $score = 0;
        foreach (preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            if (mb_strlen($token) < 2) continue;
            if (str_contains($haystack, $token)) { $score += 100; continue; }
            if (self::compact($token) !== '' && str_contains($compactHay, self::compact($token))) { $score += 90; continue; }
            $parts = array_filter(preg_split('/[^\p{L}\p{N}]+/u', $token, -1, PREG_SPLIT_NO_EMPTY) ?: [],
                fn ($p) => mb_strlen($p) >= 2);
            // Also split a leading letter from digits: "w50" -> "w","50" so
            // it can match "White 50/21" / SKU "W-50/21" style records.
            $expanded = [];
            foreach ($parts as $p) {
                $expanded[] = $p;
                if (preg_match('/^(\p{L}+)(\d+)$/u', $p, $m)) { $expanded[] = $m[1]; $expanded[] = $m[2]; }
            }
            $matched = 0;
            foreach (array_unique($expanded) as $part) {
                if (str_contains($haystack, $part) || str_contains($compactHay, $part)) $matched++;
            }
            // Letter parts (e.g. "w" for White) must appear too, so a
            // black 50/21 does not match a "w50/21" search on numbers alone.
            $alpha = array_filter(array_unique($expanded), fn ($p) => preg_match('/\p{L}/u', $p));
            $alphaOk = !$alpha || collect($alpha)->contains(fn ($p) => str_contains($haystack, $p));
            if ($parts && $alphaOk && $matched >= count($parts)) { $score += 60; continue; }
            return 0; // a token matched nothing -> not a result
        }
        return $score;
    }

    /** Escape LIKE wildcards so %/_ in a query are literal. */
    public static function likeEscape(string $s): string
    {
        return addcslashes($s, '%_\\');
    }
}
