<?php

namespace App\Services;

use App\Models\User;
use App\Models\WoocommerceSetting;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Customer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Support\JubbaSkuAssignment;
use App\Support\FamilyPriceUpdate;

class WooCommerceService
{
    protected WoocommerceSetting $settings;
    protected string $baseUrl;
    protected int $systemUserId;

    public function __construct(WoocommerceSetting $settings)
    {
        $this->settings = $settings;
        $this->baseUrl  = rtrim($settings->store_url, '/') . '/wp-json/wc/v3/';

        // Resolve the business owner's user ID for system-created records.
        // Falls back to the authenticated user, then to the first owner of the business.
        $this->systemUserId = auth()->id()
            ?? User::where('business_id', $settings->business_id)
                   ->where('role', 'owner')
                   ->value('id')
            ?? User::where('business_id', $settings->business_id)->value('id')
            ?? 1;
    }

    // =============================================
    // HTTP CLIENT
    // =============================================
    protected function client(int $timeout = 30)
    {
        return Http::withBasicAuth(
            $this->settings->consumer_key,
            $this->settings->consumer_secret
        )->timeout($timeout)->acceptJson();
    }

    /**
     * Map Woo price fields to ERP fields. Woo `price` is the effective
     * price (sale when on sale, else regular); `regular_price`/`sale_price`
     * may be empty strings. ERP `price` = regular, `sale_price` = sale
     * (null when not on sale), so current_price = sale ?? regular.
     */
    public static function wooPriceFields(array $wp): array
    {
        $regular = isset($wp['regular_price']) && $wp['regular_price'] !== '' && $wp['regular_price'] !== null
            ? floatval($wp['regular_price']) : null;
        $sale = isset($wp['sale_price']) && $wp['sale_price'] !== '' && $wp['sale_price'] !== null
            ? floatval($wp['sale_price']) : null;
        $effective = isset($wp['price']) && $wp['price'] !== '' && $wp['price'] !== null
            ? floatval($wp['price']) : null;
        if ($sale !== null && $sale <= 0) $sale = null;
        // Regular unknown (only effective/sale given): fall back to effective
        // so ERP price is never blank/0 when Woo has a price.
        $price = $regular ?? $effective ?? $sale ?? 0.0;
        // A "sale" not below regular is not a sale; drop it to avoid
        // current_price differing from Woo effective price.
        if ($sale !== null && $regular !== null && $sale >= $regular) $sale = null;
        return ['price' => $price, 'sale_price' => $sale];
    }

    /** Effective (customer-facing) price: sale if set, else regular. */
    public static function effectivePrice(array $wp): float
    {
        $f = self::wooPriceFields($wp);
        return $f['sale_price'] ?? $f['price'];
    }

    // =============================================
    // TEST CONNECTION
    // =============================================
    public function testConnection(): array
    {
        try {
            $response = $this->client()->get($this->baseUrl . 'system_status');

            if ($response->successful()) {
                $data = $response->json();
                return [
                    'success'  => true,
                    'message'  => 'Connected successfully!',
                    'store'    => $data['environment']['site_url'] ?? $this->settings->store_url,
                    'wc_version' => $data['environment']['wc_version'] ?? 'Unknown',
                ];
            }

            return [
                'success' => false,
                'message' => 'Connection failed: HTTP ' . $response->status(),
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'message' => 'Connection error: ' . $e->getMessage(),
            ];
        }
    }

