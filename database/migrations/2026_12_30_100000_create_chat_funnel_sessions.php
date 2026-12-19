<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_funnel_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('session_hash', 64)->unique();
            $table->timestamp('visited_at');
            foreach (['cart_added_at', 'checkout_started_at', 'order_created_at', 'paid_at', 'abandoned_notified_at', 'last_cart_at'] as $field) {
                $table->timestamp($field)->nullable();
            }
            $table->unsignedBigInteger('last_cart_total')->default(0);
            $table->unsignedInteger('last_cart_items_count')->default(0);
            $table->index(['company_id', 'visited_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_funnel_sessions');
    }
};
