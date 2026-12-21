<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Category;
use App\Models\Brand;
use App\Models\Attribute;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use App\Support\ProductFamily;
use App\Support\ProductSearch;
use App\Support\JubbaSkuAssignment;
use App\Support\FamilyPriceUpdate;
use App\Support\ProductDeletion;
use Illuminate\Support\Facades\Storage;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $bizId = auth()->user()->business_id;

        $query = Product::where('business_id', $bizId)
            ->with(['category', 'brand', 'variants'])
            ->orderByDesc('created_at');

        // Search pre-filter: expanded terms (colour-initial shorthand
        // "w50/21" -> white, 50/21, 50, 21). ProductSearch::score then
        // strictly filters/ranks below, so loose LIKE hits (letter "w"
        // inside "Wear", "21" inside a longer number) never show.
        $search = trim((string) $request->search);
        if ($search !== '') {
            $terms = array_unique(array_merge([$search], ProductSearch::terms($search)));
            $query->where(function ($q) use ($terms) {
                foreach ($terms as $term) {
                    $like = '%' . ProductSearch::likeEscape($term) . '%';
                    $q->orWhere('name', 'like', $like)
                      ->orWhere('sku', 'like', $like)
                      ->orWhere('barcode', 'like', $like)
                      ->orWhereHas('variants', fn ($v) => $v->where('sku', 'like', $like)
                          ->orWhere('name', 'like', $like)
                          ->orWhere('attributes', 'like', $like));
                }
            });
        }

        // Category filter
        if ($cat = $request->category) {
            $query->where('category_id', $cat);
        }

        // Stock filter
        match ($request->stock) {
            'low'  => $query->whereRaw('stock > 0 AND stock <= low_stock_alert'),
            'out'  => $query->where('stock', '<=', 0),
            'in'   => $query->whereRaw('stock > low_stock_alert'),
            default => null,
        };

        $grouped = $request->boolean('grouped');
        $families = null;
        $page = max(1, (int) $request->page);
        $paginate = fn ($items, $total) => new \Illuminate\Pagination\LengthAwarePaginator(
            $items, $total, 20, $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );
        if ($search !== '') {
            // Strict score filter + ranking (exact colour+size first).
            $ranked = $query->limit(5000)->get()
                ->map(fn ($p) => ['p' => $p, 'score' => ProductSearch::score($p, $search)])
                ->filter(fn ($x) => $x['score'] > 0)
                ->sortBy([['score', 'desc'], fn ($a, $b) => strcasecmp($a['p']->name, $b['p']->name)])
                ->map(fn ($x) => $x['p'])->values();
            $products = $paginate($ranked->slice(($page - 1) * 20, 20)->values(), $ranked->count());
            if ($grouped) {
                $groupedFamilies = ProductFamily::group($ranked);
                // Family containing the best match first; keep ranking
                // order of variations inside each family.
                foreach ($groupedFamilies as &$f) {
                    $f['products'] = $f['products']
                        ->sortBy(fn ($p) => $ranked->search(fn ($x) => $x->id === $p->id))->values();
                }
                unset($f);
                usort($groupedFamilies, fn ($a, $b) =>
                    $ranked->search(fn ($x) => $x->id === $a['products']->first()->id)
                    <=> $ranked->search(fn ($x) => $x->id === $b['products']->first()->id));
                $families = $paginate(array_slice($groupedFamilies, ($page - 1) * 20, 20), count($groupedFamilies));
            }
        } elseif ($grouped) {
            $all = (clone $query)->orderBy('name')->limit(5000)->get();
            $groupedFamilies = ProductFamily::group($all);
            $families = $paginate(array_slice($groupedFamilies, ($page - 1) * 20, 20), count($groupedFamilies));
            $products = $query->paginate(20);
        } else {
            $products = $query->paginate(20);
        }
        $categories      = Category::where('business_id', $bizId)->orderBy('name')->get();
        $brands          = Brand::where('business_id', $bizId)->orderBy('name')->get();
        $totalProducts   = Product::where('business_id', $bizId)->count();
        $lowStockCount   = Product::where('business_id', $bizId)->whereRaw('stock > 0 AND stock <= low_stock_alert')->count();
        $outOfStockCount = Product::where('business_id', $bizId)->where('stock', '<=', 0)->count();

        return view('products.index', compact('products', 'categories', 'brands', 'totalProducts', 'lowStockCount', 'outOfStockCount', 'grouped', 'families'));
    }

    public function create()
    {
        $bizId      = auth()->user()->business_id;
        $categories = Category::where('business_id', $bizId)->orderBy('name')->get();
        $brands     = Brand::where('business_id', $bizId)->orderBy('name')->get();
        $attributes = Attribute::where('business_id', $bizId)->with('values')->get();

        return view('products.form', compact('categories', 'brands', 'attributes'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'name'            => 'required|string|max:255',
            'price'           => 'required|numeric|min:0',
            'cost_price'      => 'nullable|numeric|min:0',
            'sale_price'      => 'nullable|numeric|min:0',
            'stock'           => 'nullable|integer|min:0',
            'low_stock_alert' => 'nullable|integer|min:0',
            'sku'             => 'nullable|string|max:100',
            'barcode'         => 'nullable|string|max:100',
            'images.*'        => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        $bizId  = auth()->user()->business_id;
        $images = [];

        // Upload images
        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $image) {
                $path = $image->store("businesses/{$bizId}/products", 'public');
                $images[] = $path;
            }
        }

        // Keep existing images if editing (won't happen on create, but safe)
        if ($request->existing_images) {
            $images = array_merge($request->existing_images, $images);
        }

        $product = Product::create([
            'business_id'     => $bizId,
            'category_id'     => $request->category_id ?: null,
            'brand_id'        => $request->brand_id ?: null,
            'name'            => $request->name,
            'slug'            => $this->uniqueSlug($request->name, $bizId),
            'sku'             => $request->sku ?: 'SKU-' . strtoupper(Str::random(6)),
            'barcode'         => $request->barcode,
            'description'     => $request->description,
            'price'           => $request->price,
            'cost_price'      => $request->cost_price ?? 0,
            'sale_price'      => $request->sale_price ?: null,
            'stock'           => $request->stock ?? 0,
            'low_stock_alert' => $request->low_stock_alert ?? 5,
            'type'            => $request->type ?? 'simple',
            'unit'            => $request->unit ?? 'pcs',
            'weight'          => $request->weight,
            'images'          => $images,
            'is_active'       => $request->boolean('is_active', true),
            'track_stock'     => $request->boolean('track_stock', true),
            'track_variant_stock' => $request->boolean('track_variant_stock', false),
        ]);

        return redirect()->route('products.index')
            ->with('success', "Product '{$product->name}' created successfully!");
    }

    public function show(Product $product)
    {
        $this->authorizeProduct($product);
        $product->load(['category', 'brand', 'variants', 'billOfMaterials']);
        $deletion = ProductDeletion::assess($product);
        return view('products.show', compact('product', 'deletion'));
    }

    public function quickEdit(Product $product)
    {
        $this->authorizeProduct($product);
        return response()->json([
            'id'              => $product->id,
            'name'            => $product->name,
            'description'     => $product->description,
            'sku'             => $product->sku,
            'barcode'         => $product->barcode,
            'price'           => $product->price,
            'cost_price'      => $product->cost_price,
            'sale_price'      => $product->sale_price,
            'stock'           => $product->stock,
            'low_stock_alert' => $product->low_stock_alert,
            'category_id'     => $product->category_id,
            'brand_id'        => $product->brand_id,
            'type'            => $product->type,
            'unit'            => $product->unit,
            'is_active'       => $product->is_active,
            'images'          => $product->images ?? [],
            'update_url'      => route('products.update', $product),
            'edit_url'        => route('products.edit', $product),
        ]);
    }

    public function edit(Product $product)
    {
        $this->authorizeProduct($product);
        $bizId      = auth()->user()->business_id;
        $categories = Category::where('business_id', $bizId)->orderBy('name')->get();
        $brands     = Brand::where('business_id', $bizId)->orderBy('name')->get();
        $attributes = Attribute::where('business_id', $bizId)->with('values')->get();

        return view('products.form', compact('product', 'categories', 'brands', 'attributes'));
    }

    public function update(Request $request, Product $product)
    {
        $this->authorizeProduct($product);

        $request->validate([
            'name'       => 'required|string|max:255',
            'price'      => 'required|numeric|min:0',
            'images.*'   => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        $bizId = auth()->user()->business_id;

        // Start with existing images — if existing_images not sent at all (e.g. quick-edit),
        // keep the product's current images instead of wiping them.
        if ($request->has('existing_images')) {
            $images = $request->existing_images ?? [];
        } else {
            $images = $product->images ?? [];
        }

        // Upload new images
        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $image) {
                $path = $image->store("businesses/{$bizId}/products", 'public');
                $images[] = $path;
            }
        }

        $product->update([
            'category_id'     => $request->category_id ?: null,
            'brand_id'        => $request->brand_id ?: null,
            'name'            => $request->name,
            'sku'             => $request->sku,
            'barcode'         => $request->barcode,
            'description'     => $request->description,
            'price'           => $request->price,
            'cost_price'      => $request->cost_price ?? 0,
            'sale_price'      => $request->sale_price ?: null,
            'stock'           => $request->stock ?? 0,
            'low_stock_alert' => $request->low_stock_alert ?? 5,
            'type'            => $request->type ?? 'simple',
            'unit'            => $request->unit ?? 'pcs',
            'weight'          => $request->weight,
            'images'          => $images,
            'is_active'       => $request->boolean('is_active', true),
            'track_stock'     => $request->boolean('track_stock', true),
            // Quick-edit does not send this field; preserve the current opt-in.
            'track_variant_stock' => $request->has('track_variant_stock')
                ? $request->boolean('track_variant_stock')
                : (bool) $product->track_variant_stock,
        ]);

        if ($product->fresh()->usesVariantStock()) {
            // products.stock is a maintained cache of the variant sum.
            app(\App\Services\StockService::class)->syncProductStockFromVariants($product->fresh());
        }

        // AJAX (inline slide-over) save: return JSON so the page never navigates.
        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => "Product '{$product->name}' updated successfully!",
            ]);
        }

        // Full-page save: return to the same list page (preserves pagination/filters)
        // instead of jumping back to page 1.
        return redirect()->back()
            ->with('success', "Product '{$product->name}' updated successfully!");
    }

    /**
     * Set one variant's stock (owner stock entry for variant-tracked
     * products). Audited; products.stock re-syncs to the variant sum.
     */
    public function updateVariantStock(\Illuminate\Http\Request $request, Product $product, int $variant)
    {
        $this->authorizeProduct($product);
        $data = $request->validate(['stock' => 'required|integer|min:0|max:1000000']);
        app(\App\Services\StockService::class)->setVariantStock(
            auth()->user()->business_id, $product->id, $variant, (int) $data['stock']
        );

        return redirect()->back()->with('success', 'Variant stock updated.');
    }

    public function destroy(\Illuminate\Http\Request $request, Product $product)
    {
        // Deleting financial/operational records is admin-only; the UI hides these
        // buttons for other roles but the endpoint must enforce it too.
        abort_unless(auth()->user()->isAdmin(), 403, 'Only an admin can delete this.');
        $this->authorizeProduct($product);
        if (!$request->boolean('confirmed')) {
            return redirect()->back()->with('error', 'Tick the confirmation box to delete/archive this product. Nothing was changed.');
        }
        $name = $product->name;
        $assessment = ProductDeletion::assess($product);

        if ($assessment['decision'] === 'blocked_stock') {
            return redirect()->back()->with('error',
                "Cannot delete '{$name}': {$assessment['stock_on_hand']} unit(s) still in stock. Adjust stock to zero first. Nothing was changed.");
        }

        $this->logActivity($assessment['decision'] === 'archive' ? 'archived' : 'deleted', $product, [
            'name'       => $product->name,
            'sku'        => $product->sku,
            'stock'      => $product->stock,
            'references' => $assessment['references'],
        ]);

        if ($assessment['decision'] === 'archive') {
            // Historical references exist: soft-delete + inactive keeps
            // orders/reports intact while removing it from every list.
            $product->update(['is_active' => false]);
            $product->delete();
            $reason = implode(', ', $assessment['reasons']);
            return redirect()->route('products.index')
                ->with('success', "Product '{$name}' archived (removed from lists, history kept) because it has: {$reason}.");
        }

        // No stock, no references: permanent delete is safe.
        \Illuminate\Support\Facades\DB::transaction(function () use ($product) {
            $product->variants()->delete();
            $product->forceDelete();
        });

        return redirect()->route('products.index')
            ->with('success', "Product '{$name}' permanently deleted (no stock or references).");
    }

    // ── Generate barcode for a single product ────────────────
    /**
     * Duplicate a product (and its variants) into a new draft, then open it in the
     * editor so the user can tweak and save. SKU/barcode are cleared to avoid clashes.
     */
    public function duplicate(Product $product)
    {
        $this->authorizeProduct($product);

        $copy = $product->replicate([
            'woo_product_id', 'woo_synced_at', 'created_at', 'updated_at',
        ]);
        $rand             = \Illuminate\Support\Str::upper(\Illuminate\Support\Str::random(4));
        $copy->name       = \Illuminate\Support\Str::limit($product->name, 90, '') . ' (Copy)';
        $copy->slug       = $product->slug ? $product->slug . '-copy-' . \Illuminate\Support\Str::lower($rand) : null;
        // Keep the SKU but make it unique with a -COPY suffix so it isn't identical.
        $copy->sku        = $product->sku ? $product->sku . '-COPY-' . $rand : null;
        $copy->barcode    = null;   // a barcode must be physically unique — leave blank
        $copy->is_active  = true;
        $copy->save();

        // Copy variants too, keeping their SKU with a unique suffix.
        foreach ($product->variants as $v) {
            $nv = $v->replicate(['woo_variant_id']);
            $nv->product_id = $copy->id;
            $nv->sku        = $v->sku ? $v->sku . '-COPY-' . $rand : null;
            $nv->barcode    = null;
            $nv->save();
        }

        return redirect()->route('products.edit', $copy)
            ->with('success', "Duplicated '{$product->name}'. Edit the copy and save.");
    }

    public function generateBarcode(Product $product)
    {
        $this->authorizeProduct($product);

        if (!$product->barcode) {
            // Generate unique CODE128-compatible barcode
            // Format: prefix (3 chars) + business_id (3 digits) + product_id (6 digits)
            $prefix   = strtoupper(substr(preg_replace('/[^A-Z0-9]/i', '', auth()->user()->business->name ?? 'BIZ'), 0, 3));
            $barcode  = $prefix . str_pad($product->business_id, 3, '0', STR_PAD_LEFT) . str_pad($product->id, 6, '0', STR_PAD_LEFT);
            $product->update(['barcode' => $barcode]);
        }

        return response()->json([
            'success' => true,
            'barcode' => $product->barcode,
            'product_id' => $product->id,
        ]);
    }

    // ── Generate barcodes for ALL products without one ────────
    public function generateBarcodesBulk(Request $request)
    {
        $bizId    = auth()->user()->business_id;
        $business = auth()->user()->business;
        $prefix   = strtoupper(substr(preg_replace('/[^A-Z0-9]/i', '', $business->name ?? 'BIZ'), 0, 3));

        $products = Product::where('business_id', $bizId)
            ->whereNull('barcode')
            ->orWhere('barcode', '')
            ->get();

        $count = 0;
        foreach ($products as $p) {
            if (!$p->barcode) {
                $p->update(['barcode' => $prefix . str_pad($bizId, 3, '0', STR_PAD_LEFT) . str_pad($p->id, 6, '0', STR_PAD_LEFT)]);
                $count++;
            }
        }

        return response()->json(['success' => true, 'count' => $count]);
    }

    public function syncPage()
    {
        $bizId   = auth()->user()->business_id;
        $wooSettings = \App\Models\WoocommerceSetting::where('business_id', $bizId)->first();
        return view('products.sync', compact('wooSettings'));
    }

    public function doSync(Request $request)
    {
        $bizId = auth()->user()->business_id;
        $wooSettings = \App\Models\WoocommerceSetting::where('business_id', $bizId)
            ->where('is_active', true)->first();

        if (!$wooSettings) {
            return redirect()->route('products.sync')
                ->with('error', 'WooCommerce not configured. Go to Integrations → WooCommerce to set it up.');
        }

        // Sync page posts sync_type (pull_all/push_all/full/diff); older callers post type.
        $type    = $request->sync_type ?? $request->type ?? 'products';
        $service = new \App\Services\WooCommerceService($wooSettings);

        if ($type === 'diff') {
            $report = $service->diffReport($bizId);
            $msg = "Woo vs app: {$report['woo_total']} Woo item(s), {$report['local_total']} app product(s), "
                 . "{$report['matched']} matched, {$report['missing_local']} missing in app, "
                 . "{$report['missing_woo']} not in Woo, {$report['price_diffs']} price diff(s), "
                 . "{$report['stock_diffs']} stock diff(s). Nothing was changed.";
            return redirect()->route('products.sync')->with('success', $msg);
        } elseif ($type === 'full') {
            $pull = $service->syncProductsFromWoo($bizId);
            $push = $service->pushStockToWoo($bizId);
            $msg = "Full sync: {$pull['imported']} imported, {$pull['updated']} updated, {$push['updated']} pushed to Woo, " . ($push['failed'] ?? 0) . " push failed.";
            $result = ['errors' => array_merge($pull['errors'], $push['errors'])];
        } elseif ($type === 'stock' || $type === 'push_all') {
            $result = $service->pushStockToWoo($bizId);
            $msg = "Stock pushed: {$result['updated']} products updated, " . ($result['failed'] ?? count($result['errors'])) . " failed.";
        } else {
            $result = $service->syncProductsFromWoo($bizId);
            $msg = "Sync complete: {$result['imported']} imported, {$result['updated']} updated.";
        }

        if (!empty($result['errors'])) {
            $msg .= ' ' . count($result['errors']) . ' error(s) occurred.';
        }

        return redirect()->route('products.sync')->with('success', $msg);
    }

    /** Read-only preview: Al Baseet (W50/21) + Rayaan Classic (RC W50/21) SKUs. */
    public function jubbaSkuPreview()
    {
        $plan = JubbaSkuAssignment::preview(auth()->user()->business_id);
        $c = $plan['counts'];
        $msg = "Jubba SKU preview (nothing changed): {$c['matched']} variation(s) matched, "
             . "{$c['to_update']} to update, {$c['already_correct']} already correct, "
             . "{$c['duplicate_combos']} duplicate combo(s) (skipped on apply), "
             . "{$c['missing']} expected combo(s) missing, {$c['unmatched']} unmatched, "
             . "{$c['collisions']} SKU collision(s).";
        return redirect()->route('products.sync')->with('success', $msg)
            ->with('jubba_sku_plan', $plan);
    }

    /** Apply Al Baseet + Rayaan Classic SKUs. No create/delete; duplicates skipped. */
    public function jubbaSkuApply(Request $request)
    {
        if (! $request->boolean('confirmed')) {
            return redirect()->route('products.sync')
                ->with('error', 'Tick the confirmation checkbox before applying Jubba SKUs. Nothing was changed.');
        }

        $r = JubbaSkuAssignment::apply(auth()->user()->business_id);
        $msg = "Jubba SKU applied: {$r['updated']} product(s) updated "
             . "({$r['variant_rows_updated']} variant row(s)), "
             . "{$r['skipped_duplicate']} duplicate(s) skipped, "
             . "{$r['skipped_collision']} collision(s) skipped, "
             . "{$r['missing']} combo(s) missing, {$r['unmatched']} unmatched. "
             . "Use Push Jubba SKUs below to send only these SKUs to WooCommerce.";
        return redirect()->route('products.sync')->with('success', $msg);
    }

    /** Push only Al Baseet + Rayaan Classic SKUs to Woo (batch, SKU field only). */
    public function jubbaSkuPushWoo(Request $request)
    {
        if (! $request->boolean('confirmed')) {
            return redirect()->route('products.sync')
                ->with('error', 'Tick the confirmation checkbox before pushing Jubba SKUs to WooCommerce. Nothing was changed.');
        }
        $bizId = auth()->user()->business_id;
        $wooSettings = \App\Models\WoocommerceSetting::where('business_id', $bizId)
            ->where('is_active', true)->first();
        if (!$wooSettings) {
            return redirect()->route('products.sync')
                ->with('error', 'WooCommerce not configured. Go to Integrations → WooCommerce to set it up.');
        }
        $r = (new \App\Services\WooCommerceService($wooSettings))->pushJubbaSkusToWoo($bizId);
        $msg = "Jubba SKU push to Woo: {$r['updated']} variation SKU(s) updated, "
             . "{$r['failed']} failed, {$r['skipped']} skipped "
             . "(duplicate/not applied/no Woo id). Only Al Baseet + Rayaan Classic SKUs were sent.";
        if ($r['errors']) {
            $msg .= ' First errors: ' . implode(' | ', array_slice($r['errors'], 0, 3));
        }
        return redirect()->route('products.sync')
            ->with($r['failed'] && !$r['updated'] ? 'error' : 'success', $msg);
    }

    private function familyPriceSummary(array $families): string
    {
        return collect($families)->map(fn ($f) =>
            "{$f['label']} → ৳{$f['target']}: {$f['matched']} matched "
            . "({$f['parents']} parent), {$f['to_update']} to update, "
            . "{$f['already_correct']} already correct, current "
            . ($f['current_min'] === null ? 'n/a' : "৳{$f['current_min']}–৳{$f['current_max']}"))
            ->implode('; ');
    }

    /** Read-only preview: Al Baseet 1600 / Rayaan 1800 / Al Arab Elite 2000. */
    public function familyPricePreview()
    {
        $plan = FamilyPriceUpdate::preview(auth()->user()->business_id);
        $c = $plan['counts'];
        $msg = "Family price preview (nothing changed): "
             . $this->familyPriceSummary($plan['families'])
             . ". Total {$c['matched']} matched, {$c['to_update']} to update, "
             . "{$c['already_correct']} already correct, {$c['excluded']} excluded (Mixed/Deep).";
        return redirect()->route('products.sync')->with('success', $msg)
            ->with('family_price_plan', $plan);
    }

    /** Apply family prices in ERP: price = target, sale_price cleared. */
    public function familyPriceApply(Request $request)
    {
        if (! $request->boolean('confirmed')) {
            return redirect()->route('products.sync')
                ->with('error', 'Tick the confirmation checkbox before applying family prices. Nothing was changed.');
        }
        $r = FamilyPriceUpdate::apply(auth()->user()->business_id);
        $msg = "Family prices applied in ERP: {$r['updated']} product(s) updated "
             . "({$r['variant_rows_updated']} variant row(s) incl. copies), "
             . "{$r['excluded']} excluded (Mixed/Deep). "
             . "Use Push Family Prices below to send only these prices to WooCommerce.";
        return redirect()->route('products.sync')->with('success', $msg);
    }

    /** Push only the three family prices to Woo (batch, price fields only). */
    public function familyPricePushWoo(Request $request)
    {
        if (! $request->boolean('confirmed')) {
            return redirect()->route('products.sync')
                ->with('error', 'Tick the confirmation checkbox before pushing family prices to WooCommerce. Nothing was changed.');
        }
        $bizId = auth()->user()->business_id;
        $wooSettings = \App\Models\WoocommerceSetting::where('business_id', $bizId)
            ->where('is_active', true)->first();
        if (!$wooSettings) {
            return redirect()->route('products.sync')
                ->with('error', 'WooCommerce not configured. Go to Integrations → WooCommerce to set it up.');
        }
        $r = (new \App\Services\WooCommerceService($wooSettings))->pushFamilyPricesToWoo($bizId);
        $msg = "Family price push to Woo: {$r['updated']} updated, "
             . "{$r['failed']} failed, {$r['skipped']} skipped "
             . "(not applied locally/no Woo id/no parent). "
             . "Only Al Baseet 1600, Rayaan Classic 1800, Al Arab Elite 2000 prices were sent.";
        if ($r['errors']) {
            $msg .= ' First errors: ' . implode(' | ', array_slice($r['errors'], 0, 3));
        }
        return redirect()->route('products.sync')
            ->with($r['failed'] && !$r['updated'] ? 'error' : 'success', $msg);
    }

    public function export(Request $request)
    {
        $bizId    = auth()->user()->business_id;
        $products = Product::where('business_id', $bizId)
            ->with(['category', 'brand'])
            ->orderByDesc('created_at')
            ->get();

        $filename = 'products-' . date('Y-m-d') . '.csv';
        $headers  = ['Content-Type' => 'text/csv', 'Content-Disposition' => "attachment; filename=\"{$filename}\""];

        $callback = function () use ($products) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['ID', 'Name', 'SKU', 'Barcode', 'Category', 'Brand', 'Price', 'Cost Price', 'Sale Price', 'Stock', 'Status']);
            foreach ($products as $p) {
                fputcsv($handle, [
                    $p->id, $p->name, $p->sku, $p->barcode,
                    $p->category?->name, $p->brand?->name,
                    $p->price, $p->cost_price, $p->sale_price ?? '',
                    $p->stock, $p->is_active ? 'Active' : 'Inactive',
                ]);
            }
            fclose($handle);
        };

        return response()->stream($callback, 200, $headers);
    }

    // AJAX search for POS / order form.
    // Multi-token: every word must match name/SKU/barcode or a variant's
    // name/SKU/attributes, so "baseet white 52" finds that variation.
    // ?grouped=1 returns families with their variations + stock status.
    public function apiSearch(Request $request)
    {
        $bizId = auth()->user()->business_id;
        $q = trim((string) $request->q);
        // Candidate fetch is broad (full query + separator-split parts,
        // e.g. "w50/21" -> w50/21, w50, 21); ProductSearch::score then
        // filters and ranks, exact SKU first.
        $terms = array_slice(array_unique(array_merge([$q], ProductSearch::terms($q))), 0, 12);

        $query = Product::where('business_id', $bizId)->where('is_active', true)->with('variants');
        if ($q !== '') {
            $query->where(function ($outer) use ($terms) {
                foreach ($terms as $term) {
                    if ($term === '') continue;
                    $like = '%' . ProductSearch::likeEscape($term) . '%';
                    $outer->orWhere('name', 'like', $like)
                        ->orWhere('sku', 'like', $like)
                        ->orWhere('barcode', 'like', $like)
                        ->orWhereHas('variants', fn ($v) => $v->where('name', 'like', $like)
                            ->orWhere('sku', 'like', $like)
                            ->orWhere('attributes', 'like', $like));
                }
            });
        }
        $products = $query->limit(1000)->get()
            ->map(fn ($p) => ['p' => $p, 'score' => ProductSearch::score($p, $q)])
            ->filter(fn ($x) => $x['score'] > 0)
            ->sortBy([['score', 'desc'], fn ($a, $b) => strcasecmp($a['p']->name, $b['p']->name)])
            ->take(200)->map(fn ($x) => $x['p'])->values();

        $row = fn ($p) => [
            'id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'barcode' => $p->barcode,
            'price' => $p->current_price, 'cost_price' => (float) ($p->cost_price ?? 0),
            'stock' => $p->effectiveStock(),
            'stock_status' => $p->stockStatus(),
            'family' => ProductFamily::baseName($p->name),
            'label' => ProductFamily::variationLabel($p->name),
            'unit' => $p->unit,
            'image' => $p->images ? (str_starts_with($p->images[0], 'http') ? $p->images[0] : Storage::url($p->images[0])) : null,
            'variants' => $p->variants->map(fn ($v) => [
                'id' => $v->id, 'name' => $v->name, 'sku' => $v->sku,
                'price' => $v->price ?? $p->current_price,
                'stock' => $p->stockForVariant($v),
                'stock_status' => $p->variantStockStatus($v),
            ])->values(),
        ];

        if ($request->boolean('grouped')) {
            $families = collect(ProductFamily::group($products))->map(fn ($f) => [
                'family' => $f['name'],
                'variation_count' => $f['variation_count'],
                'total_stock' => $f['total_stock'],
                'in_stock_count' => $f['in_stock_count'],
                'price_min' => $f['price_min'], 'price_max' => $f['price_max'],
                // Keep search ranking inside the family (exact SKU first).
                'variations' => $f['products']->sortBy(fn ($p) => $products->search(fn ($x) => $x->id === $p->id))->map($row)->values(),
            ]);
            // Families containing the best match first.
            $families = $families->sortBy(fn ($f) => collect($f['variations'])
                ->map(fn ($v) => $products->search(fn ($x) => $x->id === $v['id']))->min())->values();
            return response()->json($families);
        }
        return response()->json($products->take(50)->map($row)->values());
    }

    // ── Import Page ───────────────────────────────────────────
    public function importPage()
    {
        return view('products.import');
    }

    // ── Download CSV Template ─────────────────────────────────
    public function downloadTemplate()
    {
        $headers = ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="products-import-template.csv"'];
        $callback = function () {
            $h = fopen('php://output', 'w');
            // Headers
            fputcsv($h, ['name','sku','barcode','category','brand','price','cost_price','sale_price','stock','low_stock_alert','unit','description','is_active']);
            // Sample rows
            fputcsv($h, ['White Punjabi XL','SKU-001','','Punjabi','Eltiz',850,500,799,50,10,'pcs','Premium white punjabi size XL','1']);
            fputcsv($h, ['Black Punjabi M', 'SKU-002','','Punjabi','Eltiz',750,450,'',30,5,'pcs','','1']);
            fclose($h);
        };
        return response()->stream($callback, 200, $headers);
    }

    // ── Process CSV Import ────────────────────────────────────
    public function importCsv(Request $request)
    {
        $request->validate([
            'csv_file' => 'required|file|mimes:csv,txt|max:5120',
        ]);

        $bizId  = auth()->user()->business_id;
        $file   = $request->file('csv_file');
        $handle = fopen($file->getRealPath(), 'r');

        // Read headers from first row
        $headers = fgetcsv($handle);
        if (!$headers) {
            return back()->with('error', 'Could not read CSV file.');
        }
        $headers = array_map('trim', $headers);

        $imported = 0;
        $skipped  = 0;
        $errors   = [];
        $row      = 1;

        // Category & Brand cache to avoid repeated DB hits
        $catCache   = [];
        $brandCache = [];

        while (($data = fgetcsv($handle)) !== false) {
            $row++;
            if (count($data) < 2) continue;

            // Map columns by header name
            $col = [];
            foreach ($headers as $i => $h) {
                $col[strtolower(trim($h))] = trim($data[$i] ?? '');
            }

            $name = $col['name'] ?? '';
            if (!$name) {
                $errors[] = "Row {$row}: Name is required — skipped.";
                $skipped++;
                continue;
            }

            $price = (float) ($col['price'] ?? 0);
            if ($price <= 0) {
                $errors[] = "Row {$row}: '{$name}' — Price must be > 0, skipped.";
                $skipped++;
                continue;
            }

            // Resolve Category (create if not exists)
            $categoryId = null;
            if (!empty($col['category'])) {
                $catName = $col['category'];
                if (!isset($catCache[$catName])) {
                    $cat = Category::firstOrCreate(
                        ['business_id' => $bizId, 'name' => $catName],
                        ['slug' => Str::slug($catName) . '-' . $bizId]
                    );
                    $catCache[$catName] = $cat->id;
                }
                $categoryId = $catCache[$catName];
            }

            // Resolve Brand (create if not exists)
            $brandId = null;
            if (!empty($col['brand'])) {
                $brandName = $col['brand'];
                if (!isset($brandCache[$brandName])) {
                    $brand = Brand::firstOrCreate(
                        ['business_id' => $bizId, 'name' => $brandName],
                        ['slug' => Str::slug($brandName) . '-' . $bizId]
                    );
                    $brandCache[$brandName] = $brand->id;
                }
                $brandId = $brandCache[$brandName];
            }

            // Skip duplicate SKU if provided
            $sku = $col['sku'] ?? '';
            if ($sku && Product::where('business_id', $bizId)->where('sku', $sku)->exists()) {
                $errors[] = "Row {$row}: '{$name}' — SKU '{$sku}' already exists, skipped.";
                $skipped++;
                continue;
            }

            try {
                Product::create([
                    'business_id'     => $bizId,
                    'category_id'     => $categoryId,
                    'brand_id'        => $brandId,
                    'name'            => $name,
                    'slug'            => $this->uniqueSlug($name, $bizId),
                    'sku'             => $sku ?: 'SKU-' . strtoupper(Str::random(6)),
                    'barcode'         => $col['barcode'] ?: null,
                    'price'           => $price,
                    'cost_price'      => (float) ($col['cost_price'] ?? 0),
                    'sale_price'      => !empty($col['sale_price']) ? (float)$col['sale_price'] : null,
                    'stock'           => (int)   ($col['stock'] ?? 0),
                    'low_stock_alert' => (int)   ($col['low_stock_alert'] ?? 5),
                    'unit'            => $col['unit'] ?: 'pcs',
                    'description'     => $col['description'] ?? null,
                    'type'            => 'simple',
                    'is_active'       => ($col['is_active'] ?? '1') !== '0',
                    'track_stock'     => true,
                    'images'          => [],
                ]);
                $imported++;
            } catch (\Exception $e) {
                $errors[] = "Row {$row}: '{$name}' — Import failed: " . $e->getMessage();
                $skipped++;
            }
        }

        fclose($handle);

        $msg = "Import complete: {$imported} products imported, {$skipped} skipped.";
        return redirect()->route('products.import')
            ->with('import_success', $msg)
            ->with('import_errors', $errors)
            ->with('import_count', $imported);
    }

    // =============================================
    private function authorizeProduct(Product $product): void
    {
        abort_if($product->business_id !== auth()->user()->business_id, 403);
    }

    private function uniqueSlug(string $name, int $bizId): string
    {
        $slug = Str::slug($name);
        $count = Product::where('business_id', $bizId)->where('slug', 'like', "{$slug}%")->count();
        return $count > 0 ? "{$slug}-{$count}" : $slug;
    }
}
