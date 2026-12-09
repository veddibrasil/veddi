<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // Dados de conciliação da venda de cartão registrada no PDV (maquininha comum).
            $table->string('card_type', 10)->nullable()->after('installments');
            $table->string('card_brand', 30)->nullable()->after('card_type');
            $table->string('card_auth_code', 64)->nullable()->after('card_brand');
            // NSU: não é único globalmente, então sem unique.
            $table->string('acquirer_transaction_id', 35)->nullable()->after('card_auth_code');
            $table->string('integration_type', 12)->nullable()->after('acquirer_transaction_id');

            $table->index('acquirer_transaction_id');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['acquirer_transaction_id']);
            $table->dropColumn(['card_type', 'card_brand', 'card_auth_code', 'acquirer_transaction_id', 'integration_type']);
        });
    }
};
