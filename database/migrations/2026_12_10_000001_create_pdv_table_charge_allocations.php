<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pdv_table_charge_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('charge_payment_id')->constrained('payments')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('allocated_payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->unsignedInteger('amount_cents');
            $table->boolean('issue_fiscal_note')->default(false);
            $table->string('fiscal_model', 20)->nullable();
            $table->timestamps();
            $table->unique(['charge_payment_id', 'order_id'], 'pdv_table_charge_order_unique');
            $table->unique('allocated_payment_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pdv_table_charge_allocations');
    }
};