    // =============================================
    // SYNC PRODUCTS: WooCommerce → Fulfillo
    // =============================================
    public function syncProductsFromWoo(int $businessId): array
    {
        $imported = 0;
        $updated  = 0;
        $errors   = [];
        $page     = 1;

        do {
            try {
                $response = $this->client()->get($this->baseUrl . 'products', [
                    'per_page' => 50,
                    'page'     => $page,
                    'status'   => 'any',
                ]);

                if (!$response->successful()) {
                    $errors[] = 'Failed to fetch page ' . $page;
                    break;
                }

                $wooProducts = $response->json();

                if (empty($wooProducts)) break;

                foreach ($wooProducts as $wp) {
                    try {
                        $existing = Product::where('business_id', $businessId)
                            ->where('woo_product_id', $wp['id'])->first()
                            ?: (!empty($wp['sku']) ? Product::where('business_id', $businessId)
                                ->where('sku', $wp['sku'])->whereNull('woo_product_id')->first() : null);

                        // Base data that always updates
                        $productData = [
                            'business_id'    => $businessId,
                            'name'           => $wp['name'],
                            'slug'           => $wp['slug'] . '-' . $businessId,
                            'description'    => strip_tags($wp['short_description'] ?? $wp['description'] ?? ''),
                            'price'          => self::wooPriceFields($wp)['price'],
                            'sale_price'     => self::wooPriceFields($wp)['sale_price'],
                            'stock'          => $wp['stock_quantity'] ?? 0,
                            'track_stock'    => $wp['manage_stock'] ?? true,
                            'is_active'      => $wp['status'] === 'publish',
                            'type'           => $wp['type'] === 'variable' ? 'variable' : 'simple',
                            'woo_product_id' => $wp['id'],
                            'woo_synced_at'  => now(),
                        ];

                        if (($wp['type'] ?? '') === 'variable') {
                            // Parent has no own Woo price; syncVariants sets
                            // representative min regular/sale. Preserve meanwhile.
                            $productData['price'] = $existing->price ?? $productData['price'];
                            $productData['sale_price'] = $existing->sale_price ?? null;
                        }
                        if ($existing) {
                            // Don't overwrite SKU if user has set a custom one
                            // (only auto-generated WOO-xxx SKUs get refreshed)
                            $currentSku = $existing->sku ?? '';
                            if (empty($currentSku) || str_starts_with($currentSku, 'WOO-')) {
                                $productData['sku'] = $wp['sku'] ?: 'WOO-' . $wp['id'];
                            }

                            // Don't overwrite images if user has locally-uploaded ones
                            // (local uploads are storage paths, not http URLs)
                            $hasLocalImages = collect($existing->images ?? [])
                                ->contains(fn($img) => !str_starts_with($img, 'http'));
                            if (!$hasLocalImages && !empty($wp['images'])) {
                                $productData['images'] = array_map(
                                    fn($img) => $img['src'],
                                    array_slice($wp['images'], 0, 5)
                                );
                            }

                            $existing->update($productData);
                            $updated++;
                        } else {
                            // New product: import everything
                            $productData['sku'] = $wp['sku'] ?: 'WOO-' . $wp['id'];

                            if (!empty($wp['images'])) {
                                $productData['images'] = array_map(
                                    fn($img) => $img['src'],
                                    array_slice($wp['images'], 0, 5)
                                );
                            }

                            Product::create($productData);
                            $imported++;
                        }

                        // Sync variants if variable
                        if ($wp['type'] === 'variable') {
                            $this->syncVariants($wp['id'], $existing?->id ?? Product::where('woo_product_id', $wp['id'])->value('id'), $businessId);
                        }

                    } catch (\Exception $e) {
                        $errors[] = "Product #{$wp['id']}: " . $e->getMessage();
                        Log::error('WooCommerce product sync error', ['product' => $wp['id'], 'error' => $e->getMessage()]);
                    }
                }

                $page++;

            } catch (\Exception $e) {
                $errors[] = 'Page ' . $page . ': ' . $e->getMessage();
                break;
            }

        } while (count($wooProducts) === 50);

        $this->settings->update(['last_synced_at' => now()]);

        return [
            'imported' => $imported,
            'updated'  => $updated,
            'errors'   => $errors,
        ];
    }

