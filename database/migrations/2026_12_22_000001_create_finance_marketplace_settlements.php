<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Repasse real de marketplace por pedido (docs/plano-modulo-financeiro.md F7): o que o iFood/99Food/Keeta
     * cobrou de comissão de fato, comparado com a taxa prevista no recebível. A diferença vira ajuste com motivo.
     */
    public function up(): void
    {
        Schema::create('finance_marketplace_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 20);
            $table->string('ref', 64);
            $table->string('order_ref', 64);
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('source', 10)->default('csv');
            $table->decimal('gross', 15, 2)->default(0);
            $table->decimal('commission', 15, 2)->default(0);
            $table->decimal('net', 15, 2)->default(0);
            $table->decimal('expected_fee', 15, 2)->default(0);
            // commission - expected_fee: positivo = o marketplace cobrou mais do que o previsto.
            $table->decimal('difference', 15, 2)->default(0);
            // matched | adjusted | unmatched
            $table->string('status', 12);
            $table->string('reason', 255)->nullable();
            $table->foreignId('entry_id')->nullable()->constrained('finance_entries')->nullOnDelete();
            $table->foreignId('adjustment_entry_id')->nullable()->constrained('finance_entries')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'channel', 'ref']);
            $table->index(['company_id', 'status']);
            $table->index('order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_marketplace_settlements');
    }
};
