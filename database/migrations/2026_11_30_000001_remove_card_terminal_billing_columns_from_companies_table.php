<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_terminal_billing_reconciliations', function (Blueprint $table) {
            $table->foreignId('company_id')->primary();
            $table->string('subscription_id_at_removal');
            $table->unsignedSmallInteger('legacy_licenses');
            $table->timestamp('reconciled_at')->nullable();
        });

        DB::table('companies')
            ->where('card_terminal_module_enabled', true)
            ->whereNotNull('asaas_subscription_id')
            ->orderBy('id')
            ->chunkById(100, function ($companies) {
                DB::table('card_terminal_billing_reconciliations')->insert(
                    $companies->map(fn ($company) => [
                        'company_id' => $company->id,
                        'subscription_id_at_removal' => $company->asaas_subscription_id,
                        'legacy_licenses' => $company->card_terminal_licenses,
                    ])->all()
                );
            });

        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['card_terminal_module_enabled', 'card_terminal_licenses']);
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('card_terminal_module_enabled')->default(false)->after('waiter_module_enabled');
            $table->unsignedSmallInteger('card_terminal_licenses')->default(0)->after('card_terminal_module_enabled');
        });

        DB::table('card_terminal_billing_reconciliations')->orderBy('company_id')->chunkById(100, function ($reconciliations) {
            foreach ($reconciliations as $reconciliation) {
                DB::table('companies')->where('id', $reconciliation->company_id)->update([
                    'card_terminal_module_enabled' => true,
                    'card_terminal_licenses' => $reconciliation->legacy_licenses,
                ]);
            }
        }, 'company_id');

        Schema::dropIfExists('card_terminal_billing_reconciliations');
    }
};