    // =============================================
    // SYNC VARIANTS
    // =============================================
    protected function syncVariants(int $wooProductId, int $localProductId, int $businessId): void
{
    try {
        $response = $this->client()->get($this->baseUrl . "products/{$wooProductId}/variations", [
            'per_page' => 100,
            'status'   => 'any',
        ]);

        if (!$response->successful()) return;

        // Get parent product info
        $parent = Product::find($localProductId);
        if (!$parent) return;

        // Track variation prices so the parent variable product can reflect the
        // representative regular/offer price (WooCommerce leaves the parent empty).
        $minRegular = null;
        $minSale    = null;

        foreach ($response->json() as $variant) {
            $attributes = collect($variant['attributes'])->mapWithKeys(
                fn($a) => [$a['name'] => $a['option']]
            )->toArray();

            $variantName = $parent->name . ' - ' . collect($variant['attributes'])->pluck('option')->implode(' / ');

            $vFields  = self::wooPriceFields($variant);
            $vRegular = $vFields['price'];
            $vSale    = $vFields['sale_price'];

            if ($vRegular > 0)            $minRegular = $minRegular === null ? $vRegular : min($minRegular, $vRegular);
            if ($vSale !== null && $vSale > 0) $minSale = $minSale === null ? $vSale : min($minSale, $vSale);

            // Create as separate product (business-scoped: never touch another
            // business's product that happens to share a Woo variation id).
            // Match by SKU first when the local row has no Woo id yet.
            $existingVariation = Product::where('business_id', $businessId)
                    ->where('woo_product_id', $variant['id'])->first()
                ?: (!empty($variant['sku']) ? Product::where('business_id', $businessId)
                    ->where('sku', $variant['sku'])->whereNull('woo_product_id')->first() : null);
            $variationData = [
                    'business_id'     => $businessId,
                    'name'            => $variantName,
                    'slug'            => \Illuminate\Support\Str::slug($variantName) . '-' . $variant['id'],
                    'sku'             => $variant['sku'] ?: 'VAR-' . $variant['id'],
                    'price'           => $vRegular,
                    'sale_price'      => $vSale,
                    'cost_price'      => $parent->cost_price ?? 0,
                    'stock'           => $variant['stock_quantity'] ?? 0,
                    'unit'            => $parent->unit ?? 'pcs',
                    'category_id'     => $parent->category_id,
                    'brand_id'        => $parent->brand_id,
                    'images'          => $variant['image']['src'] ? [$variant['image']['src']] : $parent->images,
                    'is_active'       => true,
                    'track_stock'     => true,
                    'low_stock_alert' => $parent->low_stock_alert ?? 5,
                    'woo_product_id'  => $variant['id'],
                    'woo_synced_at'   => now(),
                ];
            $variationData['is_active'] = ($variant['status'] ?? 'publish') === 'publish';
            $variationData['track_stock'] = $variant['manage_stock'] ?? true;
            // Preserve a custom local SKU (e.g. jubba W50/21 / RC W50/21);
            // only auto-generated VAR-/WOO- SKUs refresh from Woo.
            $isCustomSku = fn ($s) => $s && !str_starts_with($s, 'VAR-') && !str_starts_with($s, 'WOO-');
            if ($existingVariation && $isCustomSku($existingVariation->sku)) {
                $variationData['sku'] = $existingVariation->sku;
            }
            if ($existingVariation) { $existingVariation->update($variationData); }
            else { Product::create($variationData); }

            // Also keep in product_variants for reference
            $existingVariantRow = ProductVariant::where('product_id', $localProductId)
                ->where('woo_variant_id', $variant['id'])->first();
            ProductVariant::updateOrCreate(
                ['product_id' => $localProductId, 'woo_variant_id' => $variant['id']],
                [
                    'product_id' => $localProductId,
                    'name'       => collect($variant['attributes'])->pluck('option')->implode(' / '),
                    'sku'        => ($existingVariantRow && $isCustomSku($existingVariantRow->sku))
                        ? $existingVariantRow->sku
                        : ($variant['sku'] ?: 'VAR-' . $variant['id']),
                    'price'      => $vRegular,
                    'stock'      => $variant['stock_quantity'] ?? 0,
                    'attributes' => $attributes,
                ]
            );
        }

        // Reflect representative pricing on the parent so its Regular/Sale Price fields
        // are not blank for variable products.
        if ($minSale !== null && $minRegular !== null && $minSale >= $minRegular) $minSale = null;
        $parent->update(array_filter([
            'price'      => $minRegular,
            'sale_price' => $minSale,
            // Parent stock is the sum of its variations (Woo leaves it null).
            'stock'      => (int) ProductVariant::where('product_id', $localProductId)->sum('stock'),
        ], fn ($v) => $v !== null));
    } catch (\Exception $e) {
        Log::warning('Variant sync failed', ['product' => $wooProductId, 'error' => $e->getMessage()]);
    }
}

    // =============================================
    // SYNC STOCK: Fulfillo → WooCommerce
    // =============================================
    /**
     * Parse a Woo batch response ({update:[{id,...}|{id,error:{...}}]}).
     * Returns [successful Woo ids, error strings]. Items absent from the
     * response count as failures so counts never overstate success.
     */
    public static function parseBatchUpdateResponse(array $body, array $sentIds): array
    {
        $ok = [];
        $errors = [];
        $seen = [];
        foreach (($body['update'] ?? []) as $item) {
            if (!is_array($item) || !isset($item['id'])) continue;
            $id = (int) $item['id'];
            $seen[] = $id;
            if (!empty($item['error'])) {
                $msg = is_array($item['error'])
                    ? ($item['error']['message'] ?? $item['error']['code'] ?? 'unknown error')
                    : (string) $item['error'];
                $errors[] = "Woo #{$id}: {$msg}";
            } else {
                $ok[] = $id;
            }
        }
        foreach (array_diff(array_map('intval', $sentIds), $seen) as $id) {
            $errors[] = "Woo #{$id}: no result returned by batch API";
        }
        return [$ok, $errors];
    }

