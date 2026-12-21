<?php

namespace App\Support;

use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Safe product deletion policy.
 *
 * - Stock on hand (>0 anywhere) blocks deletion entirely: the stock
 *   must be adjusted to zero first, otherwise inventory value vanishes.
 * - Any historical reference (orders, purchases, stock adjustments,
 *   production, BOM, Facebook mappings, Woo link, transactions via
 *   orders) means archive only: soft-delete + inactive, so history
 *   and reports keep working and the product leaves every list.
 * - No stock and no references: permanent delete is safe.
 */
class ProductDeletion
{
    /** Pure decision, unit-testable without a database. */
    public static function decide(int $stockOnHand, array $references): string
    {
        if ($stockOnHand > 0) {
            return 'blocked_stock';
        }
        foreach ($references as $count) {
            if ((int) $count > 0) {
                return 'archive';
            }
        }
        return 'delete';
    }

    /** Human-readable reasons for the references that exist. */
    public static function reasons(array $references): array
    {
        $labels = [
            'order_items' => 'order item(s)',
            'transactions' => 'transaction(s) via orders',
            'purchase_items' => 'purchase item(s)',
            'stock_adjustments' => 'stock adjustment(s)',
            'warehouse_rows' => 'warehouse stock row(s)',
            'production_logs' => 'production log(s)',
            'bill_of_materials' => 'bill-of-material row(s)',
            'facebook_mappings' => 'Facebook product mapping(s)',
            'woo_linked' => 'linked WooCommerce product (website copy remains; a Woo pull could re-import it)',
        ];
        $out = [];
        foreach ($references as $key => $count) {
            if ((int) $count > 0 && isset($labels[$key])) {
                $out[] = $key === 'woo_linked' ? $labels[$key] : ((int) $count) . ' ' . $labels[$key];
            }
        }
        return $out;
    }

    /** Full assessment for one product: stock, references, decision. */
    public static function assess(Product $product): array
    {
        $variantIds = $product->variants()->pluck('id')->all();

        $warehouseQty = 0;
        $warehouseRows = 0;
        if (Schema::hasTable('warehouse_stocks')) {
            $q = DB::table('warehouse_stocks')->where('product_id', $product->id);
            $warehouseRows = (clone $q)->count();
            $warehouseQty = (int) (clone $q)->sum('quantity');
        }

        $stockOnHand = max(
            (int) $product->stock,
            (int) $product->variants()->sum('stock'),
            $warehouseQty
        );

        $countRef = function (string $table) use ($product): int {
            if (!Schema::hasTable($table)) {
                return 0;
            }
            return DB::table($table)->where('product_id', $product->id)->count();
        };

        $countWithVariants = function (string $table) use ($product, $variantIds): int {
            if (!Schema::hasTable($table)) {
                return 0;
            }
            return DB::table($table)
                ->where(function ($q) use ($product, $variantIds) {
                    $q->where('product_id', $product->id);
                    if ($variantIds) {
                        $q->orWhereIn('variant_id', $variantIds);
                    }
                })
                ->count();
        };

        $transactions = 0;
        if (Schema::hasTable('transactions') && Schema::hasTable('order_items')) {
            $transactions = DB::table('transactions')
                ->join('order_items', 'order_items.order_id', '=', 'transactions.order_id')
                ->where('order_items.product_id', $product->id)
                ->distinct()
                ->count('transactions.id');
        }

        $references = [
            'order_items' => $countWithVariants('order_items'),
            'transactions' => $transactions,
            'purchase_items' => $countWithVariants('purchase_order_items'),
            'stock_adjustments' => $countWithVariants('stock_adjustments'),
            'warehouse_rows' => $warehouseRows,
            'production_logs' => $countRef('production_logs'),
            'bill_of_materials' => $countRef('bill_of_materials'),
            'facebook_mappings' => $countRef('facebook_product_mappings'),
            'woo_linked' => $product->woo_product_id ? 1 : 0,
        ];

        return [
            'stock_on_hand' => $stockOnHand,
            'references' => $references,
            'reasons' => self::reasons($references),
            'decision' => self::decide($stockOnHand, $references),
        ];
    }
}
