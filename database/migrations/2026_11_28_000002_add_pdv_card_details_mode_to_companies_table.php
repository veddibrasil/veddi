<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            // basic: tipo e parcelas · brand: + bandeira · full: + NSU e autorização (ver CardPaymentDetails).
            $table->string('pdv_card_details_mode', 10)->default('basic')->after('pdv_manual_discount_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('pdv_card_details_mode');
        });
    }
};
