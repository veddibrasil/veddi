<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Módulos passam a ser contratados por filial. O que a empresa já tinha vale em todas as filiais
 * ativas: paga na principal (a mais antiga) e cortesia nas demais, para a mensalidade não mudar.
 * As colunas de módulo em `companies` seguem como agregado ("alguma filial tem").
 */
return new class extends Migration
{
    private const COLUMNS = [
        'pdv' => 'pdv_module_enabled',
        'fiscal' => 'fiscal_notes_enabled',
        'waiter' => 'waiter_module_enabled',
        'kiosk' => 'kiosk_module_enabled',
        'stock' => 'stock_module_enabled',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('branch_modules')) {
            Schema::create('branch_modules', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
                $table->string('module', 20);
                $table->boolean('complimentary')->default(false);
                $table->dateTime('enabled_at')->nullable();
                $table->timestamps();

                $table->unique(['branch_id', 'module']);
                $table->index(['company_id', 'module']);
            });
        }

        $this->backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_modules');
    }

    private function backfill(): void
    {
        $now = now();

        DB::table('companies')->orderBy('id')->chunkById(200, function ($companies) use ($now) {
            foreach ($companies as $company) {
                $modules = array_keys(array_filter(self::COLUMNS, fn (string $column) => (bool) $company->{$column}));

                if ($modules === []) {
                    continue;
                }

                $branches = DB::table('branches')->where('company_id', $company->id)->orderBy('id')->get(['id', 'active']);
                $active = $branches->where('active', true)->pluck('id');
                // Empresa sem filial ativa: guarda o direito na filial mais antiga, se houver.
                $targets = $active->isNotEmpty() ? $active : $branches->pluck('id')->take(1);

                foreach ($targets->values() as $position => $branchId) {
                    foreach ($modules as $module) {
                        DB::table('branch_modules')->insertOrIgnore([
                            'company_id' => $company->id,
                            'branch_id' => $branchId,
                            'module' => $module,
                            'complimentary' => $position > 0,
                            'enabled_at' => $now,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }
            }
        });
    }
};
