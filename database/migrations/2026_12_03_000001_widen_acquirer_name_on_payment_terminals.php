<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Razão social de credenciadora passa de 40 caracteres: o vínculo falhava no MySQL em modo estrito. */
    public function up(): void
    {
        Schema::table('payment_terminals', function (Blueprint $table) {
            $table->string('acquirer_name', 80)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Não encolhe: cortaria nomes já gravados.
    }
};
