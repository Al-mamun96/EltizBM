<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only. Variant-level stock is OPT-IN per product
 * (products.track_variant_stock, default false) so existing catalogues keep
 * using product-level stock exactly as before. Nothing is auto-enabled and
 * no existing stock value is rewritten by this migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('track_variant_stock')->default(false)->after('track_stock');
        });

        Schema::table('facebook_inbox_events', function (Blueprint $table) {
            // Hash of the sender PSID/commenter id so conversation history can
            // be looked up without decrypting every payload. Never the raw id.
            $table->string('sender_hash', 64)->nullable()->after('page_id');
            $table->foreignId('order_id')->nullable()->after('status')->constrained()->nullOnDelete();
            $table->index(['business_id', 'page_id', 'sender_hash', 'id'], 'fb_events_sender_idx');
        });

        Schema::table('facebook_replies', function (Blueprint $table) {
            // Comment replies can be two-step: private DM (details) + short
            // public confirmation. The primary columns keep the first send;
            // secondary_* records the confirmation comment.
            $table->string('delivery_mode', 24)->nullable()->after('source');
            $table->string('secondary_status', 24)->nullable()->after('provider_id');
            $table->string('secondary_provider_id', 255)->nullable()->after('secondary_status');
            $table->longText('secondary_text')->nullable()->after('text');
        });
    }

    public function down(): void
    {
        Schema::table('facebook_replies', function (Blueprint $table) {
            $table->dropColumn(['delivery_mode', 'secondary_status', 'secondary_provider_id', 'secondary_text']);
        });

        Schema::table('facebook_inbox_events', function (Blueprint $table) {
            $table->dropIndex('fb_events_sender_idx');
            $table->dropConstrainedForeignId('order_id');
            $table->dropColumn('sender_hash');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('track_variant_stock');
        });
    }
};
