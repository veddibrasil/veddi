<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gtin_lookups', function (Blueprint $table) {
            $table->id();
            $table->string('gtin', 20)->unique();
            $table->string('name', 200);
            $table->string('brand', 120)->nullable();
            $table->string('unit', 10)->nullable(); // un|g|ml
            $table->decimal('quantity_value', 14, 3)->nullable();
            $table->string('purchase_unit_name', 60)->nullable();
            $table->string('source', 30); // openfoodfacts|cosmos
            $table->timestamp('fetched_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gtin_lookups');
    }
};
