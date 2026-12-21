<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;

/**
 * Bulk SKU assignment for Al Baseet and Rayaan Classic jubba variations only.
 *
 * Colours: White W, Black B, Ash A, Cream C. 13 sizes each.
 *   Al Baseet      -> W50/21      (colour letter + size)
 *   Rayaan Classic -> RC W50/21   (RC + space + colour letter + size)
 *
 * Matches existing variation products by family + colour + size parsed from
 * the product name (e.g. "Al Baseet Arabian Jubba White - 50 / 21").
 * Never creates or deletes anything; duplicates/unmatched are reported and
 * skipped on apply.
 */
class JubbaSkuAssignment
{
    public const COLOURS = ['White' => 'W', 'Black' => 'B', 'Ash' => 'A', 'Cream' => 'C'];

    public const SIZES = [
        '50/21', '50/22', '52/21', '52/22', '52/23', '54/21', '54/22',
        '54/23', '54/24', '56/22', '56/23', '56/24', '56/25',
    ];

    /** family key => [name needle, sku prefix] */
    public const FAMILIES = [
        'al_baseet' => ['label' => 'Al Baseet', 'needle' => 'al baseet', 'prefix' => ''],
        'rayaan'    => ['label' => 'Rayaan Classic', 'needle' => 'rayaan classic', 'prefix' => 'RC '],
    ];

    public static function skuFor(string $family, string $colour, string $size): string
    {
        return self::FAMILIES[$family]['prefix'] . self::COLOURS[$colour] . $size;
    }

    /** Parse family/colour/size from a product name. Null when not in scope. */
    public static function parse(string $name): ?array
    {
        $lower = strtolower($name);
        // "AL Baseet & Rayaan Classic Mixed" is a different product.
        if (str_contains($lower, 'mixed')) return null;

        $family = null;
        foreach (self::FAMILIES as $key => $f) {
            if (str_contains($lower, $f['needle'])) { $family = $key; break; }
        }
        if (!$family) return null;

        $colour = null;
        foreach (self::COLOURS as $c => $letter) {
            if (preg_match('/\b' . strtolower($c) . '\b/', $lower)) { $colour = $c; break; }
        }
        $size = null;
        if (preg_match('/\b(50|52|54|56)\s*\/\s*(21|22|23|24|25)\b/', $name, $m)) {
            $candidate = $m[1] . '/' . $m[2];
            if (in_array($candidate, self::SIZES, true)) $size = $candidate;
        }

        return ['family' => $family, 'colour' => $colour, 'size' => $size];
    }

    /**
     * Build the assignment plan for a business. Read-only.
     *
     * @return array{matched: array, duplicates: array, missing: array,
     *               unmatched: array, collisions: array, counts: array}
     */
    public static function preview(int $businessId): array
    {
        $products = Product::where('business_id', $businessId)
            ->where(fn ($q) => $q->where('name', 'like', '%Baseet%')
                                 ->orWhere('name', 'like', '%Rayaan Classic%'))
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'sku', 'type', 'woo_product_id']);

        $matched = $unmatched = $byCombo = [];
        foreach ($products as $p) {
            $parsed = self::parse($p->name);
            if (!$parsed) continue; // e.g. Mixed product: out of scope
            if (!$parsed['colour'] || !$parsed['size']) {
                // Parent variable products have no colour/size: expected.
                if (($p->type ?? '') !== 'variable') {
                    $unmatched[] = ['id' => $p->id, 'name' => $p->name, 'sku' => $p->sku];
                }
                continue;
            }
            $row = [
                'id' => $p->id, 'name' => $p->name, 'old_sku' => $p->sku,
                'family' => $parsed['family'], 'colour' => $parsed['colour'],
                'size' => $parsed['size'],
                'new_sku' => self::skuFor($parsed['family'], $parsed['colour'], $parsed['size']),
                'woo_product_id' => $p->woo_product_id,
            ];
            $matched[] = $row;
            $byCombo[$parsed['family'] . '|' . $parsed['colour'] . '|' . $parsed['size']][] = $row;
        }

        $duplicates = [];
        foreach ($byCombo as $combo => $rows) {
            if (count($rows) > 1) $duplicates[$combo] = $rows;
        }

        // Expected combos with no product at all.
        $missing = [];
        foreach (self::FAMILIES as $family => $f) {
            foreach (self::COLOURS as $colour => $letter) {
                foreach (self::SIZES as $size) {
                    if (!isset($byCombo["{$family}|{$colour}|{$size}"])) {
                        $missing[] = ['family' => $f['label'], 'colour' => $colour,
                                      'size' => $size, 'sku' => self::skuFor($family, $colour, $size)];
                    }
                }
            }
        }

        // New SKU already used by a product outside the matched set.
        $matchedIds = collect($matched)->pluck('id')->all();
        $newSkus = collect($matched)->pluck('new_sku')->unique()->all();
        $collisions = Product::where('business_id', $businessId)
            ->whereIn('sku', $newSkus)->whereNotIn('id', $matchedIds ?: [0])
            ->get(['id', 'name', 'sku'])
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'sku' => $p->sku])->all();

        $counts = [
            'matched' => count($matched),
            'already_correct' => collect($matched)->where(fn ($r) => $r['old_sku'] === $r['new_sku'])->count(),
            'to_update' => collect($matched)->where(fn ($r) => $r['old_sku'] !== $r['new_sku'])->count(),
            'duplicate_combos' => count($duplicates),
            'missing' => count($missing),
            'unmatched' => count($unmatched),
            'collisions' => count($collisions),
        ];

        return compact('matched', 'duplicates', 'missing', 'unmatched', 'collisions', 'counts');
    }

    /**
     * Apply the plan: update product sku + matching ProductVariant sku.
     * Duplicate combos and colliding SKUs are skipped, never deleted/created.
     */
    public static function apply(int $businessId): array
    {
        $plan = self::preview($businessId);
        $dupCombos = array_keys($plan['duplicates']);
        $collidingSkus = collect($plan['collisions'])->pluck('sku')->all();

        $updated = $skippedDuplicate = $skippedCollision = $variantRows = 0;

        DB::transaction(function () use ($plan, $dupCombos, $collidingSkus, $businessId,
                                         &$updated, &$skippedDuplicate, &$skippedCollision, &$variantRows) {
            foreach ($plan['matched'] as $row) {
                $combo = "{$row['family']}|{$row['colour']}|{$row['size']}";
                if (in_array($combo, $dupCombos, true)) { $skippedDuplicate++; continue; }
                if (in_array($row['new_sku'], $collidingSkus, true)) { $skippedCollision++; continue; }

                Product::where('business_id', $businessId)->where('id', $row['id'])
                    ->update(['sku' => $row['new_sku']]);
                $updated++;

                // Keep the parent's ProductVariant row in step (matched by
                // Woo variation id, which equals the variation product's
                // woo_product_id).
                if ($row['woo_product_id']) {
                    $variantRows += ProductVariant::where('woo_variant_id', $row['woo_product_id'])
                        ->whereHas('product', fn ($q) => $q->where('business_id', $businessId))
                        ->update(['sku' => $row['new_sku']]);
                }
            }
        });

        return [
            'updated' => $updated,
            'skipped_duplicate' => $skippedDuplicate,
            'skipped_collision' => $skippedCollision,
            'variant_rows_updated' => $variantRows,
            'missing' => $plan['counts']['missing'],
            'unmatched' => $plan['counts']['unmatched'],
        ];
    }
}
