<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
class Product extends Model {
    use HasFactory, SoftDeletes;
    protected $fillable = ['business_id','category_id','brand_id','name','slug','sku','barcode','description','price','cost_price','sale_price','stock','low_stock_alert','type','unit','weight','fabric_consumption','images','is_active','track_stock','track_variant_stock','woo_product_id','woo_synced_at'];
    protected $casts = ['images'=>'array','is_active'=>'boolean','track_stock'=>'boolean','track_variant_stock'=>'boolean','price'=>'decimal:2','cost_price'=>'decimal:2','sale_price'=>'decimal:2','woo_synced_at'=>'datetime'];
    public function business() { return $this->belongsTo(Business::class); }
    public function category() { return $this->belongsTo(Category::class); }
    public function brand() { return $this->belongsTo(Brand::class); }
    public function variants()        { return $this->hasMany(ProductVariant::class); }
    public function billOfMaterials() { return $this->hasMany(BillOfMaterial::class); }
    public function getCurrentPriceAttribute(): float { return $this->sale_price ?? $this->price; }
    public function isLowStock(): bool { return $this->effectiveStock() <= $this->low_stock_alert; }
    public function isOutOfStock(): bool { return $this->effectiveStock() <= 0; }

    /**
     * Variant stock is authoritative only when the owner opted in for this
     * product AND variants exist. Default (false) keeps the historical
     * product-level behaviour, so enabling the column changes nothing.
     */
    public function usesVariantStock(): bool
    {
        return (bool) $this->track_stock && (bool) $this->track_variant_stock
            && ($this->relationLoaded('variants') ? $this->variants->isNotEmpty() : $this->variants()->exists());
    }

    /** Authoritative sellable quantity: sum of variants when opted in. */
    public function effectiveStock(): int
    {
        if ($this->usesVariantStock()) {
            return (int) ($this->relationLoaded('variants')
                ? $this->variants->sum('stock')
                : $this->variants()->sum('stock'));
        }
        return (int) $this->stock;
    }

    /** Customer-safe availability bucket; never exposes an exact count. */
    public function stockStatus(?int $quantity = null): string
    {
        if (!$this->track_stock) return 'not_tracked';
        $qty = $quantity ?? $this->effectiveStock();
        if ($qty <= 0) return 'out_of_stock';
        return $qty <= max(1, (int) $this->low_stock_alert) ? 'low_stock' : 'in_stock';
    }

    public function variantStockStatus(ProductVariant $variant): string
    {
        if (!$this->track_stock) return 'not_tracked';
        if (!$this->usesVariantStock()) return $this->stockStatus();
        return $this->stockStatus((int) $variant->stock);
    }

    /** Stock to report for one variant (product stock unless opted in). */
    public function stockForVariant(ProductVariant $variant): int
    {
        return $this->usesVariantStock() ? (int) $variant->stock : (int) $this->stock;
    }
    public function scopeActive($q) { return $q->where('is_active', true); }
}