    /**
     * POST update items to a Woo batch endpoint in chunks (Woo caps batch
     * at 100; 50 keeps each request well inside gateway timeouts).
     * $items: list of payload arrays each containing 'id'.
     * Returns [successful Woo ids, error strings].
     */
    protected function batchUpdate(string $url, array $items): array
    {
        $ok = [];
        $errors = [];
        foreach (array_chunk($items, 50) as $chunk) {
            $ids = array_column($chunk, 'id');
            try {
                $response = $this->client(60)->post($url, ['update' => array_values($chunk)]);
                if ($response->successful()) {
                    [$chunkOk, $chunkErrors] = self::parseBatchUpdateResponse($response->json() ?: [], $ids);
                    $ok = array_merge($ok, $chunkOk);
                    $errors = array_merge($errors, $chunkErrors);
                } else {
                    $detail = $response->json('message') ?: ('HTTP ' . $response->status());
                    foreach ($ids as $id) $errors[] = "Woo #{$id}: {$detail}";
                    Log::warning('Woo batch update failed', ['url' => $url, 'status' => $response->status(), 'count' => count($ids)]);
                }
            } catch (\Exception $e) {
                foreach ($ids as $id) $errors[] = "Woo #{$id}: " . $e->getMessage();
                Log::warning('Woo batch update exception', ['url' => $url, 'error' => $e->getMessage(), 'count' => count($ids)]);
            }
        }
        return [$ok, $errors];
    }

    /**
     * Targeted SKU-only push for Al Baseet + Rayaan Classic matched
     * variations (the JubbaSkuAssignment set). Only rows whose local SKU
     * already equals the assigned SKU are pushed, so this never sends a
     * stale VAR-/WOO- SKU. Uses the variations batch endpoint grouped by
     * parent product. Nothing else (price/stock/status) is touched.
     */
    public function pushJubbaSkusToWoo(int $businessId): array
    {
        $plan = JubbaSkuAssignment::preview($businessId);
        $dupCombos = array_keys($plan['duplicates']);
        $colliding = collect($plan['collisions'])->pluck('sku')->all();

        $rows = [];
        $skipped = 0;
        foreach ($plan['matched'] as $row) {
            $combo = "{$row['family']}|{$row['colour']}|{$row['size']}";
            if (in_array($combo, $dupCombos, true)
                || in_array($row['new_sku'], $colliding, true)
                || $row['old_sku'] !== $row['new_sku']   // not applied locally yet
                || !$row['woo_product_id']) {
                $skipped++;
                continue;
            }
            $rows[] = $row;
        }

        // Variation product woo_product_id = Woo variation id; parent via ProductVariant.
        $parentWooByVariation = ProductVariant::whereIn('woo_variant_id', collect($rows)->pluck('woo_product_id'))
            ->with('product:id,woo_product_id,business_id')->get()
            ->filter(fn ($v) => $v->product && $v->product->business_id === $businessId)
            ->mapWithKeys(fn ($v) => [(int) $v->woo_variant_id => (int) $v->product->woo_product_id]);

        $byParent = [];
        $localIdByWooId = [];
        $errors = [];
        foreach ($rows as $row) {
            $parentWooId = $parentWooByVariation[(int) $row['woo_product_id']] ?? null;
            if (!$parentWooId) {
                $skipped++;
                $errors[] = "{$row['name']}: parent Woo product not found, skipped";
                continue;
            }
            $byParent[$parentWooId][] = ['id' => (int) $row['woo_product_id'], 'sku' => $row['new_sku']];
            $localIdByWooId[(int) $row['woo_product_id']] = $row['id'];
        }

        $updated = 0;
        foreach ($byParent as $parentWooId => $items) {
            [$ok, $batchErrors] = $this->batchUpdate(
                $this->baseUrl . "products/{$parentWooId}/variations/batch", $items);
            $updated += count($ok);
            $errors = array_merge($errors, $batchErrors);
            if ($ok) {
                Product::where('business_id', $businessId)
                    ->whereIn('id', collect($ok)->map(fn ($id) => $localIdByWooId[$id] ?? null)->filter())
                    ->update(['woo_synced_at' => now()]);
            }
        }

        if ($updated > 0) $this->settings->update(['last_synced_at' => now()]);

        return [
            'updated' => $updated,
            'failed'  => count($errors),
            'skipped' => $skipped,
            'errors'  => $errors,
        ];
    }

