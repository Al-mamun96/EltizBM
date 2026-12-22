<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only: adds a nullable external reference (e.g. courier consignment
 * id) so historical order imports can skip duplicates instead of creating
 * them. No existing row is changed or removed. The unique index allows any
 * number of NULLs, so existing orders are unaffected.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('orders', 'external_reference')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->string('external_reference', 191)->nullable()->after('order_number');
                $table->unique(['business_id', 'external_reference'], 'orders_business_external_ref_unique');
            });
        }
    }

    public function down(): void
    {
        // Intentionally non-destructive: dropping the column would delete
        // import references. Rollback leaves the additive column in place.
    }
};
