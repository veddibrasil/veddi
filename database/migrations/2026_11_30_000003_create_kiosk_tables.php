<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kiosks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            // Maquininha dedicada ao totem: uma por totem e fora do seletor do PDV.
            $table->foreignId('payment_terminal_id')->nullable()->unique()->constrained('payment_terminals')->nullOnDelete();
            $table->string('name', 60);
            $table->string('status', 20)->default('active'); // active | disabled

            $table->json('payment_methods'); // card | pix | counter
            $table->string('printer_mode', 20)->default('none'); // none | device | smartpos
            $table->unsignedSmallInteger('idle_reset_seconds')->default(60);
            $table->unsignedSmallInteger('payment_wait_seconds')->default(180);
            $table->unsignedSmallInteger('pix_wait_seconds')->default(300);
            $table->unsignedSmallInteger('max_open_counter_orders')->default(3);
            $table->decimal('max_order_total', 10, 2)->nullable();

            $table->string('admin_pin_hash')->nullable();
            $table->unsignedSmallInteger('pin_failed_attempts')->default(0);
            $table->timestamp('pin_locked_until')->nullable();

            // Experiência da tela (cores e logo vêm da empresa; aqui só o que é do totem).
            $table->boolean('ask_consumption')->default(true);
            $table->boolean('ask_name')->default(true);
            $table->boolean('ask_cpf')->default(true);
            $table->boolean('show_suggestions')->default(true);
            $table->boolean('show_coupon')->default(false);
            $table->string('after_add', 10)->default('confirm'); // confirm | snack
            $table->string('menu_layout', 10)->default('rail'); // rail | tabs
            $table->unsignedTinyInteger('columns')->nullable(); // null = automático
            $table->string('corner_style', 10)->default('soft');
            $table->decimal('ui_scale', 3, 2)->default(1.00);
            $table->boolean('low_mode')->default(false);
            $table->unsignedSmallInteger('mount_bottom_cm')->nullable();
            $table->string('welcome_message', 120)->nullable();
            $table->string('success_message', 120)->nullable();
            $table->string('terminal_hint', 60)->nullable();
            $table->json('theme')->nullable();

            // Saúde do aparelho (heartbeat).
            $table->timestamp('last_seen_at')->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->string('app_version', 30)->nullable();
            $table->string('device_model', 60)->nullable();
            $table->boolean('last_printer_ok')->nullable();
            $table->boolean('last_paper_ok')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'branch_id']);
        });

        // Token do aparelho: só o hash fica no banco; no máximo um ativo por totem.
        Schema::create('kiosk_device_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('kiosk_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['kiosk_id', 'revoked_at']);
        });

        // Código de pareamento de uso único e vida curta (hash; o código aparece só uma vez no painel).
        Schema::create('kiosk_pairing_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('kiosk_id')->constrained()->cascadeOnDelete();
            $table->char('code_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Carrinho e passo do totem no servidor: sobrevive a recarga da página e reinício do app.
        Schema::create('kiosk_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kiosk_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('state');
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        // Senha de retirada por filial e dia local (America/Sao_Paulo, sem converter para UTC).
        Schema::create('pickup_code_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('last')->default(0);
            $table->timestamps();

            $table->unique(['branch_id', 'date']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('kiosk_id')->nullable()->constrained('kiosks')->restrictOnDelete();
            $table->string('consumption', 10)->nullable(); // here | to_go
            $table->unsignedInteger('pickup_code')->nullable();
            $table->date('pickup_date')->nullable();
            // Idempotência do "pedido do totem pago": cozinha, impressão e NFC-e uma vez só.
            $table->timestamp('kiosk_released_at')->nullable();
            $table->string('kiosk_ticket_status', 20)->nullable();

            $table->index(['branch_id', 'pickup_date', 'pickup_code']);
            $table->index(['kiosk_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['kiosk_id']);
            $table->dropIndex(['branch_id', 'pickup_date', 'pickup_code']);
            $table->dropIndex(['kiosk_id', 'status']);
            $table->dropColumn(['kiosk_id', 'consumption', 'pickup_code', 'pickup_date', 'kiosk_released_at', 'kiosk_ticket_status']);
        });

        Schema::dropIfExists('pickup_code_sequences');
        Schema::dropIfExists('kiosk_sessions');
        Schema::dropIfExists('kiosk_pairing_codes');
        Schema::dropIfExists('kiosk_device_tokens');
        Schema::dropIfExists('kiosks');
    }
};
