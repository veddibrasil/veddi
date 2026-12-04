<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            // CPF ou CNPJ dono das maquininhas quando a empresa não tem documento. Separado de `cnpj`, que é o emissor fiscal.
            $table->string('card_terminal_document', 14)->nullable()->after('cnpj');
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn('card_terminal_document');
        });
    }
};
