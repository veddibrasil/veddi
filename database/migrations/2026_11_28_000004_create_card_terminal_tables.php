<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cliente ConnectTEF: um por CNPJ dono das máquinas (empresa ou filial com CNPJ próprio).
        Schema::create('card_terminal_customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider', 30)->default('connecttef');
            $table->string('document', 14);
            $table->string('request_identifier', 80);
            // Código de ativação da Smart POS: só vem no cadastro, guardado cifrado.
            $table->text('activation_code')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['provider', 'document']);
        });

        // Maquininha vinculada ao PDV (camada 2) ou registro manual (camada 1, para depois).
        Schema::create('payment_terminals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('card_terminal_customer_id')->nullable()->constrained('card_terminal_customers')->nullOnDelete();
            $table->string('name', 60);
            $table->string('mode', 20)->default('connecttef');
            $table->string('status', 30)->default('pending_identification');
            $table->string('acquirer_name', 40)->nullable();
            $table->string('acquirer_cnpj', 14)->nullable();
            $table->string('external_terminal_id', 80)->nullable()->index();
            $table->string('serial_number', 80)->nullable();
            $table->uuid('identification_reference')->nullable()->unique();
            $table->boolean('print_customer_receipt')->default(true);
            $table->boolean('print_store_receipt')->default(true);
            $table->timestamp('last_operation_at')->nullable();
            $table->timestamps();
        });

        // Caixa de entrada do webhook: único por (provider, event_id), processado depois.
        Schema::create('card_terminal_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 30)->default('connecttef');
            $table->string('event_id', 120);
            $table->string('type', 60);
            $table->string('reference', 64)->nullable()->index();
            $table->string('document', 14)->nullable();
            $table->json('payload');
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'event_id']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('payment_terminal_id')->nullable()->after('integration_type')->constrained('payment_terminals')->nullOnDelete();
            // Referência enviada ao ConnectTEF (um UUID novo por tentativa de cobrança).
            $table->uuid('terminal_charge_id')->nullable()->unique()->after('payment_terminal_id');
            $table->string('terminal_status', 30)->nullable()->after('terminal_charge_id');
            $table->text('terminal_message')->nullable()->after('terminal_status');
            $table->json('terminal_authorization')->nullable()->after('terminal_message');
            $table->timestamp('terminal_requested_at')->nullable()->after('terminal_authorization');
            $table->timestamp('terminal_resolved_at')->nullable()->after('terminal_requested_at');
        });

        Schema::table('companies', function (Blueprint $table) {
            // Cliente ConnectTEF já provisionado para o módulo (evita cadastrar de novo).
            $table->timestamp('card_terminal_provisioned_at')->nullable()->after('card_terminal_licenses');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('card_terminal_provisioned_at');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_terminal_id');
            $table->dropColumn(['terminal_charge_id', 'terminal_status', 'terminal_message', 'terminal_authorization', 'terminal_requested_at', 'terminal_resolved_at']);
        });

        Schema::dropIfExists('card_terminal_events');
        Schema::dropIfExists('payment_terminals');
        Schema::dropIfExists('card_terminal_customers');
    }
};
