<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Transaction;
use App\Services\StockService;
use App\Support\ProductDeletion;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Read-broad / write-narrow API consumed by the SufiAI n8n agent.
 * Auth + business scoping handled by BotTokenMiddleware (business_id attribute).
 * ERP is the source of truth: prices and stock are always resolved server-side.
 */
class BotApiController extends Controller
{
    private function bizId(Request $request): int
    {
        return (int) $request->attributes->get('business_id');
    }

    public function health(Request $request)
    {
        return response()->json(['ok' => true, 'business_id' => $this->bizId($request), 'time' => now()->toIso8601String()]);
    }

    // ---------------- Catalog (read) ----------------

    public function products(Request $request)
    {
        $bizId = $this->bizId($request);

        $query = Product::with(['variants', 'category', 'brand'])
            ->where('business_id', $bizId)
            ->where('is_active', true);

        if ($s = trim((string) $request->query('search'))) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            // Search product AND variant name/SKU/attributes, so "black 42"
            // style variant terms find their parent product.
            $query->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)->orWhere('sku', 'like', $like)
                    ->orWhereHas('variants', fn ($v) => $v->where('name', 'like', $like)
                        ->orWhere('sku', 'like', $like)
                        ->orWhere('attributes', 'like', $like));
            });
        }
        if ($cat = trim((string) $request->query('category'))) {
            $query->whereHas('category', fn ($c) => $c->where('name', 'like', "%{$cat}%"));
        }
        if ($since = trim((string) $request->query('updated_since'))) {
            $ts = strtotime($since);
            if ($ts === false) {
                return response()->json(['error' => ['code' => 'invalid_updated_since', 'message' => 'updated_since must be an ISO-8601 date/time.']], 422);
            }
            $query->where('updated_at', '>=', date('Y-m-d H:i:s', $ts));
        }

        // Backward compatible: `limit` still works; page/per_page add paging.
        $perPage = min(max((int) $request->query('per_page', $request->query('limit', 10)), 1), 500);
        $page = max((int) $request->query('page', 1), 1);
        $total = (clone $query)->count();
        $products = $query->orderByDesc('id')->forPage($page, $perPage)->get();

        return response()->json([
            'data' => $products->map(fn ($p) => $this->productPayload($p))->values(),
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $perPage > 0 ? (int) ceil($total / $perPage) : 1,
                'has_more' => ($page * $perPage) < $total,
            ],
        ]);
    }

    public function product(Request $request, int $id)
    {
        $bizId = $this->bizId($request);
        $product = Product::with(['variants', 'category', 'brand'])
            ->where('business_id', $bizId)->find($id);

        if (! $product) {
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'Product not found.']], 404);
        }

        return response()->json($this->productPayload($product));
    }

    public function stock(Request $request)
    {
        $bizId = $this->bizId($request);
        $productId = (int) $request->query('product_id');
        $variantId = (int) $request->query('variant_id');
        $sku = trim((string) $request->query('sku'));
        $size = trim((string) $request->query('size'));
        $colour = trim((string) $request->query('colour', $request->query('color')));

        // Lookup by SKU (product or variant) and/or size/colour terms.
        if (!$variantId && !$productId && ($sku !== '' || $size !== '' || $colour !== '')) {
            $variant = null;
            if ($sku !== '') {
                $variant = ProductVariant::with('product')
                    ->where('sku', $sku)
                    ->whereHas('product', fn ($q) => $q->where('business_id', $bizId)->where('is_active', true))
                    ->first();
                if (!$variant) {
                    $product = Product::with('variants')->where('business_id', $bizId)
                        ->where('is_active', true)->where('sku', $sku)->first();
                    if ($product && $size === '' && $colour === '') {
                        return response()->json($this->productStockPayload($product));
                    }
                    if (!$product) {
                        return response()->json(['error' => ['code' => 'not_found', 'message' => 'No product or variant with that SKU.']], 404);
                    }
                    $variant = $this->matchVariant($product, $size, $colour);
                    if (!$variant) {
                        return response()->json(['error' => ['code' => 'variant_not_found', 'message' => 'No variant matches that size/colour.']], 404);
                    }
                }
            } else {
                // Size/colour without SKU/product is ambiguous across the
                // catalogue; require a product anchor.
                return response()->json(['error' => ['code' => 'ambiguous_lookup', 'message' => 'Supply product_id or sku together with size/colour.']], 422);
            }
            $variantId = $variant->id;
        }

        if ($variantId || ($productId && ($size !== '' || $colour !== ''))) {
            if ($variantId) {
                $variant = ProductVariant::with('product')
                    ->whereHas('product', fn ($q) => $q->where('business_id', $bizId))->find($variantId);
            } else {
                $product = Product::with('variants')->where('business_id', $bizId)->find($productId);
                $variant = $product ? $this->matchVariant($product, $size, $colour) : null;
            }
            if (!$variant) {
                return response()->json(['error' => ['code' => 'not_found', 'message' => 'Variant not found.']], 404);
            }
            $product = $variant->product;
            $stock = $product->stockForVariant($variant);

            return response()->json([
                'product_id' => $product->id,
                'variant_id' => $variant->id,
                'name' => $variant->name,
                'product_name' => $product->name,
                'sku' => $variant->sku,
                'attributes' => $variant->attributes,
                'track_stock' => (bool) $product->track_stock,
                'track_variant_stock' => $product->usesVariantStock(),
                'stock' => $stock,
                'in_stock' => !$product->track_stock || $stock > 0,
                'stock_status' => $product->variantStockStatus($variant),
                'price' => (float) ($variant->price ?? $product->current_price),
                'updated_at' => optional($variant->updated_at)->toIso8601String(),
            ]);
        }

        $product = Product::with('variants')->where('business_id', $bizId)->find($productId);
        if (!$product) {
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'Product not found.']], 404);
        }

        return response()->json($this->productStockPayload($product));
    }


    /**
     * Set exact stock for a batch of products atomically.
     *
     * Each item names either an existing product_id (guarded by the exact
     * expected name/SKU the caller read first, so a stale or mistyped ID can
     * never land stock on the wrong size/colour) or a create_product spec for
     * a missing variation row, cloned from a sibling product. An optional
     * mirror keeps the parent variable product's ProductVariant rows in step,
     * and parent_stock_updates set a parent shell's stock to its colour total.
     * Any mismatch rolls the whole batch back: nothing is half-applied.
     */
    public function updateStockBatch(Request $request, StockService $stockService)
    {
        $bizId = $this->bizId($request);
        $data = $request->validate([
            'reason' => 'nullable|string|max:255',
            'items' => 'required|array|min:1|max:200',
            'items.*.product_id' => 'nullable|integer|min:1',
            'items.*.expected_name' => 'nullable|string|max:255',
            'items.*.expected_sku' => 'nullable|string|max:100',
            'items.*.new_sku' => 'nullable|string|max:100',
            'items.*.stock' => 'required|integer|min:0|max:1000000',
            'items.*.track_stock' => 'nullable|boolean',
            'items.*.create_product' => 'nullable|array',
            'items.*.create_product.name' => 'required_with:items.*.create_product|string|max:255',
            'items.*.create_product.sku' => 'required_with:items.*.create_product|string|max:100',
            'items.*.create_product.price' => 'nullable|numeric|min:0',
            'items.*.create_product.clone_product_id' => 'required_with:items.*.create_product|integer|min:1',
            'items.*.mirror' => 'nullable|array',
            'items.*.mirror.parent_product_id' => 'required_with:items.*.mirror|integer|min:1',
            'items.*.mirror.expected_parent_name' => 'nullable|string|max:255',
            'items.*.mirror.variant_name' => 'required_with:items.*.mirror|string|max:255',
            'items.*.mirror.variant_sku' => 'nullable|string|max:100',
            'items.*.mirror.attributes' => 'nullable|array',
            'parent_stock_updates' => 'nullable|array|max:50',
            'parent_stock_updates.*.product_id' => 'required|integer|min:1',
            'parent_stock_updates.*.expected_name' => 'nullable|string|max:255',
            'parent_stock_updates.*.new_sku' => 'nullable|string|max:100',
            'parent_stock_updates.*.stock' => 'required|integer|min:0|max:1000000',
        ]);
        $reason = trim((string) ($data['reason'] ?? '')) ?: 'Bot stock count';

        $fail = fn (string $message) => response()->json([
            'error' => ['code' => 'stock_batch_rejected', 'message' => $message],
        ], 422);

        // Pre-flight every guard before writing anything.
        $seenIds = [];
        $seenCreateSkus = [];
        foreach ($data['items'] as $i => $item) {
            $hasId = ! empty($item['product_id']);
            $hasCreate = ! empty($item['create_product']);
            if ($hasId === $hasCreate) {
                return $fail("items.{$i}: supply exactly one of product_id or create_product.");
            }
            if ($hasId) {
                if (isset($seenIds[$item['product_id']])) {
                    return $fail("items.{$i}: duplicate product_id {$item['product_id']}.");
                }
                $seenIds[$item['product_id']] = true;
                $product = Product::where('business_id', $bizId)->find($item['product_id']);
                if (! $product) {
                    return $fail("items.{$i}: product {$item['product_id']} not found in this business.");
                }
                if (! empty($item['expected_name']) && $product->name !== $item['expected_name']) {
                    return $fail("items.{$i}: name mismatch for product {$product->id}: expected '{$item['expected_name']}', found '{$product->name}'. Nothing changed.");
                }
                if (! empty($item['expected_sku']) && (string) $product->sku !== $item['expected_sku']) {
                    return $fail("items.{$i}: SKU mismatch for product {$product->id}: expected '{$item['expected_sku']}', found '{$product->sku}'. Nothing changed.");
                }
                if ($product->usesVariantStock()) {
                    return $fail("items.{$i}: '{$product->name}' tracks stock per variant; update its variants instead.");
                }
            } else {
                $create = $item['create_product'];
                if (isset($seenCreateSkus[$create['sku']])) {
                    return $fail("items.{$i}: duplicate create SKU '{$create['sku']}'.");
                }
                $seenCreateSkus[$create['sku']] = true;
                $clone = Product::where('business_id', $bizId)->find($create['clone_product_id']);
                if (! $clone) {
                    return $fail("items.{$i}: clone product {$create['clone_product_id']} not found in this business.");
                }
                $clash = Product::where('business_id', $bizId)->where('name', $create['name'])->first();
                if ($clash) {
                    return $fail("items.{$i}: a product named '{$clash->name}' (SKU {$clash->sku}) already exists; refusing to create a duplicate.");
                }
                // SKU may currently sit on a parent shell that this same batch
                // renames away (parent_stock_updates.new_sku); only reject a
                // clash with a product the batch does not rename.
                $renamedAway = collect($data['parent_stock_updates'] ?? [])
                    ->filter(fn ($u) => ! empty($u['new_sku']))->pluck('product_id')->all();
                $skuClash = Product::where('business_id', $bizId)->where('sku', $create['sku'])
                    ->whereNotIn('id', $renamedAway ?: [0])->first();
                if ($skuClash) {
                    return $fail("items.{$i}: SKU '{$create['sku']}' already used by '{$skuClash->name}'; refusing to create a duplicate.");
                }
            }
            if (! empty($item['mirror'])) {
                $parent = Product::where('business_id', $bizId)->find($item['mirror']['parent_product_id']);
                if (! $parent) {
                    return $fail("items.{$i}: mirror parent {$item['mirror']['parent_product_id']} not found in this business.");
                }
                if (! empty($item['mirror']['expected_parent_name']) && $parent->name !== $item['mirror']['expected_parent_name']) {
                    return $fail("items.{$i}: mirror parent name mismatch: expected '{$item['mirror']['expected_parent_name']}', found '{$parent->name}'. Nothing changed.");
                }
            }
        }
        foreach ($data['parent_stock_updates'] ?? [] as $i => $update) {
            $parent = Product::where('business_id', $bizId)->find($update['product_id']);
            if (! $parent) {
                return $fail("parent_stock_updates.{$i}: product {$update['product_id']} not found in this business.");
            }
            if (! empty($update['expected_name']) && $parent->name !== $update['expected_name']) {
                return $fail("parent_stock_updates.{$i}: name mismatch for product {$parent->id}: expected '{$update['expected_name']}', found '{$parent->name}'. Nothing changed.");
            }
        }

        $result = DB::transaction(function () use ($data, $bizId, $reason, $stockService) {
            $updated = [];
            foreach ($data['items'] as $item) {
                $created = false;
                if (! empty($item['create_product'])) {
                    $create = $item['create_product'];
                    $clone = Product::where('business_id', $bizId)->lockForUpdate()->findOrFail($create['clone_product_id']);
                    $slug = Str::slug($create['name'].' '.$create['sku']);
                    if (Product::where('slug', $slug)->exists()) {
                        $slug .= '-'.strtolower(Str::random(6));
                    }
                    $product = Product::create([
                        'business_id' => $bizId,
                        'category_id' => $clone->category_id,
                        'brand_id' => $clone->brand_id,
                        'name' => $create['name'],
                        'slug' => $slug,
                        'sku' => $create['sku'],
                        'description' => $clone->description,
                        'price' => $create['price'] ?? $clone->price,
                        'cost_price' => $clone->cost_price,
                        'sale_price' => null,
                        'stock' => 0,
                        'low_stock_alert' => $clone->low_stock_alert,
                        'type' => 'simple',
                        'unit' => $clone->unit,
                        'weight' => $clone->weight,
                        'fabric_consumption' => $clone->fabric_consumption,
                        'images' => $clone->images,
                        'is_active' => true,
                        'track_stock' => true,
                        'track_variant_stock' => false,
                    ]);
                    $created = true;
                } else {
                    $product = Product::where('business_id', $bizId)->lockForUpdate()->findOrFail($item['product_id']);
                    if (array_key_exists('track_stock', $item) && $item['track_stock'] !== null
                        && (bool) $product->track_stock !== (bool) $item['track_stock']) {
                        $product->update(['track_stock' => (bool) $item['track_stock']]);
                    }
                }

                if (! $created && ! empty($item['new_sku']) && (string) $product->sku !== $item['new_sku']) {
                    $product->update(['sku' => $item['new_sku']]);
                }
                $before = (int) $product->stock;
                $stockService->setStock($bizId, $product->id, (int) $item['stock'], $reason);

                $mirrorRows = 0;
                if (! empty($item['mirror'])) {
                    $mirror = $item['mirror'];
                    $variants = ProductVariant::where('product_id', $mirror['parent_product_id'])
                        ->where('name', $mirror['variant_name'])->lockForUpdate()->get();
                    if ($variants->isEmpty()) {
                        ProductVariant::create([
                            'product_id' => $mirror['parent_product_id'],
                            'name' => $mirror['variant_name'],
                            'sku' => $mirror['variant_sku'] ?? null,
                            'price' => $product->price,
                            'cost_price' => $product->cost_price,
                            'stock' => (int) $item['stock'],
                            'attributes' => $mirror['attributes'] ?? null,
                        ]);
                        $mirrorRows = 1;
                    } else {
                        foreach ($variants as $variant) {
                            $variant->update(['stock' => (int) $item['stock']] + (! empty($mirror['variant_sku']) ? ['sku' => $mirror['variant_sku']] : []));
                            $mirrorRows++;
                        }
                    }
                }

                $updated[] = [
                    'product_id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'created' => $created,
                    'stock_before' => $before,
                    'stock' => (int) $item['stock'],
                    'track_stock' => (bool) $product->fresh()->track_stock,
                    'mirror_variant_rows' => $mirrorRows,
                ];
            }

            $parents = [];
            foreach ($data['parent_stock_updates'] ?? [] as $update) {
                $parent = Product::where('business_id', $bizId)->lockForUpdate()->findOrFail($update['product_id']);
                if (! empty($update['new_sku']) && (string) $parent->sku !== $update['new_sku']) {
                    $parent->update(['sku' => $update['new_sku']]);
                }
                $before = (int) $parent->stock;
                $stockService->setStock($bizId, $parent->id, (int) $update['stock'], $reason.' (parent total)');
                $parents[] = [
                    'product_id' => $parent->id,
                    'name' => $parent->name,
                    'sku' => $parent->fresh()->sku,
                    'stock_before' => $before,
                    'stock' => (int) $update['stock'],
                ];
            }

            return ['updated' => $updated, 'parent_stock_updates' => $parents];
        });

        return response()->json([
            'ok' => true,
            'reason' => $reason,
            'updated_count' => count($result['updated']),
            'total_stock' => collect($result['updated'])->sum('stock'),
            'data' => $result['updated'],
            'parent_stock_updates' => $result['parent_stock_updates'],
        ]);
    }

    /**
     * Delete one product under the same safe policy as the web UI.
     *
     * The caller must repeat the exact name/SKU it read first and confirm,
     * so a stale or mistyped ID can never delete the wrong product. Stock
     * on hand blocks deletion; historical references archive (soft-delete
     * + inactive) instead of erasing history; only a product with no
     * stock and no references is permanently deleted.
     */
    public function destroyProduct(Request $request, int $id)
    {
        $bizId = $this->bizId($request);
        $data = $request->validate([
            'expected_name' => 'required|string|max:255',
            'expected_sku' => 'required|string|max:100',
            'confirmed' => 'required|accepted',
        ]);

        $product = Product::where('business_id', $bizId)->find($id);
        if (! $product) {
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'Product not found.']], 404);
        }
        if ($product->name !== $data['expected_name'] || (string) $product->sku !== $data['expected_sku']) {
            return response()->json(['error' => [
                'code' => 'product_mismatch',
                'message' => "Name/SKU mismatch for product {$product->id}: found '{$product->name}' ({$product->sku}). Nothing changed.",
            ]], 422);
        }

        $assessment = ProductDeletion::assess($product);
        if ($assessment['decision'] === 'blocked_stock') {
            return response()->json(['error' => [
                'code' => 'blocked_stock',
                'message' => "Cannot delete '{$product->name}': {$assessment['stock_on_hand']} unit(s) still in stock. Adjust stock to zero first. Nothing changed.",
            ]], 422);
        }

        $this->logActivity($assessment['decision'] === 'archive' ? 'archived' : 'deleted', $product, [
            'name' => $product->name,
            'sku' => $product->sku,
            'stock' => $product->stock,
            'references' => $assessment['references'],
            'via' => 'bot_api',
        ]);

        if ($assessment['decision'] === 'archive') {
            $product->update(['is_active' => false]);
            $product->delete();
        } else {
            DB::transaction(function () use ($product) {
                $product->variants()->delete();
                $product->forceDelete();
            });
        }

        return response()->json([
            'ok' => true,
            'product_id' => $id,
            'name' => $data['expected_name'],
            'sku' => $data['expected_sku'],
            'decision' => $assessment['decision'] === 'archive' ? 'archived' : 'deleted',
            'references' => $assessment['references'],
            'reasons' => $assessment['reasons'],
        ]);
    }

    private function productStockPayload(Product $product): array
    {
        $stock = $product->effectiveStock();

        return [
            'product_id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'track_stock' => (bool) $product->track_stock,
            'track_variant_stock' => $product->usesVariantStock(),
            'stock' => $stock,
            'in_stock' => !$product->track_stock || $stock > 0,
            'stock_status' => $product->stockStatus(),
            'price' => (float) $product->current_price,
            'updated_at' => optional($product->updated_at)->toIso8601String(),
            'variants' => $product->variants->map(fn ($v) => [
                'variant_id' => $v->id,
                'name' => $v->name,
                'sku' => $v->sku,
                'attributes' => $v->attributes,
                'stock' => $product->stockForVariant($v),
                'in_stock' => !$product->track_stock || $product->stockForVariant($v) > 0,
                'stock_status' => $product->variantStockStatus($v),
                'price' => (float) ($v->price ?? $product->current_price),
            ])->values(),
        ];
    }

    /** Exact-token size/colour match against variant name + attributes. */
    private function matchVariant(Product $product, string $size, string $colour): ?ProductVariant
    {
        $terms = array_filter([mb_strtolower($size), mb_strtolower($colour)]);
        if ($terms === []) {
            return null;
        }
        $matches = $product->variants->filter(function ($v) use ($terms) {
            $haystack = mb_strtolower($v->name.' '.json_encode($v->attributes ?? []));
            foreach ($terms as $term) {
                if (!preg_match('/(?<![\p{L}\p{N}])'.preg_quote($term, '/').'(?![\p{L}\p{N}])/u', $haystack)) {
                    return false;
                }
            }

            return true;
        });

        // Ambiguous size/colour must fail closed, never guess a variant.
        return $matches->count() === 1 ? $matches->first() : null;
    }

    // ---------------- Orders ----------------

    public function orderStatus(Request $request, string $orderNumber)
    {
        $bizId = $this->bizId($request);
        $order = Order::with('items')->where('business_id', $bizId)
            ->where('order_number', $orderNumber)->first();

        if (! $order) {
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'Order not found.']], 404);
        }

        return response()->json($this->orderPayload($order));
    }

    public function storeOrder(Request $request)
    {
        $bizId = $this->bizId($request);

        $data = $request->validate([
            'customer.name'      => 'required|string|max:120',
            'customer.phone'     => 'required|string|max:20',
            'customer.address'   => 'nullable|string|max:500',
            'customer.area'      => 'nullable|string|max:120',
            'customer.district'  => 'nullable|string|max:120',
            'items'              => 'required|array|min:1|max:100',
            'items.*.product_id' => 'nullable|integer',
            'items.*.variant_id' => 'nullable|integer',
            'items.*.sku'        => 'nullable|string|max:100',
            'items.*.quantity'   => 'required|integer|min:1|max:1000000',
            // Line price override is honoured only in historical mode (below);
            // normal bot/messenger orders always price from the catalogue.
            'items.*.price'      => 'nullable|numeric|min:0|max:9999999999.99|decimal:0,2',
            'payment_method'     => 'nullable|in:cash,card,bkash,nagad,rocket,bank,cod,other',
            'shipping_charge'    => 'nullable|numeric|min:0|max:9999999999.99|decimal:0,2',
            'discount'           => 'nullable|numeric|min:0|max:9999999999.99|decimal:0,2',
            'paid_amount'        => 'nullable|numeric|min:0|max:9999999999.99|decimal:0,2',
            'source'             => 'nullable|in:telegram,messenger,web,manual',
            'notes'              => 'nullable|string|max:2000',
            'note'               => 'nullable|string|max:2000',
            // Historical import (e.g. courier orders missing from the app).
            // Additive only: creates a new order, never edits/deletes existing
            // records, and external_reference makes re-imports skip duplicates.
            'historical'         => 'nullable|boolean',
            'external_reference' => 'nullable|string|max:191',
            'order_date'         => 'nullable|date|before_or_equal:today',
            'status'             => 'nullable|in:pending,confirmed,processing,shipped,delivered,completed,cancelled,returned,refunded',
        ]);

        $historical = !empty($data['historical']);
        if ($historical) {
            if (empty($data['external_reference']) || empty($data['order_date'])) {
                return response()->json(['error' => ['code' => 'historical_fields_required',
                    'message' => 'Historical import requires external_reference and order_date.']], 422);
            }
            $data['source'] = $data['source'] ?? 'manual';
        } elseif (!empty($data['external_reference']) || !empty($data['order_date']) || !empty($data['status'])
            || !empty($data['discount']) || collect($data['items'])->contains(fn ($i) => isset($i['price']))) {
            // Fail loudly instead of silently ignoring historical-only fields.
            return response()->json(['error' => ['code' => 'historical_flag_required',
                'message' => 'Set historical=true to use external_reference, order_date, status, discount or line price.']], 422);
        }
        $data['notes'] = $data['notes'] ?? $data['note'] ?? null;
        unset($data['note']);

        return $this->createOrder($data, $bizId, $request->attributes->get('bot_actor_id'));
    }

    /**
     * Shared order creation for the bot API and the human-approved
     * Facebook-event order endpoint. Prices/stock resolve server-side;
     * client-supplied prices are accepted only in explicit historical-import
     * mode, which is additive only and skips duplicate external references.
     */
    public function createOrder(array $data, int $bizId, ?int $createdBy)
    {
        $historical = !empty($data['historical']);
        $status = $historical ? ($data['status'] ?? 'pending') : 'pending';
        $holdsStock = !in_array($status, ['cancelled', 'returned', 'refunded'], true);

        if ($historical && !empty($data['external_reference'])) {
            $existing = Order::withTrashed()->where('business_id', $bizId)
                ->where('external_reference', $data['external_reference'])->first();
            if ($existing) {
                return response()->json(['error' => ['code' => 'duplicate_external_reference',
                    'message' => 'An order with this external_reference already exists; skipped, nothing changed.',
                    'order_number' => $existing->order_number]], 409);
            }
        }

        // Resolve each line against ERP (authoritative price + stock).
        $lines = [];
        $requestedStock = [];
        foreach ($data['items'] as $it) {
            $product = null;
            if (!empty($it['product_id'])) {
                $product = Product::where('business_id', $bizId)->where('is_active', true)->lockForUpdate()->find($it['product_id']);
            } elseif (!empty($it['sku'])) {
                $product = Product::where('business_id', $bizId)->where('is_active', true)
                    ->where('sku', $it['sku'])->lockForUpdate()->first();
                if (!$product) {
                    $variantBySku = ProductVariant::where('sku', $it['sku'])
                        ->whereHas('product', fn ($q) => $q->where('business_id', $bizId)->where('is_active', true))->first();
                    if ($variantBySku) {
                        $it['variant_id'] = $variantBySku->id;
                        $product = Product::where('business_id', $bizId)->lockForUpdate()->find($variantBySku->product_id);
                    }
                }
            }
            if (! $product) {
                return response()->json(['error' => ['code' => 'product_not_found', 'message' => 'Product not found for line (product_id/sku).']], 422);
            }

            $variant = null;
            $price = (float) $product->current_price;
            $product->loadMissing('variants');
            $available = $product->effectiveStock();

            if (! empty($it['variant_id'])) {
                $variant = ProductVariant::where('product_id', $product->id)->lockForUpdate()->find($it['variant_id']);
                if (! $variant) {
                    return response()->json(['error' => ['code' => 'variant_not_found', 'message' => "Variant {$it['variant_id']} not found."]], 422);
                }
                if ($variant->price !== null) {
                    $price = (float) $variant->price;
                }
            }

            if (!empty($it['sku']) && $it['sku'] !== ($variant->sku ?? $product->sku)) {
                return response()->json(['error' => ['code' => 'sku_mismatch',
                    'message' => "SKU {$it['sku']} does not match the selected product/variant."]], 422);
            }
            if ($historical && isset($it['price'])) {
                $price = (float) $it['price'];
            }

            if ($product->usesVariantStock()) {
                // Opt-in variant stock: size/colour is mandatory and that
                // variant alone must cover the aggregated demand.
                if (!$variant) {
                    return response()->json(['error' => ['code' => 'variant_required', 'message' => "{$product->name} tracks stock per variant; supply variant_id."]], 422);
                }
                $available = (int) $variant->stock;
                $stockKey = 'variant:'.$variant->id;
            } else {
                $stockKey = (string) $product->id;
            }
            $requestedStock[$stockKey] = ($requestedStock[$stockKey] ?? 0) + (int) $it['quantity'];
            if ($holdsStock && $product->track_stock && $available < $requestedStock[$stockKey]) {
                return response()->json([
                    'error' => ['code' => 'out_of_stock', 'message' => "{$product->name}: not enough stock.", 'available' => $available],
                ], 409);
            }

            $lines[] = ['product' => $product, 'variant' => $variant, 'price' => $price, 'quantity' => (int) $it['quantity']];
        }

        $shipping = (float) ($data['shipping_charge'] ?? 0);
        $discount = $historical ? (float) ($data['discount'] ?? 0) : 0.0;
        $paid     = (float) ($data['paid_amount'] ?? 0);
        $source   = $data['source'] ?? 'messenger';
        $payMethod = $data['payment_method'] ?? 'cod';
        $entryDate = $historical && !empty($data['order_date'])
            ? Carbon::parse($data['order_date'])->setTimeFrom(now()) : now();

        $expectedTotal = max(0, collect($lines)->sum(fn ($line) => $line['price'] * $line['quantity']) - $discount + $shipping);
        if ($discount > collect($lines)->sum(fn ($line) => $line['price'] * $line['quantity']) + $shipping
            || $paid > $expectedTotal || $expectedTotal > 9999999999.99) {
            return response()->json(['error' => ['code' => 'invalid_total', 'message' => 'Payment exceeds order total, or order total is too large.']], 422);
        }

        $order = DB::transaction(function () use ($bizId, $data, $lines, $shipping, $discount, $paid, $source, $payMethod, $createdBy, $historical, $status, $holdsStock, $entryDate) {
            $customer = Customer::firstOrCreate(
                ['business_id' => $bizId, 'phone' => $data['customer']['phone']],
                [
                    'name'     => $data['customer']['name'],
                    'address'  => $data['customer']['address'] ?? null,
                    'area'     => $data['customer']['area'] ?? null,
                    'district' => $data['customer']['district'] ?? null,
                ]
            );

            $subtotal = collect($lines)->sum(fn ($l) => $l['price'] * $l['quantity']);
            $total    = max(0, $subtotal - $discount + $shipping);
            // Cancelled/returned historical orders carry no customer due.
            $due      = $holdsStock ? max(0, $total - $paid) : 0;
            $payStatus = ($total > 0 && $paid >= $total) ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid');
            if (!$holdsStock && $paid < $total) {
                $payStatus = $paid > 0 ? 'partial' : 'refunded';
            }

            $order = Order::create([
                'business_id'      => $bizId,
                'customer_id'      => $customer->id,
                'created_by'       => $createdBy,
                'order_number'     => 'ORD-' . strtoupper(Str::random(8)),
                'source'           => $source,
                'status'           => $status,
                'external_reference' => $historical ? ($data['external_reference'] ?? null) : null,
                'payment_status'   => $payStatus,
                'payment_method'   => $payMethod,
                'customer_name'    => $data['customer']['name'],
                'customer_phone'   => $data['customer']['phone'],
                'shipping_address' => $data['customer']['address'] ?? null,
                'shipping_area'    => $data['customer']['area'] ?? null,
                'shipping_district' => $data['customer']['district'] ?? null,
                'subtotal'         => $subtotal,
                'discount'         => $discount,
                'shipping_charge'  => $shipping,
                'total'            => $total,
                'paid_amount'      => $paid,
                'due_amount'       => $due,
                'notes'            => $data['notes'] ?? null,
            ]);

            if ($historical && !empty($data['order_date'])) {
                $order->created_at = $entryDate;
                $order->save();
            }

            foreach ($lines as $l) {
                OrderItem::create([
                    'order_id'     => $order->id,
                    'product_id'   => $l['product']->id,
                    'variant_id'   => $l['variant']?->id,
                    'product_name' => $l['product']->name . ($l['variant'] ? ' - ' . $l['variant']->name : ''),
                    'sku'          => $l['variant']->sku ?? $l['product']->sku,
                    'price'        => $l['price'],
                    'cost_price'   => $l['product']->cost_price ?? 0,
                    'quantity'     => $l['quantity'],
                    'discount'     => 0,
                    'total'        => $l['price'] * $l['quantity'],
                ]);

            }

            if ($holdsStock) {
                app(\App\Services\StockService::class)->deductForOrder($order->load('items'));
            }

            if ($paid > 0) {
                Transaction::create([
                    'business_id'      => $bizId,
                    'created_by'       => $createdBy,
                    'order_id'         => $order->id,
                    'type'             => 'income',
                    'title'            => 'Payment for Order #' . $order->order_number,
                    'amount'           => $paid,
                    'payment_method'   => $payMethod,
                    'transaction_date' => $entryDate->toDateString(),
                ]);
            }

            if ($holdsStock) {
                Customer::where('id', $customer->id)->increment('total_purchase', $total);
            }
            if ($due > 0) {
                Customer::where('id', $customer->id)->increment('due_amount', $due);
            }

            return $order;
        });

        $order->load('items');

        return response()->json($this->orderPayload($order), 201);
    }

    /**
     * Historical reconcile update (e.g. align an app order with courier COD).
     * Additive audit trail: line items/subtotal are never rewritten; a total
     * change is absorbed by discount/shipping, and a paid change creates an
     * income or reversal transaction instead of editing/deleting history.
     */
    public function updateOrder(Request $request, string $orderNumber)
    {
        $bizId = $this->bizId($request);
        $data = $request->validate([
            'historical' => 'required|accepted',
            'total' => 'nullable|numeric|min:0|max:9999999999.99|decimal:0,2',
            'paid_amount' => 'nullable|numeric|min:0|max:9999999999.99|decimal:0,2',
            'status' => 'nullable|in:pending,confirmed,processing,shipped,delivered,completed,cancelled,returned,refunded',
            'note' => 'nullable|string|max:2000',
            'notes' => 'nullable|string|max:2000',
            'external_reference' => 'nullable|string|max:191',
            'payment_method' => 'nullable|in:cash,card,bkash,nagad,rocket,bank,cod,other',
        ]);
        if (!isset($data['total']) && !isset($data['paid_amount']) && empty($data['status'])
            && empty($data['note']) && empty($data['notes']) && empty($data['external_reference'])) {
            return response()->json(['error' => ['code' => 'nothing_to_update',
                'message' => 'Supply at least one of total, paid_amount, status, note, external_reference.']], 422);
        }

        $result = DB::transaction(function () use ($data, $bizId, $orderNumber, $request) {
            $order = Order::with('items')->where('business_id', $bizId)
                ->where('order_number', $orderNumber)->lockForUpdate()->first();
            if (!$order) {
                return response()->json(['error' => ['code' => 'not_found', 'message' => 'Order not found.']], 404);
            }
            if (!empty($data['external_reference'])) {
                $dup = Order::withTrashed()->where('business_id', $bizId)
                    ->where('external_reference', $data['external_reference'])
                    ->where('id', '!=', $order->id)->first();
                if ($dup) {
                    return response()->json(['error' => ['code' => 'duplicate_external_reference',
                        'message' => 'Another order already has this external_reference; nothing changed.',
                        'order_number' => $dup->order_number]], 409);
                }
            }

            $oldTotal = (float) $order->total;
            $oldPaid = (float) $order->paid_amount;
            $oldStatus = $order->status;
            $oldHolds = $order->holdsStock();
            $oldDue = (float) $order->due_amount;

            $newTotal = isset($data['total']) ? (float) $data['total'] : $oldTotal;
            $newPaid = isset($data['paid_amount']) ? (float) $data['paid_amount'] : $oldPaid;
            $newStatus = $data['status'] ?? $oldStatus;
            $newHolds = !in_array($newStatus, ['cancelled', 'returned', 'refunded'], true);
            if ($newPaid > $newTotal) {
                return response()->json(['error' => ['code' => 'invalid_total',
                    'message' => 'paid_amount cannot exceed total.']], 422);
            }

            // Absorb total delta in discount/shipping; items stay as sold.
            $discount = (float) $order->discount;
            $shipping = (float) $order->shipping_charge;
            $deltaTotal = round($newTotal - $oldTotal, 2);
            if ($deltaTotal < 0) {
                $discount = round($discount - $deltaTotal, 2);
            } elseif ($deltaTotal > 0) {
                $reduceDiscount = min($discount, $deltaTotal);
                $discount = round($discount - $reduceDiscount, 2);
                $shipping = round($shipping + ($deltaTotal - $reduceDiscount), 2);
            }

            $newDue = $newHolds ? max(0, round($newTotal - $newPaid, 2)) : 0.0;
            $payStatus = ($newTotal > 0 && $newPaid >= $newTotal) ? 'paid' : ($newPaid > 0 ? 'partial' : 'unpaid');
            if (!$newHolds && $newPaid < $newTotal) {
                $payStatus = $newPaid > 0 ? 'partial' : 'refunded';
            }

            $noteAppend = trim((string) ($data['note'] ?? $data['notes'] ?? ''));
            $notes = $order->notes;
            if ($noteAppend !== '' && !str_contains((string) $notes, $noteAppend)) {
                $notes = trim(((string) $notes) !== '' ? $notes."\n".$noteAppend : $noteAppend);
                if (mb_strlen($notes) > 5000) {
                    return response()->json(['error' => ['code' => 'note_too_long',
                        'message' => 'Appended note would exceed 5000 characters.']], 422);
                }
            }

            // Stock transition only when crossing holds-stock boundary.
            if ($oldHolds && !$newHolds) {
                app(\App\Services\StockService::class)->restoreForOrder($order);
            } elseif (!$oldHolds && $newHolds) {
                app(\App\Services\StockService::class)->deductForOrder($order);
            }

            $order->update([
                'status' => $newStatus,
                'total' => $newTotal,
                'discount' => $discount,
                'shipping_charge' => $shipping,
                'paid_amount' => $newPaid,
                'due_amount' => $newDue,
                'payment_status' => $payStatus,
                'payment_method' => $data['payment_method'] ?? $order->payment_method,
                'external_reference' => $data['external_reference'] ?? $order->external_reference,
                'notes' => $notes,
            ]);

            $deltaPaid = round($newPaid - $oldPaid, 2);
            $adjustment = null;
            if ($deltaPaid != 0.0) {
                $adjustment = Transaction::create([
                    'business_id' => $bizId,
                    'created_by' => $request->attributes->get('bot_actor_id'),
                    'order_id' => $order->id,
                    'type' => $deltaPaid > 0 ? 'income' : 'expense',
                    'title' => ($deltaPaid > 0 ? 'Historical reconcile payment for Order #' : 'Historical reconcile reversal for Order #').$order->order_number,
                    'amount' => abs($deltaPaid),
                    'payment_method' => $data['payment_method'] ?? $order->payment_method,
                    'reference' => $order->external_reference,
                    'notes' => 'Paid adjusted from '.$oldPaid.' to '.$newPaid.' (historical reconcile); original transactions retained.',
                    'transaction_date' => optional($order->created_at)->toDateString() ?? now()->toDateString(),
                ]);
            }

            if ($order->customer_id) {
                $purchaseDelta = round(($newHolds ? $newTotal : 0) - ($oldHolds ? $oldTotal : 0), 2);
                $dueDelta = round($newDue - $oldDue, 2);
                if ($purchaseDelta != 0.0) {
                    Customer::where('id', $order->customer_id)->increment('total_purchase', $purchaseDelta);
                }
                if ($dueDelta != 0.0) {
                    Customer::where('id', $order->customer_id)->increment('due_amount', $dueDelta);
                }
            }

            $payload = $this->orderPayload($order->fresh()->load('items'));
            $payload['reconcile'] = [
                'previous_total' => $oldTotal, 'previous_paid_amount' => $oldPaid,
                'previous_status' => $oldStatus, 'paid_delta' => $deltaPaid,
                'adjustment_transaction_id' => $adjustment?->id,
            ];
            return response()->json($payload);
        });

        return $result;
    }

    // ---------------- Reports ----------------

    public function reportsSummary(Request $request)
    {
        $bizId = $this->bizId($request);
        $base  = Order::where('business_id', $bizId)->whereDate('created_at', today());

        return response()->json([
            'range'  => 'today',
            'orders' => [
                'count'     => (clone $base)->count(),
                'pending'   => (clone $base)->where('status', 'pending')->count(),
                'confirmed' => (clone $base)->where('status', 'confirmed')->count(),
                'delivered' => (clone $base)->where('status', 'delivered')->count(),
            ],
            'sales' => [
                'total' => (float) (clone $base)->sum('total'),
                'paid'  => (float) (clone $base)->sum('paid_amount'),
                'due'   => (float) (clone $base)->sum('due_amount'),
            ],
            'low_stock_count' => Product::where('business_id', $bizId)
                ->where('track_stock', true)
                ->whereColumn('stock', '<=', 'low_stock_alert')->count(),
        ]);
    }

    // ---------------- Helpers ----------------

    private function imageUrls(?array $images): array
    {
        return collect($images ?? [])
            ->map(fn ($p) => Str::startsWith($p, ['http://', 'https://']) ? $p : url(Storage::url($p)))
            ->values()->all();
    }

    private function productPayload(Product $p): array
    {
        return [
            'id'            => $p->id,
            'name'          => $p->name,
            'sku'           => $p->sku,
            'type'          => $p->type,
            'price'         => (float) $p->price,
            'sale_price'    => $p->sale_price !== null ? (float) $p->sale_price : null,
            'current_price' => (float) $p->current_price,
            'track_stock'   => (bool) $p->track_stock,
            'track_variant_stock' => $p->usesVariantStock(),
            'stock'         => $p->effectiveStock(),
            'in_stock'      => ! $p->track_stock || $p->effectiveStock() > 0,
            'stock_status'  => $p->stockStatus(),
            'updated_at'    => optional($p->updated_at)->toIso8601String(),
            'is_active'     => (bool) $p->is_active,
            'category'      => optional($p->category)->name,
            'brand'         => optional($p->brand)->name,
            'description'   => $p->description,
            'images'        => $this->imageUrls($p->images),
            'variants'      => $p->variants->map(fn ($v) => [
                'id'         => $v->id,
                'name'       => $v->name,
                'sku'        => $v->sku,
                'attributes' => $v->attributes,
                'price'      => (float) ($v->price ?? $p->current_price),
                'stock'      => $p->stockForVariant($v),
                'in_stock'   => !$p->track_stock || $p->stockForVariant($v) > 0,
                'stock_status' => $p->variantStockStatus($v),
                'updated_at' => optional($v->updated_at)->toIso8601String(),
            ])->values(),
        ];
    }

    private function orderPayload(Order $order): array
    {
        return [
            'order_number'   => $order->order_number,
            'status'         => $order->status,
            'payment_status' => $order->payment_status,
            'payment_method' => $order->payment_method,
            'source'         => $order->source,
            'customer_name'  => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'subtotal'       => (float) $order->subtotal,
            'shipping_charge' => (float) $order->shipping_charge,
            'total'          => (float) $order->total,
            'paid_amount'    => (float) $order->paid_amount,
            'due_amount'     => (float) $order->due_amount,
            'discount'       => (float) $order->discount,
            'external_reference' => $order->external_reference,
            'notes'          => $order->notes,
            'created_at'     => optional($order->created_at)->toIso8601String(),
            'items'          => $order->items->map(fn ($i) => [
                'product_name' => $i->product_name,
                'sku'          => $i->sku,
                'quantity'     => (int) $i->quantity,
                'price'        => (float) $i->price,
                'total'        => (float) $i->total,
            ])->values(),
        ];
    }
}
