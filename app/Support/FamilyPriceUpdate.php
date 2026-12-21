<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;

/**
 * Targeted selling-price update for three jubba families only:
 *   Al Baseet 1600, Rayaan Classic 1800, Al Arab Elite 2000.
 *
 * Scope logic (name-based, via ProductFamily::baseName so colour/size
 * variation suffixes are stripped first):
 *   - base name contains the family needle -> in scope
 *   - "Mixed" products (e.g. "AL Baseet & Rayaan Classic Mixed") -> excluded
 *   - "Al Arab Elite ... Deep" is a separate family -> excluded
 * Parents (type=variable) and every variation product are included.
 * Apply sets price = target and clears sale_price, so the selling price
 * (sale_price ?? price) is exactly the target. Nothing created/deleted.
 */
class FamilyPriceUpdate
{
    public const FAMILIES = [
        'al_baseet'    => ['label' => 'Al Baseet',      'needle' => 'al baseet',     'price' => 1600],
        'rayaan'       => ['label' => 'Rayaan Classic', 'needle' => 'rayaan classic','price' => 1800],
        'al_arab_elite'=> ['label' => 'Al Arab Elite',  'needle' => 'al arab elite', 'price' => 2000],
    ];

    /** Family key for a product name, or null when out of scope. */
    public static function classify(?string $name): ?string
    {
        $base = mb_strtolower(ProductFamily::baseName($name));
        if (str_contains($base, 'mixed')) return null;
        // "AL Arab Elite Arabian Jubba Deep" is its own family.
        if (preg_match('/\bdeep\b/', $base)) return null;
        foreach (self::FAMILIES as $key => $f) {
            if (str_contains($base, $f['needle'])) return $key;
        }
        return null;
    }

    public static function targetFor(string $family): int
    {
        return self::FAMILIES[$family]['price'];
    }

    /** Read-only plan: matched rows + per-family counts + excluded count. */
    public static function preview(int $businessId): array
    {
        $products = Product::where('business_id', $businessId)
            ->where(fn ($q) => $q->where('name', 'like', '%Baseet%')
                                 ->orWhere('name', 'like', '%Rayaan Classic%')
                                 ->orWhere('name', 'like', '%Arab Elite%'))
            ->orderBy('name')->orderBy('id')
            ->get(['id', 'name', 'sku', 'type', 'price', 'sale_price', 'woo_product_id']);

        $matched = [];
        $excluded = [];
        foreach ($products as $p) {
            $family = self::classify($p->name);
            if (!$family) { $excluded[] = ['id' => $p->id, 'name' => $p->name]; continue; }
            $target = self::targetFor($family);
            $matched[] = [
                'id' => $p->id, 'name' => $p->name, 'sku' => $p->sku,
                'type' => $p->type, 'family' => $family,
                'family_label' => self::FAMILIES[$family]['label'],
                'old_price' => (float) $p->price,
                'old_sale_price' => $p->sale_price !== null ? (float) $p->sale_price : null,
                'target' => $target,
                'already_correct' => (float) $p->price === (float) $target && $p->sale_price === null,
                'woo_product_id' => $p->woo_product_id,
            ];
        }

        $families = [];
        foreach (self::FAMILIES as $key => $f) {
            $rows = collect($matched)->where('family', $key);
            $families[$key] = [
                'label' => $f['label'], 'target' => $f['price'],
                'matched' => $rows->count(),
                'parents' => $rows->where('type', 'variable')->count(),
                'to_update' => $rows->where('already_correct', false)->count(),
                'already_correct' => $rows->where('already_correct', true)->count(),
                'current_min' => $rows->min(fn ($r) => $r['old_sale_price'] ?? $r['old_price']),
                'current_max' => $rows->max(fn ($r) => $r['old_sale_price'] ?? $r['old_price']),
            ];
        }

        return [
            'matched' => $matched,
            'excluded' => $excluded,
            'families' => $families,
            'counts' => [
                'matched' => count($matched),
                'to_update' => collect($matched)->where('already_correct', false)->count(),
                'already_correct' => collect($matched)->where('already_correct', true)->count(),
                'excluded' => count($excluded),
            ],
        ];
    }

    /** Apply: price = target, sale_price cleared; variant rows kept in step. */
    public static function apply(int $businessId): array
    {
        $plan = self::preview($businessId);
        $updated = $variantRows = 0;

        DB::transaction(function () use ($plan, $businessId, &$updated, &$variantRows) {
            foreach ($plan['matched'] as $row) {
                Product::where('business_id', $businessId)->where('id', $row['id'])
                    ->update(['price' => $row['target'], 'sale_price' => null]);
                $updated++;

                // Variant rows: children of a matched parent, or the row
                // pointing at a matched variation product (woo_variant_id).
                $variantRows += ProductVariant::where(function ($q) use ($row) {
                        $q->where('product_id', $row['id']);
                        if ($row['woo_product_id']) $q->orWhere('woo_variant_id', $row['woo_product_id']);
                    })
                    ->whereHas('product', fn ($q) => $q->where('business_id', $businessId))
                    ->update(['price' => $row['target']]);
            }
        });

        return [
            'updated' => $updated,
            'variant_rows_updated' => $variantRows,
            'excluded' => $plan['counts']['excluded'],
            'families' => $plan['families'],
        ];
    }
}
