<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Computadores (abas com o agente de impressão) vistos por filial: o que cada um atende,
        // quais impressoras tem instaladas e se o QZ Tray responde. Atualizado a cada consulta da fila.
        Schema::create('print_agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            // Id aleatório do navegador (localStorage), o mesmo gravado em print_jobs.claimed_by.
            $table->string('agent_id', 64);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // pdv, comandas, fila (Minha fila da cozinha/bar)
            $table->string('page', 30)->nullable();
            // Estações que este computador aceita imprimir nesta filial (depois de "Este computador").
            $table->json('stations')->nullable();
            // Impressoras instaladas no computador, como o QZ Tray lista.
            $table->json('printers')->nullable();
            $table->boolean('qz_connected')->nullable();
            $table->string('user_agent', 160)->nullable();
            $table->timestamp('last_seen_at');
            $table->timestamps();

            $table->unique(['branch_id', 'agent_id']);
            $table->index(['company_id', 'last_seen_at']);
        });

        // Todo envio ao QZ Tray, de qualquer origem (fila, botão imprimir, nota fiscal, teste):
        // um papel a mais sempre tem uma linha aqui, com o computador que mandou.
        Schema::create('print_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('print_job_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            // queue, manual, fiscal_auto, fiscal_manual, closing, test
            $table->string('source', 20);
            $table->string('station', 20)->nullable();
            // Nome da impressora no Windows (USB) ou ip:porta (rede).
            $table->string('printer', 160)->nullable();
            // sent (QZ aceitou) ou failed
            $table->string('outcome', 10);
            $table->string('error', 300)->nullable();
            $table->string('agent_id', 64);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['branch_id', 'created_at']);
            $table->index(['order_id', 'station']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_logs');
        Schema::dropIfExists('print_agents');
    }
};
