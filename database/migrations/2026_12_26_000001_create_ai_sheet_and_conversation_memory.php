<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_knowledge_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('source', 120)->default('import');
            $table->longText('payload');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['business_id', 'version']);
            $table->index(['business_id', 'active']);
        });

        Schema::create('ai_conversation_memories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('page_id', 64);
            $table->string('sender_hash', 64);
            $table->foreignId('event_id')->nullable()->constrained('facebook_inbox_events')->nullOnDelete();
            $table->string('direction', 16);
            $table->string('kind', 24)->nullable();
            $table->longText('text')->nullable();
            $table->string('intent', 48)->nullable();
            $table->string('matched_product', 255)->nullable();
            $table->decimal('match_score', 5, 4)->nullable();
            $table->longText('slots')->nullable();
            $table->string('outcome', 32)->nullable();
            $table->longText('human_correction')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'page_id', 'sender_hash', 'id'], 'ai_memory_sender_idx');
            $table->index(['business_id', 'outcome']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_conversation_memories');
        Schema::dropIfExists('ai_knowledge_sheets');
    }
};
