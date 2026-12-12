<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Módulo financeiro do lojista (docs/plano-modulo-financeiro.md §5): contas, plano de contas,
 * títulos, baixas, transferências, recorrências, taxas de adquirente, extrato importado,
 * conciliação, perfil tributário e fechamento de mês. Valores em decimal(15,2); os services
 * trabalham em centavos inteiros (App\Support\Money).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 20);
            $table->string('name', 120);
            $table->string('provider', 40)->nullable();
            $table->string('bank_code', 10)->nullable();
            $table->string('agency', 20)->nullable();
            $table->string('account_number', 30)->nullable();
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->date('opening_date')->nullable();
            $table->decimal('cached_balance', 15, 2)->nullable();
            $table->dateTime('balance_cached_at')->nullable();
            $table->string('system_key', 60)->nullable();
            $table->json('settings')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'system_key']);
            $table->index(['company_id', 'type']);
        });

        Schema::create('finance_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('finance_categories')->nullOnDelete();
            $table->string('name', 120);
            $table->string('direction', 3);
            $table->string('dre_group', 40);
            $table->string('system_key', 60)->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('active')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->string('accounting_code', 40)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'system_key']);
            $table->index(['company_id', 'dre_group']);
        });

        Schema::create('finance_recurrences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('direction', 3);
            $table->foreignId('category_id')->nullable()->constrained('finance_categories')->nullOnDelete();
            $table->foreignId('account_id')->nullable()->constrained('finance_accounts')->nullOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->string('counterparty_name', 160)->nullable();
            $table->string('description', 255);
            $table->decimal('amount', 15, 2);
            $table->string('frequency', 10);
            $table->unsignedTinyInteger('day')->default(1);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->date('last_generated_on')->nullable();
            $table->string('source_key', 80)->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'source_key']);
        });

        Schema::create('finance_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('direction', 3);
            $table->foreignId('category_id')->nullable()->constrained('finance_categories')->nullOnDelete();
            $table->foreignId('account_id')->nullable()->constrained('finance_accounts')->nullOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->string('counterparty_name', 160)->nullable();
            $table->string('description', 255);
            $table->string('document_number', 60)->nullable();
            $table->text('notes')->nullable();
            $table->decimal('amount', 15, 2);
            $table->decimal('settled_amount', 15, 2)->default(0);
            $table->date('competence_date');
            $table->date('due_date');
            $table->string('status', 10)->default('open');
            $table->string('source_type', 30)->default('manual');
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('source_key', 160)->nullable();
            $table->foreignId('recurrence_id')->nullable()->constrained('finance_recurrences')->nullOnDelete();
            $table->unsignedSmallInteger('installment')->nullable();
            $table->unsignedSmallInteger('installments_total')->nullable();
            $table->decimal('expected_fee', 15, 2)->default(0);
            $table->decimal('expected_net', 15, 2)->nullable();
            $table->string('attachment_path')->nullable();
            $table->json('meta')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'source_type', 'source_key']);
            $table->index(['company_id', 'status', 'due_date']);
            $table->index(['company_id', 'competence_date']);
            $table->index(['company_id', 'branch_id', 'competence_date']);
        });

        Schema::create('bank_statement_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('finance_accounts')->cascadeOnDelete();
            $table->string('format', 5);
            $table->string('file_hash', 64);
            $table->string('file_name')->nullable();
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->unsignedInteger('lines')->default(0);
            $table->unsignedInteger('new_lines')->default(0);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['account_id', 'file_hash']);
        });

        Schema::create('bank_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('finance_accounts')->cascadeOnDelete();
            $table->foreignId('import_id')->nullable()->constrained('bank_statement_imports')->nullOnDelete();
            $table->string('external_id', 120);
            $table->date('posted_at');
            $table->decimal('amount', 15, 2);
            $table->string('memo', 255)->nullable();
            $table->string('payee', 160)->nullable();
            $table->string('check_number', 40)->nullable();
            $table->string('status', 10)->default('unmatched');
            $table->dateTime('matched_at')->nullable();
            $table->foreignId('matched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['account_id', 'external_id']);
            $table->index(['company_id', 'status', 'posted_at']);
        });

        Schema::create('finance_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entry_id')->constrained('finance_entries')->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('finance_accounts');
            $table->date('settled_at');
            $table->decimal('amount', 15, 2);
            $table->decimal('fee', 15, 2)->default(0);
            $table->decimal('interest', 15, 2)->default(0);
            $table->decimal('fine', 15, 2)->default(0);
            $table->decimal('discount', 15, 2)->default(0);
            $table->decimal('tax_withheld', 15, 2)->default(0);
            $table->foreignId('bank_transaction_id')->nullable()->constrained('bank_transactions')->nullOnDelete();
            $table->foreignId('reverses_id')->nullable()->constrained('finance_settlements')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'settled_at']);
            $table->index(['account_id', 'settled_at']);
        });

        Schema::create('finance_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_account_id')->constrained('finance_accounts');
            $table->foreignId('to_account_id')->constrained('finance_accounts');
            $table->decimal('amount', 15, 2);
            $table->decimal('fee', 15, 2)->default(0);
            $table->date('transferred_at');
            $table->string('description', 255)->nullable();
            $table->string('source_type', 30)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('source_key', 160)->nullable();
            $table->foreignId('fee_entry_id')->nullable()->constrained('finance_entries')->nullOnDelete();
            $table->foreignId('from_bank_transaction_id')->nullable()->constrained('bank_transactions')->nullOnDelete();
            $table->foreignId('to_bank_transaction_id')->nullable()->constrained('bank_transactions')->nullOnDelete();
            $table->foreignId('reverses_id')->nullable()->constrained('finance_transfers')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'source_type', 'source_key']);
            $table->index(['company_id', 'transferred_at']);
        });

        Schema::create('bank_transaction_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bank_transaction_id')->constrained('bank_transactions')->cascadeOnDelete();
            $table->foreignId('settlement_id')->nullable()->constrained('finance_settlements')->nullOnDelete();
            $table->foreignId('transfer_id')->nullable()->constrained('finance_transfers')->nullOnDelete();
            $table->decimal('amount', 15, 2);
            $table->timestamps();
        });

        Schema::create('acquirer_fee_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('finance_accounts')->cascadeOnDelete();
            $table->string('method', 10);
            $table->string('brand', 30)->nullable();
            $table->unsignedSmallInteger('installments_from')->default(1);
            $table->unsignedSmallInteger('installments_to')->default(1);
            $table->decimal('fee_rate', 7, 4)->default(0);
            $table->decimal('fee_fixed', 15, 2)->default(0);
            $table->unsignedSmallInteger('settlement_days')->default(1);
            $table->boolean('business_days')->default(false);
            $table->date('valid_from')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'method']);
        });

        Schema::create('reconciliation_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->nullable()->constrained('finance_accounts')->cascadeOnDelete();
            $table->string('match_text', 120);
            $table->string('direction', 3)->nullable();
            $table->decimal('amount_min', 15, 2)->nullable();
            $table->decimal('amount_max', 15, 2)->nullable();
            $table->foreignId('category_id')->nullable()->constrained('finance_categories')->nullOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('auto_create')->default(false);
            $table->unsignedInteger('priority')->default(100);
            $table->unsignedInteger('hits')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('finance_period_closes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('closed_at')->nullable();
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reopened_at')->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'month']);
        });

        // Tributário (F5/F8): criado já aqui para o esquema nascer inteiro.
        Schema::create('tax_tables', function (Blueprint $table) {
            $table->id();
            $table->string('regime', 20);
            $table->string('annex', 10)->nullable();
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->json('brackets');
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->unique(['regime', 'annex', 'valid_from']);
        });

        Schema::create('tax_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('cnpj_root', 8);
            $table->string('name', 160)->nullable();
            $table->string('regime', 20)->default('simples');
            $table->string('simples_annex', 10)->default('I');
            $table->json('ibs_cbs_mode')->nullable();
            $table->string('state', 2)->nullable();
            $table->decimal('icms_rate_default', 7, 4)->nullable();
            $table->date('starts_on')->nullable();
            $table->date('opening_month')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'cnpj_root']);
        });

        Schema::create('tax_profile_branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tax_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();

            $table->unique('branch_id');
        });

        Schema::create('tax_revenue_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('cnpj_root', 8);
            $table->date('month');
            $table->decimal('amount', 15, 2);
            $table->string('source', 10)->default('manual');
            $table->timestamps();

            $table->unique(['company_id', 'cnpj_root', 'month']);
        });

        Schema::create('tax_estimates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tax_profile_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            $table->decimal('rbt12', 15, 2)->default(0);
            $table->unsignedTinyInteger('bracket')->nullable();
            $table->decimal('nominal_rate', 7, 4)->default(0);
            $table->decimal('deduction', 15, 2)->default(0);
            $table->decimal('effective_rate', 9, 6)->default(0);
            $table->decimal('revenue', 15, 2)->default(0);
            $table->decimal('revenue_st', 15, 2)->default(0);
            $table->decimal('revenue_monophasic', 15, 2)->default(0);
            $table->decimal('estimated_amount', 15, 2)->default(0);
            $table->json('breakdown')->nullable();
            $table->json('warnings')->nullable();
            $table->string('table_version', 40)->nullable();
            $table->foreignId('entry_id')->nullable()->constrained('finance_entries')->nullOnDelete();
            $table->decimal('paid_amount', 15, 2)->nullable();
            $table->dateTime('computed_at')->nullable();
            $table->timestamps();

            $table->unique(['tax_profile_id', 'month']);
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('finance_module_enabled')->default(false);
            $table->json('finance_settings')->nullable();
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->string('pix_key', 140)->nullable();
            $table->string('bank_code', 10)->nullable();
            $table->string('agency', 20)->nullable();
            $table->string('account_number', 30)->nullable();
            $table->foreignId('default_category_id')->nullable()->constrained('finance_categories')->nullOnDelete();
        });

        Schema::table('stock_entries', function (Blueprint $table) {
            $table->dateTime('finance_entry_generated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stock_entries', function (Blueprint $table) {
            $table->dropColumn('finance_entry_generated_at');
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_category_id');
            $table->dropColumn(['pix_key', 'bank_code', 'agency', 'account_number']);
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['finance_module_enabled', 'finance_settings']);
        });

        foreach ([
            'tax_estimates', 'tax_revenue_history', 'tax_profile_branches', 'tax_profiles', 'tax_tables',
            'finance_period_closes', 'reconciliation_rules', 'acquirer_fee_rules', 'bank_transaction_matches',
            'finance_transfers', 'finance_settlements', 'bank_transactions', 'bank_statement_imports',
            'finance_entries', 'finance_recurrences', 'finance_categories', 'finance_accounts',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
