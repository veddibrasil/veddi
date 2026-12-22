<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('focus_received_nfe_errors')) {
            Schema::create('focus_received_nfe_errors', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->foreignId('company_fiscal_config_id')->constrained()->cascadeOnDelete();
                $table->string('access_key', 44);
                $table->text('error_message');
                $table->json('payload')->nullable();
                $table->unsignedSmallInteger('attempts')->default(1);
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'access_key'], 'focus_nfe_errors_company_key_unique');
                $table->index(['company_id', 'resolved_at']);
            });
        }

        // M4.5: alinhar precisão de unit_cost dos lotes para 6 casas decimais (igual a avg_cost e stock_item_movements.unit_cost).
        if (Schema::hasTable('stock_item_lots') && Schema::hasColumn('stock_item_lots', 'unit_cost')) {
            Schema::table('stock_item_lots', function (Blueprint $table) {
                $table->decimal('unit_cost', 14, 6)->default(0)->change();
            });
        }

        // M2.6: normalização de suppliers.document para somente dígitos (backfill seguro).
        if (Schema::hasTable('suppliers')) {
            $suppliers = DB::table('suppliers')
                ->whereNotNull('document')
                ->where('document', '!=', '')
                ->get(['id', 'company_id', 'document']);

            foreach ($suppliers as $supplier) {
                $digits = preg_replace('/\D/', '', (string) $supplier->document) ?? '';
                $normalized = $digits !== '' ? $digits : null;

                if ($normalized !== $supplier->document) {
                    DB::table('suppliers')
                        ->where('id', $supplier->id)
                        ->update(['document' => $normalized]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('focus_received_nfe_errors');

        if (Schema::hasTable('stock_item_lots') && Schema::hasColumn('stock_item_lots', 'unit_cost')) {
            Schema::table('stock_item_lots', function (Blueprint $table) {
                $table->decimal('unit_cost', 14, 4)->default(0)->change();
            });
        }
    }
};
