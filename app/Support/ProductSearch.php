<?php
namespace App\Support;

/**
 * Staff shorthand product search.
 *
 * Staff type things like "w50/21" meaning colour White, size 50/21 — the
 * stored product is e.g. "Al Baseet Arabian Jubba White - 50 / 21" with an
 * unrelated SKU (VAR-761), so this is NOT a SKU search. The leading letter
 * is a colour initial (w=white, b=black, ...) and must match that colour
 * word exactly, and the size pair must match exactly; a black 50/21 or a
 * white 52 must not appear. Exact colour+size matches rank first.
 *
 * Plain multi-token queries ("baseet white 52") require every token to
 * match a whole word (or word prefix for words of 3+ letters) in the
 * name/variant/SKU — substring hits inside other words ("w" in "Wear",
 * "21" inside a longer number) do not count, which keeps result counts
 * small. A genuine exact SKU/barcode still ranks above everything.
 */
class ProductSearch
{
    /** Colour initial -> colour words it can mean, best first. */
    private const COLOUR_INITIALS = [
        'w' => ['white'],
        'b' => ['black', 'blue', 'brown'],
        'a' => ['ash'],
        'g' => ['grey', 'gray', 'green', 'golden'],
        'm' => ['maroon', 'mint', 'magenta'],
        'n' => ['navy'],
        'c' => ['cream', 'coffee', 'charcoal', 'chocolate'],
        's' => ['sky', 'silver'],
        'p' => ['pink', 'purple', 'peach'],
        'r' => ['red'],
        'o' => ['olive', 'orange', 'offwhite'],
        'y' => ['yellow'],
        't' => ['teal', 'turquoise'],
        'v' => ['violet'],
        'k' => ['khaki', 'kalo'],
        'l' => ['lavender', 'lal'],
        'd' => ['deep'],
    ];

    public static function normalize(?string $s): string
    {
        return mb_strtolower(trim((string) $s));
    }

    /** Alphanumeric-only form: "w50/21" -> "w5021". */
    public static function compact(?string $s): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', self::normalize($s)) ?? '';
    }

    /** Whole words of a string, lowercased. */
    public static function words(?string $s): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', self::normalize($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Parse a colour-initial size shorthand token.
     * "w50/21" -> ['colours'=>['white'], 'size'=>'50/21', 'parts'=>['50','21']]
     * "b52"    -> ['colours'=>['black','blue','brown'], 'size'=>'52', ...]
     * Returns null for non-shorthand tokens.
     */
    public static function parseShorthand(string $token): ?array
    {
        $token = self::normalize($token);
        if (!preg_match('/^([a-z])(\d{2,3})(?:\/(\d{1,3}))?$/', $token, $m)) return null;
        $colours = self::COLOUR_INITIALS[$m[1]] ?? null;
        if (!$colours) return null;
        $parts = [$m[2]];
        if (!empty($m[3])) $parts[] = $m[3];
        return ['colours' => $colours, 'size' => implode('/', $parts), 'parts' => $parts];
    }

    /**
     * Candidate-fetch terms for the DB LIKE pre-filter. Includes the
     * expanded colour word so "w50/21" fetches "White ... 50 / 21" rows
     * even though the literal query never appears in the name.
     */
    public static function terms(string $query): array
    {
        $terms = [];
        foreach (preg_split('/\s+/u', self::normalize($query), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $t) {
            $terms[] = $t;
            if ($sh = self::parseShorthand($t)) {
                foreach ($sh['colours'] as $c) $terms[] = $c;
                $terms[] = $sh['size'];
                foreach ($sh['parts'] as $p) $terms[] = $p;
            }
            foreach (self::words($t) as $part) {
                if (mb_strlen($part) >= 2) $terms[] = $part;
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

        $skus = array_values(array_filter([$get($product, 'sku'), $get($product, 'barcode')]));
        $names = array_values(array_filter([$get($product, 'name')]));
        foreach ((array) ($get($product, 'variants') ?? []) as $v) {
            if ($get($v, 'sku')) $skus[] = $get($v, 'sku');
            if ($get($v, 'name')) $names[] = $get($v, 'name');
            $attrs = $get($v, 'attributes');
            if ($attrs) $names[] = is_string($attrs) ? $attrs : json_encode($attrs);
        }
        $nameText = self::normalize(implode(' ', $names));
        $nameWords = self::words($nameText);
        $allWords = array_merge($nameWords, self::words(implode(' ', $skus)));

        // Genuine exact SKU/barcode beats everything.
        foreach ($skus as $sku) {
            if (self::normalize($sku) === $q) return 1000;
        }

        $score = 0;
        foreach (preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            // Stray single letters are ignored, but a single digit is a
            // real size/number token: it must match a whole word exactly
            // ("baseet 5" must not match size 50), never be skipped.
            if (mb_strlen($token) < 2 && !ctype_digit($token)) continue;

            // Colour-initial size shorthand: colour word AND exact size
            // pair are both mandatory.
            if ($sh = self::parseShorthand($token)) {
                // Records whose SKU literally embeds the shorthand still match.
                foreach ($skus as $sku) {
                    if (str_contains(self::normalize($sku), $token)
                        || str_contains(self::compact($sku), self::compact($token))) {
                        $score += 950;
                        continue 2;
                    }
                }
                $colourRank = null;
                foreach ($sh['colours'] as $i => $colour) {
                    if (in_array($colour, $nameWords, true)) { $colourRank = $i; break; }
                }
                if ($colourRank === null) return 0;
                // Exact "50 / 21" / "50/21" in the name, else both size
                // numbers present as whole words.
                $sizePattern = '/(?<!\d)' . implode('\s*\/\s*', array_map(fn ($p) => preg_quote($p, '/'), $sh['parts'])) . '(?!\d)/';
                if (preg_match($sizePattern, $nameText)) {
                    $score += 980 - $colourRank * 10;
                } elseif (count($sh['parts']) > 1
                    && !array_diff($sh['parts'], $nameWords)) {
                    $score += 900 - $colourRank * 10;
                } else {
                    return 0;
                }
                continue;
            }

            // Size pair typed plainly, e.g. "50/21": exact pair required.
            if (preg_match('/^(\d{1,3})\/(\d{1,3})$/', $token, $m)) {
                if (preg_match('/(?<!\d)' . $m[1] . '\s*\/\s*' . $m[2] . '(?!\d)/', $nameText)) {
                    $score += 300;
                    continue;
                }
                return 0;
            }

            // SKU fragment (contains a digit or separator): substring of a
            // SKU/barcode is fine, e.g. "var-761" or "761". A single digit
            // is too loose for substring matching; it falls through to the
            // whole-word check below.
            $skuHit = false;
            foreach (mb_strlen($token) >= 2 ? $skus : [] as $sku) {
                $s = self::normalize($sku);
                if (str_contains($s, $token)) { $skuHit = true; break; }
            }
            if ($skuHit) { $score += 400; continue; }

            // Plain word/number token: whole-word match, or word-prefix
            // for alphabetic tokens of 3+ letters ("baseet", "whi").
            // Numbers must match a whole word exactly.
            $matched = false;
            foreach ($allWords as $w) {
                if ($w === $token) { $matched = true; break; }
                if (mb_strlen($token) >= 3 && preg_match('/^\p{L}+$/u', $token)
                    && str_starts_with($w, $token)) { $matched = true; break; }
            }
            if (!$matched) return 0;
            $score += 100;
        }
        return $score;
    }

    /** Escape LIKE wildcards so %/_ in a query are literal. */
    public static function likeEscape(string $s): string
    {
        return addcslashes($s, '%_\\');
    }
}
