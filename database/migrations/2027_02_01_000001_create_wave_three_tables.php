<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Onda 3: entregas próprias (N3 fase 1), avaliações (N5), app do gestor (N8),
 * Veddi IA (N4 frente 1) e NCM/CEST do Cosmos para a sugestão fiscal (M-Fiscal-2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('delivery_module_enabled')->default(false);
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->string('google_review_url', 500)->nullable();
            $table->boolean('reviews_enabled')->default(true);
        });

        Schema::table('gtin_lookups', function (Blueprint $table) {
            $table->string('ncm', 8)->nullable();
            $table->string('cest', 7)->nullable();
        });

        Schema::create('delivery_drivers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            // Sem usuário: motoboy avulso, concluído pelo despacho.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('phone');
            $table->string('vehicle_type');
            $table->string('payout_model');
            $table->unsignedBigInteger('payout_fixed_cents')->default(0);
            $table->unsignedBigInteger('payout_per_delivery_cents')->default(0);
            $table->unsignedBigInteger('payout_per_km_cents')->default(0);
            $table->boolean('active')->default(true);
            $table->string('status')->default('available');
            $table->decimal('last_lat', 10, 7)->nullable();
            $table->decimal('last_lng', 10, 7)->nullable();
            $table->dateTime('last_location_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'branch_id']);
            $table->unique(['company_id', 'user_id']);
        });

        Schema::create('delivery_driver_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            $table->foreignId('driver_id');
            $table->dateTime('period_start');
            $table->dateTime('period_end');
            $table->unsignedInteger('runs_count');
            $table->unsignedInteger('deliveries_count');
            $table->unsignedBigInteger('gross_cents');
            $table->unsignedBigInteger('advances_cents');
            $table->unsignedBigInteger('net_cents');
            $table->string('status');
            $table->dateTime('paid_at')->nullable();
            $table->foreignId('finance_entry_id')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'branch_id']);
            $table->index(['company_id', 'driver_id']);
        });

        Schema::create('delivery_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            $table->foreignId('driver_id');
            $table->string('status');
            $table->dateTime('dispatched_at');
            $table->dateTime('completed_at')->nullable();
            $table->decimal('total_distance_km', 10, 3)->default(0);
            $table->unsignedBigInteger('driver_fee_cents')->default(0);
            $table->foreignId('settlement_id')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'branch_id']);
            $table->index(['company_id', 'driver_id', 'status']);
        });

        Schema::create('delivery_run_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('delivery_run_id')->constrained()->cascadeOnDelete();
            // Um pedido pode voltar à fila depois de um problema e sair em outra rota.
            $table->foreignId('order_id');
            $table->unsignedSmallInteger('sequence');
            $table->string('status');
            $table->dateTime('arrived_at')->nullable();
            $table->dateTime('delivered_at')->nullable();
            $table->text('failure_reason')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->string('proof_photo_path')->nullable();
            $table->string('confirmation_code', 8)->nullable();
            $table->unsignedBigInteger('driver_fee_cents')->default(0);
            $table->timestamps();

            $table->index(['company_id', 'delivery_run_id']);
            $table->index(['company_id', 'order_id']);
            $table->unique(['delivery_run_id', 'order_id']);
        });

        Schema::create('order_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            $table->foreignId('order_id')->unique();
            $table->foreignId('customer_id')->nullable();
            $table->foreignId('driver_id')->nullable();
            $table->unsignedTinyInteger('rating');
            $table->unsignedTinyInteger('delivery_rating')->nullable();
            $table->text('comment')->nullable();
            $table->json('tags')->nullable();
            $table->string('channel', 20);
            $table->dateTime('google_redirect_clicked_at')->nullable();
            $table->text('manager_reply')->nullable();
            $table->foreignId('replied_by')->nullable();
            $table->dateTime('replied_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'branch_id', 'created_at']);
        });

        Schema::create('order_review_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_review_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id');
            $table->unsignedTinyInteger('rating');
            $table->timestamps();

            $table->index(['company_id', 'product_id']);
            $table->unique(['order_review_id', 'product_id']);
        });

        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('endpoint_hash', 64)->unique();
            $table->text('endpoint');
            $table->text('public_key');
            $table->text('auth_token');
            $table->string('device_label', 120);
            $table->dateTime('last_used_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'user_id']);
        });

        Schema::create('manager_alert_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable();
            $table->unsignedSmallInteger('order_waiting_minutes')->default(5);
            $table->unsignedBigInteger('cash_discrepancy_cents')->default(1000);
            $table->boolean('critical_stock_enabled')->default(true);
            $table->boolean('fiscal_rejected_enabled')->default(true);
            $table->unsignedTinyInteger('sales_drop_pct')->default(30);
            $table->time('quiet_hours_start')->nullable();
            $table->time('quiet_hours_end')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'branch_id']);
            $table->unique(['company_id', 'user_id']);
        });

        Schema::create('manager_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable();
            $table->string('alert_key', 60);
            $table->string('window', 20);
            $table->string('title');
            $table->string('url', 500);
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'user_id', 'created_at']);
            $table->unique(['company_id', 'user_id', 'alert_key', 'window'], 'manager_alert_dedupe');
        });

        Schema::create('ai_usage_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('feature', 30);
            // Só o resumo diário preenche: um resumo por empresa e dia.
            $table->date('digest_date')->nullable();
            $table->string('model', 80);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedBigInteger('cost_usd_micros')->default(0);
            $table->json('tools_called')->nullable();
            $table->unsignedInteger('latency_ms')->default(0);
            $table->timestamps();

            $table->unique(['company_id', 'digest_date']);
            $table->index(['company_id', 'feature', 'created_at']);
            $table->index(['company_id', 'user_id']);
        });

        Schema::create('ai_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'user_id']);
        });

        Schema::create('ai_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ai_conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            $table->string('tool', 30);
            $table->string('role', 20);
            $table->text('content');
            $table->timestamps();

            $table->index(['company_id', 'ai_conversation_id']);
            $table->index(['company_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_messages');
        Schema::dropIfExists('ai_conversations');
        Schema::dropIfExists('ai_usage_logs');
        Schema::dropIfExists('manager_alerts');
        Schema::dropIfExists('manager_alert_preferences');
        Schema::dropIfExists('push_subscriptions');
        Schema::dropIfExists('order_review_items');
        Schema::dropIfExists('order_reviews');
        Schema::dropIfExists('delivery_run_stops');
        Schema::dropIfExists('delivery_runs');
        Schema::dropIfExists('delivery_driver_settlements');
        Schema::dropIfExists('delivery_drivers');

        Schema::table('gtin_lookups', function (Blueprint $table) {
            $table->dropColumn(['ncm', 'cest']);
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['google_review_url', 'reviews_enabled']);
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('delivery_module_enabled');
        });
    }
};
