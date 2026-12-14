<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * R7 da refatoração da carteira (docs/plano-modulo-financeiro.md §7): saque e antecipação são feitos no
 * portal Vindi e o saldo é calculado na hora (BalanceService). Nada lê company_balances nem
 * company_withdrawals.
 *
 * Só apaga tabela vazia: se houver dado (produção antiga), a tabela fica e o log avisa, para alguém
 * conferir antes. Assim a migration nunca destrói histórico de saque.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('company_balances')) {
            $rows = DB::table('company_balances')->count();
            $rows === 0
                ? Schema::drop('company_balances')
                : Log::warning('R7: company_balances mantida, há linhas', ['rows' => $rows]);
        }

        if (Schema::hasTable('company_withdrawals')) {
            $rows = DB::table('company_withdrawals')->count();
            $linked = Schema::hasColumn('company_transactions', 'withdrawal_id')
                ? DB::table('company_transactions')->whereNotNull('withdrawal_id')->count()
                : 0;

            if ($rows > 0 || $linked > 0) {
                Log::warning('R7: company_withdrawals mantida, há saques registrados', ['rows' => $rows, 'linked_transactions' => $linked]);

                return;
            }

            if (Schema::hasColumn('company_transactions', 'withdrawal_id')) {
                Schema::table('company_transactions', function (Blueprint $table) {
                    $table->dropForeign(['withdrawal_id']);
                    $table->dropColumn('withdrawal_id');
                });
            }

            Schema::drop('company_withdrawals');
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('company_withdrawals')) {
            Schema::create('company_withdrawals', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->decimal('amount', 10, 2);
                $table->decimal('pix_fee', 10, 2)->default(0);
                $table->enum('status', ['pending', 'processing', 'done', 'failed'])->default('pending');
                $table->enum('payout_type', ['PIX', 'TED']);
                $table->string('pix_key')->nullable();
                $table->string('pix_key_type')->nullable();
                $table->string('bank_code')->nullable();
                $table->string('bank_agency')->nullable();
                $table->string('bank_account')->nullable();
                $table->string('bank_account_digit')->nullable();
                $table->string('bank_account_type')->nullable();
                $table->string('bank_owner_cpf_cnpj')->nullable();
                $table->string('bank_owner_name')->nullable();
                $table->string('asaas_transfer_id')->nullable();
                $table->json('asaas_response')->nullable();
                $table->string('vindi_transfer_id')->nullable();
                $table->json('vindi_response')->nullable();
                $table->timestamp('processed_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('company_transactions', 'withdrawal_id')) {
            Schema::table('company_transactions', function (Blueprint $table) {
                $table->foreignId('withdrawal_id')->nullable()->after('withdrawn_at')->constrained('company_withdrawals')->nullOnDelete();
            });
        }

        if (! Schema::hasTable('company_balances')) {
            Schema::create('company_balances', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->unique()->constrained()->cascadeOnDelete();
                $table->decimal('total_balance', 10, 2)->default(0);
                $table->decimal('blocked_balance', 10, 2)->default(0);
                $table->decimal('available_balance', 10, 2)->default(0);
                $table->decimal('withdrawn_balance', 10, 2)->default(0);
                $table->decimal('reserve_balance', 10, 2)->default(0);
                $table->timestamp('last_calculated_at')->nullable();
                $table->timestamps();
            });
        }
    }
};