    /**
     * Targeted price-only push for Al Baseet (1600) + Rayaan Classic (1800)
     * + Al Arab Elite (2000). Only rows already applied locally
     * (price = target, sale_price cleared) are sent, as regular_price with
     * sale_price '' so Woo selling price equals the target. Variations go
     * through the parent variations batch endpoint; parents/simple products
     * through products/batch. Stock/status/SKU untouched.
     */
    public function pushFamilyPricesToWoo(int $businessId): array
    {
        $plan = FamilyPriceUpdate::preview($businessId);

        $rows = [];
        $skipped = 0;
        foreach ($plan['matched'] as $row) {
            if (!$row['already_correct'] || !$row['woo_product_id']) { $skipped++; continue; }
            $rows[] = $row;
        }

        $parentWooByVariation = ProductVariant::whereIn('woo_variant_id', collect($rows)->pluck('woo_product_id'))
            ->with('product:id,woo_product_id,business_id')->get()
            ->filter(fn ($v) => $v->product && $v->product->business_id === $businessId)
            ->mapWithKeys(fn ($v) => [(int) $v->woo_variant_id => (int) $v->product->woo_product_id]);

        $productItems = [];
        $variationItemsByParent = [];
        $localIdByWooId = [];
        $errors = [];
        foreach ($rows as $row) {
            $wooId = (int) $row['woo_product_id'];
            $payload = [
                'id' => $wooId,
                'regular_price' => (string) $row['target'],
                'sale_price' => '',
            ];
            $parentWooId = $parentWooByVariation[$wooId] ?? null;
            if ($parentWooId && $parentWooId !== $wooId) {
                $variationItemsByParent[$parentWooId][] = $payload;
            } elseif (($row['type'] ?? 'simple') === 'variable' || !$parentWooId) {
                // Parent variable or standalone simple product. A variation
                // product whose parent is unknown would fail here and be
                // reported, never silently sent to the wrong endpoint.
                if (($row['type'] ?? 'simple') !== 'variable' && str_contains($row['name'], ' - ')) {
                    $skipped++;
                    $errors[] = "{$row['name']}: parent Woo product not found, skipped";
                    continue;
                }
                $productItems[] = $payload;
            }
            $localIdByWooId[$wooId] = $row['id'];
        }

        $updated = 0;
        $okIds = [];
        if ($productItems) {
            [$ok, $batchErrors] = $this->batchUpdate($this->baseUrl . 'products/batch', $productItems);
            $okIds = array_merge($okIds, $ok);
            $errors = array_merge($errors, $batchErrors);
        }
        foreach ($variationItemsByParent as $parentWooId => $items) {
            [$ok, $batchErrors] = $this->batchUpdate(
                $this->baseUrl . "products/{$parentWooId}/variations/batch", $items);
            $okIds = array_merge($okIds, $ok);
            $errors = array_merge($errors, $batchErrors);
        }
        $updated = count($okIds);
        if ($okIds) {
            Product::where('business_id', $businessId)
                ->whereIn('id', collect($okIds)->map(fn ($id) => $localIdByWooId[$id] ?? null)->filter())
                ->update(['woo_synced_at' => now()]);
            $this->settings->update(['last_synced_at' => now()]);
        }

        return ['updated' => $updated, 'failed' => count($errors),
                'skipped' => $skipped, 'errors' => $errors];
    }

