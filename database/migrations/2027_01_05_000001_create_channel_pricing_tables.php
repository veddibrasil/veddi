<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M-Card-2 (Onda 2): preço por canal e por horário. O preço final continua calculado só no
 * servidor, por App\Services\Catalog\ProductPriceResolver. branch_id nulo vale para todas as filiais.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_channel_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 20);
            // fixed: preço do canal | markup_pct: base + % | markup_fixed: base + R$
            $table->string('mode', 20)->default('fixed');
            $table->decimal('value', 10, 2);
            $table->string('round_to', 5)->default('none');
            $table->timestamps();

            $table->unique(['company_id', 'branch_id', 'product_id', 'channel'], 'product_channel_prices_unique');
            $table->index(['company_id', 'channel']);
        });

        Schema::create('channel_price_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('channel', 20);
            $table->decimal('markup_pct', 6, 2)->default(0);
            $table->string('round_to', 5)->default('0.90');
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'branch_id', 'channel'], 'channel_price_rules_unique');
        });

        Schema::create('price_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            // 0 = domingo ... 6 = sábado (Carbon::dayOfWeek)
            $table->json('days_of_week');
            $table->time('starts_at');
            $table->time('ends_at');
            // Vazio = todos os canais com preço do VEDDI (chat, whatsapp, pdv, totem).
            $table->json('channels')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['company_id', 'active']);
        });

        Schema::create('price_schedule_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('price_schedule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('promo_type', 20)->default('percent_off');
            $table->decimal('promo_value', 10, 2);
            $table->timestamps();

            $table->unique(['price_schedule_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_schedule_items');
        Schema::dropIfExists('price_schedules');
        Schema::dropIfExists('channel_price_rules');
        Schema::dropIfExists('product_channel_prices');
    }
};
