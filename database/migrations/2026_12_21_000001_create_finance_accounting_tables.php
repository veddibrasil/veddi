<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pacote do contador, auditoria de fechamento/reabertura e de-para de contas (docs/plano-modulo-financeiro.md §11, F6). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_accounting_packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            $table->string('status', 10)->default('pending');
            $table->string('path')->nullable();
            $table->unsignedInteger('files_count')->default(0);
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->json('warnings')->nullable();
            $table->string('error', 255)->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('built_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'month']);
        });

        Schema::create('finance_period_close_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            $table->string('action', 10);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reason', 255)->nullable();
            $table->json('pending')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['company_id', 'month']);
        });

        Schema::table('finance_accounts', function (Blueprint $table) {
            $table->string('accounting_code', 40)->nullable()->after('system_key');
        });
    }

    public function down(): void
    {
        Schema::table('finance_accounts', function (Blueprint $table) {
            $table->dropColumn('accounting_code');
        });
        Schema::dropIfExists('finance_period_close_logs');
        Schema::dropIfExists('finance_accounting_packages');
    }
};
