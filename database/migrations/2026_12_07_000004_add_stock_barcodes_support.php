<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_items', function (Blueprint $table) {
            $table->index(['company_id', 'barcode'], 'stock_items_company_barcode_idx');
        });

        Schema::create('stock_item_barcodes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('stock_item_id');
            $table->string('barcode', 60);
            $table->string('unit_label', 60)->nullable();
            $table->decimal('factor_override', 14, 3)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'barcode'], 'stock_item_barcodes_company_barcode_unique');
            $table->foreign('stock_item_id')->references('id')->on('stock_items')->cascadeOnDelete();
        });

        Schema::table('stock_entry_lines', function (Blueprint $table) {
            $table->string('supplier_ean', 60)->nullable()->after('supplier_name');
        });
    }

    public function down(): void
    {
        Schema::table('stock_entry_lines', function (Blueprint $table) {
            $table->dropColumn('supplier_ean');
        });

        Schema::dropIfExists('stock_item_barcodes');

        Schema::table('stock_items', function (Blueprint $table) {
            $table->dropIndex('stock_items_company_barcode_idx');
        });
    }
};