    public function pushStockToWoo(int $businessId): array
    {
        // Batch API instead of one PUT per product: 461 sequential PUTs
        // (30s timeout each) blew past the web gateway timeout, so the
        // request died with no banner and last_synced_at never updated.
        $products = Product::where('business_id', $businessId)
            ->whereNotNull('woo_product_id')->get();

        $parentWooByVariation = ProductVariant::whereIn('woo_variant_id', $products->pluck('woo_product_id'))
            ->with('product:id,woo_product_id,business_id')->get()
            ->filter(fn ($v) => $v->product && $v->product->business_id === $businessId)
            ->mapWithKeys(fn ($v) => [(int) $v->woo_variant_id => (int) $v->product->woo_product_id]);

        $productItems = [];
        $variationItemsByParent = [];
        $localIdByWooId = [];
        foreach ($products as $product) {
            $wooId = (int) $product->woo_product_id;
            $localIdByWooId[$wooId] = $product->id;
            $parentWooId = $parentWooByVariation[$wooId] ?? null;
            if ($parentWooId) {
                $payload = [
                    'id'             => $wooId,
                    'regular_price'  => (string) $product->price,
                    'sale_price'     => $product->sale_price ? (string) $product->sale_price : '',
                    'status'         => $product->is_active ? 'publish' : 'private',
                ];
                if ($product->sku) $payload['sku'] = $product->sku;
                if ($product->track_stock) {
                    $payload += ['stock_quantity' => (int) $product->stock, 'manage_stock' => true];
                }
                $variationItemsByParent[$parentWooId][] = $payload;
            } elseif (($product->type ?? 'simple') === 'variable') {
                $productItems[] = [
                    'id' => $wooId, 'name' => $product->name,
                    'status' => $product->is_active ? 'publish' : 'draft',
                ];
            } else {
                $payload = [
                    'id'            => $wooId,
                    'name'          => $product->name,
                    'regular_price' => (string) $product->price,
                    'sale_price'    => $product->sale_price ? (string) $product->sale_price : '',
                    'status'        => $product->is_active ? 'publish' : 'draft',
                ];
                if ($product->sku) $payload['sku'] = $product->sku;
                if ($product->track_stock) {
                    $payload += ['stock_quantity' => (int) $product->stock, 'manage_stock' => true];
                }
                $productItems[] = $payload;
            }
        }

        $updated = 0;
        $errors = [];
        $okIds = [];
        if ($productItems) {
            [$ok, $batchErrors] = $this->batchUpdate($this->baseUrl . 'products/batch', $productItems);
            $okIds = array_merge($okIds, $ok);
            $errors = array_merge($errors, $batchErrors);
        }
        foreach ($variationItemsByParent as $parentWooId => $items) {
            [$ok, $batchErrors] = $this->batchUpdate(
                $this->baseUrl . "products/{$parentWooId}/variations/batch", $items);
            $okIds = array_merge($okIds, $ok);
            $errors = array_merge($errors, $batchErrors);
        }
        $updated = count($okIds);
        if ($okIds) {
            Product::where('business_id', $businessId)
                ->whereIn('id', collect($okIds)->map(fn ($id) => $localIdByWooId[$id] ?? null)->filter())
                ->update(['woo_synced_at' => now()]);
            $this->settings->update(['last_synced_at' => now()]);
        }

        return ['updated' => $updated, 'failed' => count($errors), 'errors' => $errors];
    }

    /**
     * Read-only Woo vs app comparison (no writes either side).
     * Counts matched / missing / price & stock differences by Woo id.
     */
    public function diffReport(int $businessId): array
    {
        $woo = [];
        $page = 1;
        do {
            $response = $this->client()->get($this->baseUrl . 'products', [
                'per_page' => 100, 'page' => $page, 'status' => 'any',
            ]);
            if (!$response->successful()) break;
            $items = $response->json() ?: [];
            foreach ($items as $wp) {
                $woo[(int) $wp['id']] = $wp;
                if (($wp['type'] ?? '') === 'variable') {
                    $vr = $this->client()->get($this->baseUrl . "products/{$wp['id']}/variations", ['per_page' => 100, 'status' => 'any']);
                    foreach (($vr->successful() ? $vr->json() : []) ?: [] as $v) $woo[(int) $v['id']] = $v;
                }
            }
            $page++;
        } while (count($items) === 100 && $page <= 50);

        $local = Product::where('business_id', $businessId)->whereNotNull('woo_product_id')->get()
            ->keyBy(fn ($p) => (int) $p->woo_product_id);
        $matched = $priceDiffs = $stockDiffs = 0;
        foreach ($woo as $id => $wp) {
            $lp = $local->get($id);
            if (!$lp) continue;
            $matched++;
            // Variable parents carry no own price in Woo (range only);
            // their variations are compared individually.
            if (($wp['type'] ?? '') !== 'variable') {
                $wooPrice = self::effectivePrice($wp);
                if ($wooPrice > 0 && abs($wooPrice - (float) $lp->current_price) > 0.01) $priceDiffs++;
            }
            if (isset($wp['stock_quantity']) && $wp['stock_quantity'] !== null
                && (int) $wp['stock_quantity'] !== (int) $lp->stock) $stockDiffs++;
        }
        return [
            'woo_total'     => count($woo),
            'local_total'   => Product::where('business_id', $businessId)->count(),
            'matched'       => $matched,
            'missing_local' => count($woo) - $matched,
            'missing_woo'   => $local->keys()->diff(array_keys($woo))->count(),
            'price_diffs'   => $priceDiffs,
            'stock_diffs'   => $stockDiffs,
        ];
    }

