<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Um registro por origem (Payment ou pedido de marketplace) que já entrou no agregado diário de recebíveis (docs/plano-modulo-financeiro.md §6.2).
     * Garante idempotência (webhook repetido, retry de job) e guarda o valor exato para o estorno.
     */
    public function up(): void
    {
        Schema::create('finance_payment_postings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            // Origem do lançamento: `payment:{id}`, `order:{id}:mkt` (marketplace) ou `order:{id}:cod` (cobrado na entrega).
            $table->string('ref', 40);
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->foreignId('entry_id')->constrained('finance_entries')->cascadeOnDelete();
            $table->decimal('gross', 15, 2);
            $table->decimal('fee', 15, 2)->default(0);
            $table->dateTime('reversed_at')->nullable();
            $table->foreignId('refund_entry_id')->nullable()->constrained('finance_entries')->nullOnDelete();
            $table->timestamps();

            $table->unique('ref');
            $table->index('payment_id');
            $table->index('order_id');
            $table->index(['entry_id', 'reversed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_payment_postings');
    }
};
