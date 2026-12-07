<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->string('name');
            $table->string('document', 20)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'name']);
        });

        Schema::create('stock_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->string('name');
            $table->string('kind')->default('ingredient'); // ingredient|packaging|cleaning|disposable|other
            $table->string('unit'); // un|g|ml
            $table->string('purchase_unit_name')->nullable();
            $table->decimal('purchase_unit_factor', 14, 3)->nullable();
            $table->string('barcode')->nullable();
            $table->unsignedBigInteger('default_supplier_id')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'name']);
            $table->foreign('default_supplier_id')->references('id')->on('suppliers')->nullOnDelete();
        });

        Schema::create('branch_stock_item', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('stock_item_id');
            $table->decimal('quantity', 14, 3)->default(0); // pode ser negativo
            $table->decimal('min_quantity', 14, 3)->nullable();
            $table->decimal('par_quantity', 14, 3)->nullable();
            $table->decimal('avg_cost', 15, 6)->nullable();
            $table->string('location')->nullable();
            $table->boolean('pause_products_when_empty')->default(false);
            $table->timestamp('last_counted_at')->nullable();
            $table->timestamps();

            $table->unique(['branch_id', 'stock_item_id']);
            $table->index(['branch_id', 'stock_item_id']);
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
            $table->foreign('stock_item_id')->references('id')->on('stock_items')->cascadeOnDelete();
        });

        Schema::create('stock_item_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('stock_item_id');
            $table->string('type'); // sale|sale_restore|purchase|purchase_reversal|count|loss|loss_reversal|adjust|transfer_in|transfer_out
            $table->decimal('quantity', 14, 3); // com sinal
            $table->decimal('quantity_after', 14, 3)->nullable(); // nulo em venda
            $table->decimal('unit_cost', 15, 6)->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('stock_entry_id')->nullable();
            $table->unsignedBigInteger('stock_count_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('reason')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'branch_id', 'stock_item_id', 'created_at'], 'stock_movements_lookup_idx');
            $table->index(['order_id', 'type']);
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
            $table->foreign('stock_item_id')->references('id')->on('stock_items')->cascadeOnDelete();
        });

        Schema::create('recipe_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_option_id')->nullable();
            $table->unsignedBigInteger('stock_item_id');
            $table->decimal('quantity', 14, 3);
            $table->string('context')->default('always'); // always|to_go|dine_in
            $table->timestamps();

            $table->foreign('stock_item_id')->references('id')->on('stock_items')->cascadeOnDelete();
        });

        Schema::create('order_supply_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('stock_item_id');
            $table->decimal('quantity', 14, 3);
            $table->string('context')->default('always'); // always|to_go|dine_in
            $table->timestamps();

            $table->foreign('stock_item_id')->references('id')->on('stock_items')->cascadeOnDelete();
        });

        Schema::create('order_supply_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('order_item_id')->nullable(); // nulo = regra por pedido
            $table->unsignedBigInteger('stock_item_id');
            $table->decimal('quantity_per_unit', 14, 3);
            $table->decimal('units', 14, 3);
            $table->string('supply_signature')->nullable();
            $table->timestamps();

            $table->index(['order_id']);
            $table->index(['order_id', 'stock_item_id']);
            // sem cascade em order_item_id: reconciliação precisa enxergar item removido
            $table->foreign('stock_item_id')->references('id')->on('stock_items')->cascadeOnDelete();
        });

        Schema::create('stock_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->string('reference_number')->nullable();
            $table->string('access_key', 50)->nullable();
            $table->date('entry_date')->nullable();
            $table->decimal('total', 15, 2)->nullable();
            $table->string('status')->default('draft'); // draft|posted|reversed
            $table->string('source')->default('manual'); // manual|xml|focus
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'access_key']);
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
        });

        Schema::create('stock_entry_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('stock_entry_id');
            $table->unsignedBigInteger('stock_item_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('purchase_unit_name')->nullable();
            $table->decimal('purchase_unit_factor', 14, 3)->default(1);
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_cost', 15, 6)->nullable();
            $table->timestamps();

            $table->foreign('stock_entry_id')->references('id')->on('stock_entries')->cascadeOnDelete();
        });

        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('branch_id');
            $table->string('scope')->nullable();
            $table->boolean('blind')->default(false);
            $table->string('status')->default('open'); // open|closed
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamps();

            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
        });

        Schema::create('stock_count_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stock_count_id');
            $table->unsignedBigInteger('stock_item_id');
            $table->decimal('expected', 14, 3)->nullable();
            $table->decimal('counted', 14, 3)->nullable();
            $table->timestamp('counted_at')->nullable();
            $table->timestamps();

            $table->foreign('stock_count_id')->references('id')->on('stock_counts')->cascadeOnDelete();
            $table->foreign('stock_item_id')->references('id')->on('stock_items')->cascadeOnDelete();
            $table->unique(['stock_count_id', 'stock_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_count_lines');
        Schema::dropIfExists('stock_counts');
        Schema::dropIfExists('stock_entry_lines');
        Schema::dropIfExists('stock_entries');
        Schema::dropIfExists('order_supply_lines');
        Schema::dropIfExists('order_supply_rules');
        Schema::dropIfExists('recipe_lines');
        Schema::dropIfExists('stock_item_movements');
        Schema::dropIfExists('branch_stock_item');
        Schema::dropIfExists('stock_items');
        Schema::dropIfExists('suppliers');
    }
};
