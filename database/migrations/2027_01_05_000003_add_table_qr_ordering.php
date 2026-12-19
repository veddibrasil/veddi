<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pedido pelo QR Code da mesa (N2 da Onda 2): o cliente lê o QR, escolhe os itens no celular e o
 * pedido cai na comanda da mesa, sem o garçom digitar. O token do QR é secreto por mesa e pode
 * ser trocado (QR impresso antigo deixa de abrir).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurant_tables', function (Blueprint $table) {
            $table->string('qr_token', 40)->nullable()->unique()->after('active');
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('table_qr_enabled')->default(false);
            // none: entra direto | first: o garçom aprova o pedido que abre a comanda | always: aprova todos
            $table->string('table_qr_approval', 10)->default('first');
        });

        Schema::create('table_qr_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('restaurant_table_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            // [{product_id, qty, options, notes, name, summary}]: só intenção; o preço sai do servidor na aprovação.
            $table->json('items');
            $table->string('customer_name', 60)->nullable();
            // pending -> processing -> approved | failed; pending -> rejected
            $table->string('status', 12)->default('pending');
            $table->string('session_hash', 64);
            $table->string('failure_reason', 255)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'status']);
            $table->index(['restaurant_table_id', 'session_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('table_qr_requests');

        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['table_qr_enabled', 'table_qr_approval']);
        });

        Schema::table('restaurant_tables', function (Blueprint $table) {
            $table->dropUnique(['qr_token']);
            $table->dropColumn('qr_token');
        });
    }
};
