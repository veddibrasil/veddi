<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_terminals', function (Blueprint $table) {
            $table->boolean('billing_exempt')->default(false)->after('status');
        });

        // Quem já vinculou quando o uso era gratuito segue sem pagar até desvincular.
        DB::table('payment_terminals')
            ->whereIn('status', ['pending_identification', 'active'])
            ->update(['billing_exempt' => true]);
    }

    public function down(): void
    {
        Schema::table('payment_terminals', function (Blueprint $table) {
            $table->dropColumn('billing_exempt');
        });
    }
};