    // =============================================
    // SYNC ORDERS: WooCommerce → Fulfillo
    // =============================================
    public function syncOrdersFromWoo(int $businessId, string $after = null): array
    {
        $imported = 0;
        $errors   = [];
        $page     = 1;

        $params = ['per_page' => 50, 'page' => $page, 'orderby' => 'date', 'order' => 'desc'];
        if ($after) $params['after'] = $after;

        do {
            try {
                $params['page'] = $page;
                $response = $this->client()->get($this->baseUrl . 'orders', $params);

                if (!$response->successful()) {
                    $errors[] = 'Failed to fetch orders page ' . $page;
                    break;
                }

                $wooOrders = $response->json();
                if (empty($wooOrders)) break;

                foreach ($wooOrders as $wo) {
                    try {
                        // Skip if already imported
                        if (Order::where('business_id', $businessId)->where('woo_order_id', $wo['id'])->exists()) {
                            continue;
                        }

                        $this->importWooOrder($wo, $businessId);
                        $imported++;

                    } catch (\Exception $e) {
                        $errors[] = "Order #{$wo['id']}: " . $e->getMessage();
                        Log::error('WooCommerce order import error', ['order' => $wo['id'], 'error' => $e->getMessage()]);
                    }
                }

                $page++;

            } catch (\Exception $e) {
                $errors[] = 'Page ' . $page . ': ' . $e->getMessage();
                break;
            }

        } while (count($wooOrders ?? []) === 50);

        $this->settings->update(['last_synced_at' => now()]);

        return ['imported' => $imported, 'errors' => $errors];
    }

    // =============================================
    // IMPORT SINGLE WOO ORDER
    // =============================================
    public function importWooOrder(array $wo, int $businessId): Order
    {
        // Find or create customer
        $customer = null;
        if (!empty($wo['billing']['email']) || !empty($wo['billing']['phone'])) {
            $customer = Customer::firstOrCreate(
                [
                    'business_id' => $businessId,
                    'phone'       => $wo['billing']['phone'] ?? null,
                ],
                [
                    'name'    => trim(($wo['billing']['first_name'] ?? '') . ' ' . ($wo['billing']['last_name'] ?? '')),
                    'email'   => $wo['billing']['email'] ?? null,
                    'address' => $wo['billing']['address_1'] ?? '',
                    'area'    => $wo['billing']['city'] ?? '',
                    'district'=> $wo['billing']['state'] ?? '',
                    'woo_customer_id' => $wo['customer_id'] ?? null,
                ]
            );
        }

        $shippingName = trim(($wo['shipping']['first_name'] ?? '') . ' ' . ($wo['shipping']['last_name'] ?? ''));
        $customerName = $shippingName ?: trim(($wo['billing']['first_name'] ?? '') . ' ' . ($wo['billing']['last_name'] ?? '')) ?: 'WooCommerce Customer';

        // Map WooCommerce status
        $status = match($wo['status']) {
            'pending'    => 'pending',
            'processing' => 'processing',
            'on-hold'    => 'confirmed',
            'completed'  => 'completed',
            'cancelled'  => 'cancelled',
            'refunded'   => 'returned',
            'failed'     => 'cancelled',
            default      => 'pending',
        };

        // Payment status: COD means pay-on-delivery, so it is NEVER paid at sync
        // time (the courier collects it) — regardless of Woo's status/date_paid.
        // Only a non-COD order with a real payment date counts as paid.
        $method = strtolower($wo['payment_method'] ?? '');
        $title  = strtolower($wo['payment_method_title'] ?? '');
        $isCod  = $method === 'cod' || str_contains($method, 'cod') || str_contains($title, 'cash on delivery');
        $paymentStatus = (!$isCod && !empty($wo['date_paid'] ?? $wo['date_paid_gmt'] ?? null)) ? 'paid' : 'unpaid';

        $total    = floatval($wo['total']);
        $shipping = floatval($wo['shipping_total']);
        $discount = floatval($wo['discount_total']);
        $subtotal = $total - $shipping + $discount;

        $order = Order::create([
            'business_id'       => $businessId,
            'customer_id'       => $customer?->id,
            'created_by'        => $this->systemUserId,
            'order_number'      => 'WOO-' . $wo['id'],
            'source'            => 'woocommerce',
            'status'            => $status,
            'payment_status'    => $paymentStatus,
            'payment_method'    => $wo['payment_method'] ?? 'cod',
            'customer_name'     => $customerName,
            'customer_phone'    => $wo['billing']['phone'] ?? null,
            'shipping_address'  => ($wo['shipping']['address_1'] ?? '') . ' ' . ($wo['shipping']['address_2'] ?? ''),
            'shipping_area'     => $wo['shipping']['city'] ?? '',
            'shipping_district' => $wo['shipping']['state'] ?? '',
            'subtotal'          => $subtotal,
            'discount'          => $discount,
            'shipping_charge'   => $shipping,
            'total'             => $total,
            'paid_amount'       => $paymentStatus === 'paid' ? $total : 0,
            'due_amount'        => $paymentStatus === 'paid' ? 0 : $total,
            'woo_order_id'      => $wo['id'],
            'woo_synced_at'     => now(),
        ]);

        // Create order items
        foreach ($wo['line_items'] as $item) {
            // Try to match local product
            $localProduct = Product::where('business_id', $businessId)
                ->where('woo_product_id', $item['product_id'])
                ->first();

            OrderItem::create([
                'order_id'     => $order->id,
                'product_id'   => $localProduct?->id,
                'product_name' => $item['name'],
                'sku'          => $item['sku'] ?? null,
                'price'        => floatval($item['price']),
                'cost_price'   => $localProduct?->cost_price ?? 0,
                'quantity'     => $item['quantity'],
                'discount'     => floatval($item['total_tax'] ?? 0),
                'total'        => floatval($item['total']),
            ]);
        }

        return $order;
    }

