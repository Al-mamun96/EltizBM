<?php
namespace App\Support;

/**
 * Display-only grouping: many catalogs store each size/colour variation as a
 * separate product ("Al Baseet Jubba - White / 52", "Al Baseet Jubba Black").
 * This groups them under one family name for listing/search WITHOUT merging
 * or changing any product data.
 */
class ProductFamily
{
    private const COLOURS = ['white','black','ash','grey','gray','maroon','blue','navy','green','olive','red','pink','purple','violet','yellow','orange','brown','beige','cream','golden','gold','silver','offwhite','sky','teal','turquoise','magenta','peach','lavender','mint','khaki','charcoal','burgundy','wine','coffee','chocolate','sada','kalo','lal','nil','sobuj','holud','beguni','golapi','komola','badami','akashi'];
    private const SIZES = ['size','s','m','l','xl','xxl','xxxl','xxxxl','small','medium','large','free'];

    public static function isColour(string $t): bool { return in_array(strtolower($t), self::COLOURS, true); }
    public static function isSize(string $t): bool
    {
        $t = strtolower($t);
        return in_array($t, self::SIZES, true) || (bool) preg_match('/^\d{2}(\.\d)?$/', $t);
    }

    /** Family (base) name: variation suffix after " - " and colour/size words stripped. */
    public static function baseName(?string $name): string
    {
        $name = trim((string) $name);
        // "Parent - White / 52" (Woo variation naming) -> "Parent"
        if (preg_match('/^(.+?)\s+-\s+(.+)$/u', $name, $m)) {
            $suffixWords = preg_split('/[^\p{L}\p{N}]+/u', $m[2], -1, PREG_SPLIT_NO_EMPTY);
            $allVariation = $suffixWords && collect($suffixWords)->every(
                fn ($w) => self::isColour($w) || self::isSize($w));
            if ($allVariation) $name = trim($m[1]);
        }
        $kept = preg_replace_callback('/[\p{L}\p{N}]+/u', function ($m) {
            return (self::isColour($m[0]) || self::isSize($m[0])) ? '' : $m[0];
        }, $name);
        $kept = trim(preg_replace('/\s+/u', ' ', preg_replace('/\s*[-–—\/|,()]\s*$/u', '', $kept)));
        return $kept !== '' ? $kept : trim((string) $name);
    }

    /** Variation label for one product within its family, e.g. "White · 52". */
    public static function variationLabel(?string $name): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', (string) $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $parts = [];
        foreach ($words as $w) {
            if (self::isColour($w) || (self::isSize($w) && strtolower($w) !== 'size')) $parts[] = ucfirst(strtolower($w));
        }
        return implode(' · ', array_unique($parts));
    }

    public static function key(?string $name): string
    {
        return mb_strtolower(self::baseName($name));
    }

    /**
     * Group a collection of Product models into families.
     * Returns [ ['name'=>, 'products'=>Collection, 'variation_count'=>, 'total_stock'=>,
     *             'in_stock_count'=>, 'price_min'=>, 'price_max'=>], ... ] sorted by name.
     * Parent variable products (type=variable) are not counted as variations
     * when sibling variation products exist, to avoid double-counting stock.
     */
    public static function group($products): array
    {
        $families = [];
        foreach ($products as $p) {
            $key = self::key($p->name);
            $families[$key] ??= ['name' => self::baseName($p->name), 'products' => collect()];
            $families[$key]['products']->push($p);
        }
        foreach ($families as &$f) {
            $items = $f['products'];
            $variations = $items->filter(fn ($p) => ($p->type ?? 'simple') !== 'variable');
            if ($variations->isEmpty()) $variations = $items;
            $f['variation_count'] = $variations->count();
            $f['total_stock'] = (int) $variations->sum(fn ($p) => method_exists($p, 'effectiveStock') ? $p->effectiveStock() : (int) $p->stock);
            $f['in_stock_count'] = $variations->filter(fn ($p) => (int) $p->stock > 0)->count();
            $prices = $variations->map(fn ($p) => (float) $p->current_price)->filter(fn ($v) => $v > 0);
            $f['price_min'] = $prices->min();
            $f['price_max'] = $prices->max();
            $f['products'] = $items->sortBy('name')->values();
        }
        unset($f);
        uasort($families, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
        return array_values($families);
    }
}
