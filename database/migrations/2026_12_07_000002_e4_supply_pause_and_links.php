<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * E4: pausa por insumo, vínculo fornecedor→item e vínculo avulso de marketplace.
 *
 * supply_blocked_at: branch_product pausado pelo estoque de insumo (distinto de paused_at que é manual).
 * stock_item_supplier: lembra "código do fornecedor → item de estoque (ou produto)" para pré-preencher XML.
 * marketplace_item_links: "canal + nome externo → item de estoque" para itens avulsos de marketplace.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Colunas para rastreamento do XML na linha de entrada.
        Schema::table('stock_entry_lines', function (Blueprint $table) {
            $table->string('supplier_code', 60)->nullable()->after('product_id');
            $table->string('supplier_name', 255)->nullable()->after('supplier_code');
        });

        // Coluna de pausa automática por insumo no pivot de produto+filial.
        Schema::table('branch_product', function (Blueprint $table) {
            $table->timestamp('supply_blocked_at')->nullable()->after('paused_at');
        });

        // Vínculo código-do-fornecedor → item de estoque (ou produto de revenda).
        Schema::create('stock_item_suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('supplier_id');
            $table->string('supplier_code', 60); // cProd do fornecedor
            $table->string('supplier_name', 255)->nullable(); // xProd do fornecedor
            $table->unsignedBigInteger('stock_item_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable(); // produto de revenda
            $table->timestamps();

            $table->unique(['supplier_id', 'supplier_code']);
            $table->foreign('supplier_id')->references('id')->on('suppliers')->cascadeOnDelete();
            $table->foreign('stock_item_id')->references('id')->on('stock_items')->nullOnDelete();
            $table->foreign('product_id')->references('id')->on('products')->nullOnDelete();
        });

        // Vínculo avulso de marketplace → item de estoque.
        Schema::create('marketplace_item_links', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->string('channel', 30); // ifood|food99|keeta
            $table->string('external_name', 255); // nome como vem do marketplace
            $table->unsignedBigInteger('stock_item_id');
            $table->decimal('quantity_per_unit', 14, 3)->default(1); // quantidade de insumo por unidade vendida
            $table->timestamps();

            $table->unique(['company_id', 'channel', 'external_name']);
            $table->foreign('stock_item_id')->references('id')->on('stock_items')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_item_links');
        Schema::dropIfExists('stock_item_suppliers');

        Schema::table('branch_product', function (Blueprint $table) {
            $table->dropColumn('supply_blocked_at');
        });

        Schema::table('stock_entry_lines', function (Blueprint $table) {
            $table->dropColumn(['supplier_code', 'supplier_name']);
        });
    }
};
