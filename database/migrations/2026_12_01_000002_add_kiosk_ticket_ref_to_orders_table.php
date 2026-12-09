<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Referência da última impressão da senha enviada à Smart POS (kt-{pedido}-{uuid}). O evento impressao.*
            // só atualiza o pedido que tem exatamente esta referência: nada de achar o pedido pelo id solto no texto.
            $table->string('kiosk_ticket_ref', 80)->nullable()->after('kiosk_ticket_status');
            $table->index('kiosk_ticket_ref');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['kiosk_ticket_ref']);
            $table->dropColumn('kiosk_ticket_ref');
        });
    }
};
