<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sugestão de complemento no carrinho do chat (M-Chat-1).
 *
 * - branch_product_pairings: pares "quem leva X também leva Y" por filial, recalculados todo dia
 *   (ComputeBranchProductPairingsJob) a partir das vendas confirmadas dos últimos 30 dias.
 * - chat_upsell_events: telemetria (sugestão mostrada / aceita) para a taxa de aceite.
 * - order_items.added_via_upsell: item que entrou pelo "+ Adicionar" da sugestão (ticket incremental).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_product_pairings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('suggested_product_id')->constrained('products')->cascadeOnDelete();
            $table->unsignedInteger('co_occurrence_count');
            $table->decimal('confidence', 6, 4);
            $table->timestamp('computed_at');

            $table->unique(['branch_id', 'product_id', 'suggested_product_id'], 'bpp_branch_product_suggested_unique');
            $table->index(['company_id', 'branch_id']);
        });

        Schema::create('chat_upsell_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('session_hash', 64);
            $table->foreignId('suggested_product_id')->constrained('products')->cascadeOnDelete();
            $table->string('action', 10); // shown | accepted
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['company_id', 'session_hash', 'suggested_product_id', 'action'], 'cue_session_product_action_unique');
            $table->index(['company_id', 'branch_id', 'created_at']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->boolean('added_via_upsell')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('added_via_upsell');
        });

        Schema::dropIfExists('chat_upsell_events');
        Schema::dropIfExists('branch_product_pairings');
    }
};
