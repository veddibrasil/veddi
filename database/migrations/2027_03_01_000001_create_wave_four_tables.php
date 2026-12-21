<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Onda 4: entrega terceirizada (N3 fase 2), importar cardápio IA (M-Card-3),
 * saúde/churn, trial 14d por módulo e central de novidades (M-Plat-1/2/3),
 * loja pública SEO (M-Chat-6), mapa do salão, rateio de gorjeta e Pix NFC (M-PDV-1/2/3),
 * lotes FEFO, cotações com fornecedores (M-Est-1/2), reservas/fila (N6),
 * escalas/check-in (N7) e Open Finance (M-Fin-2).
 */
return new class extends Migration
{
    public function up(): void
    {
        // M-Chat-6: visibilidade da página pública da loja (SEO).
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('public_store_enabled')->default(true);
        });

        // M-Plat-2: trial 14 dias por módulo na filial.
        Schema::table('branch_modules', function (Blueprint $table) {
            $table->dateTime('trial_ends_at')->nullable();
            $table->dateTime('trial_converted_at')->nullable();
            $table->dateTime('trial_notice_sent_at')->nullable();
        });

        // M-PDV-1: posição e atributos das mesas no mapa do salão.
        Schema::table('restaurant_tables', function (Blueprint $table) {
            $table->string('zone', 60)->nullable();
            $table->unsignedTinyInteger('capacity')->default(4);
            $table->smallInteger('pos_x')->nullable();
            $table->smallInteger('pos_y')->nullable();
            $table->string('shape', 16)->default('square');
        });

        // M-PDV-3: Pix por aproximação (NFC) na maquininha.
        Schema::table('payment_terminals', function (Blueprint $table) {
            $table->boolean('pix_nfc_enabled')->default(false);
        });

        // M-Est-1: validade e lote FEFO em insumos perecíveis.
        Schema::table('stock_items', function (Blueprint $table) {
            $table->boolean('track_expiration')->default(false);
            $table->unsignedSmallInteger('expiration_alert_days')->default(7);
        });

        Schema::table('stock_entry_lines', function (Blueprint $table) {
            $table->string('lot_code', 64)->nullable();
            $table->date('expires_at')->nullable();
        });

        Schema::create('stock_item_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            $table->foreignId('stock_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_entry_line_id')->nullable();
            $table->string('lot_code', 64);
            $table->date('expires_at');
            $table->decimal('initial_quantity', 12, 3);
            $table->decimal('remaining_quantity', 12, 3);
            $table->decimal('unit_cost', 14, 4)->default(0);
            $table->string('status', 20)->default('open');
            $table->timestamps();

            $table->index(['branch_id', 'stock_item_id', 'status', 'expires_at'], 'stock_lots_fefo_idx');
            $table->index(['company_id', 'expires_at']);
        });

        Schema::table('stock_item_movements', function (Blueprint $table) {
            $table->foreignId('stock_item_lot_id')->nullable();
            $table->index(['order_id', 'stock_item_lot_id']);
        });

        // M-Plat-1: snapshots diários de saúde/churn das empresas.
        Schema::create('company_health_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->date('snapshot_date');
            $table->unsignedTinyInteger('score');
            $table->string('risk_level', 20);
            $table->unsignedInteger('orders_last_7d')->default(0);
            $table->unsignedInteger('orders_prev_7d')->default(0);
            $table->decimal('volume_delta_pct', 7, 2)->nullable();
            $table->dateTime('last_order_at')->nullable();
            $table->unsignedSmallInteger('days_since_last_order')->nullable();
            $table->json('unused_paid_modules')->nullable();
            $table->unsignedInteger('open_fiscal_errors')->default(0);
            $table->unsignedSmallInteger('overdue_days')->default(0);
            $table->json('signals')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'snapshot_date']);
            $table->index(['snapshot_date', 'risk_level']);
        });

        // M-Plat-2: histórico anti-abuso (1 trial por empresa × módulo).
        Schema::create('company_module_trials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable();
            $table->string('module', 30);
            $table->dateTime('started_at');
            $table->dateTime('ends_at');
            $table->string('outcome', 20)->default('active');
            $table->dateTime('converted_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'module']);
            $table->index(['outcome', 'ends_at']);
        });

        // M-Plat-3: central de novidades dentro do painel.
        Schema::create('platform_announcements', function (Blueprint $table) {
            $table->id();
            $table->string('title', 160);
            $table->string('slug', 180)->unique();
            $table->string('summary', 300);
            $table->text('body_markdown');
            $table->string('category', 20)->default('feature');
            $table->string('help_url', 500)->nullable();
            $table->json('target_roles')->nullable();
            $table->json('target_modules')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->timestamps();

            $table->index('published_at');
        });

        Schema::create('platform_announcement_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcement_id')->constrained('platform_announcements')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->dateTime('read_at');

            $table->unique(['announcement_id', 'user_id']);
        });

        // M-PDV-2: rateio de taxa de serviço / gorjeta por turno e pessoa.
        Schema::create('service_charge_payout_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            $table->string('distribution_mode', 30)->default('by_attendant');
            $table->json('role_weights')->nullable();
            $table->decimal('house_retention_pct', 5, 2)->default(0);
            $table->timestamps();

            $table->unique(['company_id', 'branch_id']);
        });

        Schema::create('service_charge_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            $table->dateTime('period_start');
            $table->dateTime('period_end');
            $table->foreignId('pdv_cash_session_id')->nullable();
            $table->unsignedBigInteger('total_collected_cents');
            $table->unsignedBigInteger('house_retained_cents');
            $table->unsignedBigInteger('distributed_cents');
            $table->string('status', 20)->default('draft');
            $table->foreignId('closed_by')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'branch_id', 'period_start'], 'sc_settlements_branch_period_idx');
        });

        Schema::create('service_charge_settlement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('settlement_id')->constrained('service_charge_settlements')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable();
            $table->string('role', 40);
            $table->unsignedInteger('orders_count')->default(0);
            $table->decimal('weight', 8, 2)->default(1);
            $table->unsignedBigInteger('amount_cents');
            $table->bigInteger('adjusted_cents')->default(0);
            $table->string('adjustment_reason', 255)->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->foreignId('finance_entry_id')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'settlement_id']);
        });

        // N6: reservas e fila de espera.
        Schema::create('branch_reservation_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            $table->boolean('reservations_enabled')->default(false);
            $table->boolean('waitlist_enabled')->default(false);
            $table->unsignedTinyInteger('max_party_size')->default(12);
            $table->unsignedSmallInteger('slot_interval_minutes')->default(30);
            $table->unsignedSmallInteger('max_covers_per_slot')->default(40);
            $table->unsignedSmallInteger('hold_minutes')->default(15);
            $table->unsignedSmallInteger('advance_days_limit')->default(30);
            $table->boolean('auto_confirm')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'branch_id']);
        });

        Schema::create('table_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            $table->foreignId('customer_id')->nullable();
            $table->foreignId('restaurant_table_id')->nullable();
            $table->string('code', 12)->unique();
            $table->string('guest_name', 120);
            $table->string('guest_phone', 30);
            $table->unsignedTinyInteger('party_size');
            $table->dateTime('reserved_for');
            $table->string('status', 20)->default('confirmed');
            $table->text('notes')->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('reminder_sent_at')->nullable();
            $table->dateTime('seated_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'branch_id', 'reserved_for', 'status'], 'table_res_slot_idx');
        });

        Schema::create('table_waitlist_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            $table->foreignId('restaurant_table_id')->nullable();
            $table->string('guest_name', 120);
            $table->string('guest_phone', 30);
            $table->unsignedTinyInteger('party_size');
            $table->unsignedSmallInteger('position');
            $table->unsignedSmallInteger('estimated_wait_minutes')->default(15);
            $table->string('status', 20)->default('waiting');
            $table->dateTime('notified_at')->nullable();
            $table->dateTime('seated_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'branch_id', 'status', 'position'], 'table_waitlist_queue_idx');
        });

        // N7: escalas de equipe e check-in operacional de turno.
        Schema::create('staff_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 40);
            $table->date('shift_date');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->string('status', 20)->default('scheduled');
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'branch_id', 'shift_date']);
            $table->index(['company_id', 'user_id', 'shift_date']);
        });

        Schema::create('staff_shift_checkins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('staff_shift_id')->nullable();
            $table->dateTime('checked_in_at');
            $table->dateTime('checked_out_at')->nullable();
            $table->foreignId('recorded_by')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'branch_id', 'checked_in_at']);
        });

        // M-Est-2: cotação simples com 2–3 fornecedores.
        Schema::create('purchase_quotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            $table->string('title', 140);
            $table->string('status', 20)->default('draft');
            $table->dateTime('expires_at')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->foreignId('selected_supplier_id')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'branch_id', 'status']);
        });

        Schema::create('purchase_quote_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_quote_id')->constrained('purchase_quotes')->cascadeOnDelete();
            $table->foreignId('stock_item_id')->constrained('stock_items')->cascadeOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->string('unit_name', 30);
            $table->timestamps();

            $table->index(['company_id', 'purchase_quote_id']);
        });

        Schema::create('purchase_quote_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_quote_id')->constrained('purchase_quotes')->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->text('token_encrypted')->nullable();
            $table->string('sent_via', 20)->default('link');
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('responded_at')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('freight_cents')->default(0);
            $table->unsignedSmallInteger('delivery_days')->nullable();
            $table->timestamps();

            $table->unique(['purchase_quote_id', 'supplier_id']);
            $table->index(['company_id', 'purchase_quote_id']);
        });

        Schema::create('purchase_quote_responses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invite_id')->constrained('purchase_quote_invites')->cascadeOnDelete();
            $table->foreignId('quote_item_id')->constrained('purchase_quote_items')->cascadeOnDelete();
            $table->unsignedBigInteger('unit_price_cents');
            $table->boolean('available')->default(true);
            $table->string('brand_note', 120)->nullable();
            $table->timestamps();

            $table->unique(['invite_id', 'quote_item_id']);
        });

        // M-Card-3: importar cardápio por foto, PDF ou link com IA.
        Schema::create('menu_import_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable();
            $table->string('source_type', 20);
            $table->string('source_ref', 500);
            $table->string('status', 30)->default('queued');
            $table->json('extracted_payload')->nullable();
            $table->text('error_message')->nullable();
            $table->dateTime('applied_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'created_at']);
        });

        // N3 Fase 2: entrega terceirizada (iFood Envios / Sob Demanda e outros provedores).
        Schema::create('external_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id');
            $table->foreignId('order_id');
            $table->string('provider', 30);
            $table->string('external_id', 120)->nullable();
            $table->string('quote_id', 120)->nullable();
            $table->unsignedBigInteger('quoted_fee_cents')->default(0);
            $table->unsignedBigInteger('final_fee_cents')->nullable();
            $table->string('status', 30)->default('quoted');
            $table->string('driver_name', 120)->nullable();
            $table->string('driver_phone_masked', 40)->nullable();
            $table->string('tracking_url', 500)->nullable();
            $table->foreignId('finance_entry_id')->nullable();
            $table->string('last_event_key', 120)->nullable();
            $table->json('raw_meta')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'order_id']);
            $table->index(['provider', 'external_id']);
        });

        Schema::create('external_delivery_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 30);
            $table->string('event_key', 140);
            $table->string('external_id', 120)->nullable();
            $table->json('payload');
            $table->dateTime('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'event_key']);
        });

        // M-Fin-2: Open Finance para extrato automático.
        Schema::create('bank_open_finance_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('finance_account_id')->constrained('finance_accounts')->cascadeOnDelete();
            $table->string('provider', 30);
            $table->string('external_item_id', 120);
            $table->string('external_account_id', 120);
            $table->dateTime('consent_expires_at')->nullable();
            $table->dateTime('expiry_notified_at')->nullable();
            $table->dateTime('last_synced_at')->nullable();
            $table->string('status', 30)->default('active');
            $table->string('last_error', 255)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->unique(['finance_account_id', 'external_account_id'], 'open_fin_account_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_open_finance_connections');
        Schema::dropIfExists('external_delivery_webhook_events');
        Schema::dropIfExists('external_deliveries');
        Schema::dropIfExists('menu_import_jobs');
        Schema::dropIfExists('purchase_quote_responses');
        Schema::dropIfExists('purchase_quote_invites');
        Schema::dropIfExists('purchase_quote_items');
        Schema::dropIfExists('purchase_quotes');
        Schema::dropIfExists('staff_shift_checkins');
        Schema::dropIfExists('staff_shifts');
        Schema::dropIfExists('table_waitlist_entries');
        Schema::dropIfExists('table_reservations');
        Schema::dropIfExists('branch_reservation_settings');
        Schema::dropIfExists('service_charge_settlement_lines');
        Schema::dropIfExists('service_charge_settlements');
        Schema::dropIfExists('service_charge_payout_rules');
        Schema::dropIfExists('platform_announcement_reads');
        Schema::dropIfExists('platform_announcements');
        Schema::dropIfExists('company_module_trials');
        Schema::dropIfExists('company_health_snapshots');

        Schema::table('stock_item_movements', function (Blueprint $table) {
            $table->dropIndex(['order_id', 'stock_item_lot_id']);
            $table->dropColumn('stock_item_lot_id');
        });

        Schema::dropIfExists('stock_item_lots');

        Schema::table('stock_entry_lines', function (Blueprint $table) {
            $table->dropColumn(['lot_code', 'expires_at']);
        });

        Schema::table('stock_items', function (Blueprint $table) {
            $table->dropColumn(['track_expiration', 'expiration_alert_days']);
        });

        Schema::table('payment_terminals', function (Blueprint $table) {
            $table->dropColumn('pix_nfc_enabled');
        });

        Schema::table('restaurant_tables', function (Blueprint $table) {
            $table->dropColumn(['zone', 'capacity', 'pos_x', 'pos_y', 'shape']);
        });

        Schema::table('branch_modules', function (Blueprint $table) {
            $table->dropColumn(['trial_ends_at', 'trial_converted_at', 'trial_notice_sent_at']);
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('public_store_enabled');
        });
    }
};
