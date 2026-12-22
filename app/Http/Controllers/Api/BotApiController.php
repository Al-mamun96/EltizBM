<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Transaction;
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
