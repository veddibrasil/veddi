<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('station', 20);
            // paid (venda do PDV), production (pedido de fora aceito), tab (comanda), reprint (manual)
            $table->string('reason', 20);
            // Comanda incremental: só os itens novos daquela estação ([{item_id, qty}]).
            $table->json('items')->nullable();
            // Uma via por evento: o mesmo aceite/venda/envio nunca gera duas linhas.
            $table->string('dedupe_key', 120)->nullable()->unique();
            // pending -> printing -> printed; falha volta a pending até virar failed; velha vira expired
            $table->string('status', 20)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            // Aba do navegador que pegou a via (id aleatório guardado no computador).
            $table->string('claimed_by', 64)->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('printed_at')->nullable();
            $table->string('printer_label', 160)->nullable();
            $table->string('last_error', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['branch_id', 'status', 'created_at']);
            $table->index(['order_id', 'station']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_jobs');
    }
};
