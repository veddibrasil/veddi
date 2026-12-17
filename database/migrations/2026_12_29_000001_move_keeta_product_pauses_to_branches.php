<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $pausedProducts = DB::table('products')->where('keeta_paused', true);

            DB::table('branch_product')
                ->whereIn('product_id', (clone $pausedProducts)->select('id'))
                ->whereNull('keeta_paused_at')
                ->update(['keeta_paused_at' => now()]);

            $pausedProducts->update(['keeta_paused' => false]);
        });
    }

    public function down(): void
    {
        // A versão anterior já lê as pausas por filial e pode mantê-las como estão.
    }
};