    // =============================================
    // UPDATE ORDER STATUS IN WOO
    // =============================================
    public function updateOrderStatus(Order $order, string $status): bool
    {
        if (!$order->woo_order_id) return false;

        $wooStatus = match($status) {
            'pending'    => 'pending',
            'confirmed'  => 'on-hold',
            'processing' => 'processing',
            'shipped'    => 'processing',
            'delivered'  => 'completed',
            'completed'  => 'completed',
            'cancelled'  => 'cancelled',
            'returned'   => 'refunded',
            default      => 'processing',
        };

        try {
            $response = $this->client()->put(
                $this->baseUrl . "orders/{$order->woo_order_id}",
                ['status' => $wooStatus]
            );

            return $response->successful();
        } catch (\Exception $e) {
            Log::error('WooCommerce order status update failed', ['error' => $e->getMessage()]);
            return false;
        }
    }

    // =============================================
    // HANDLE WEBHOOK
    // =============================================
    public function handleWebhook(string $topic, array $payload, int $businessId): void
    {
        match($topic) {
            'order.created', 'order.updated' => $this->handleOrderWebhook($payload, $businessId),
            'product.updated'                => $this->handleProductWebhook($payload, $businessId),
            default => Log::info('Unknown WooCommerce webhook topic: ' . $topic),
        };
    }

    protected function handleOrderWebhook(array $payload, int $businessId): void
    {
        $existing = Order::where('business_id', $businessId)
            ->where('woo_order_id', $payload['id'])
            ->first();

        if ($existing) {
            $status = match($payload['status']) {
                'processing' => 'processing',
                'completed'  => 'completed',
                'cancelled'  => 'cancelled',
                'refunded'   => 'returned',
                default      => $existing->status,
            };
            $existing->update(['status' => $status, 'woo_synced_at' => now()]);
        } else {
            $this->importWooOrder($payload, $businessId);
        }
    }

    protected function handleProductWebhook(array $payload, int $businessId): void
    {
        $product = Product::where('business_id', $businessId)
            ->where('woo_product_id', $payload['id'])
            ->first();

        if ($product) {
            $product->update([
                'stock'         => $payload['stock_quantity'] ?? $product->stock,
                'price'         => self::wooPriceFields($payload)['price'] ?: $product->price,
                'sale_price'    => self::wooPriceFields($payload)['sale_price'],
                'is_active'     => $payload['status'] === 'publish',
                'woo_synced_at' => now(),
            ]);
        }
    }
}
