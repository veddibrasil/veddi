<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kiosks', function (Blueprint $table) {
            // ask = o DANFE sai só quando o cliente toca; auto = sai sozinho, numa segunda impressão, ao autorizar.
            $table->string('fiscal_print', 10)->default('ask')->after('printer_mode');
        });
    }

    public function down(): void
    {
        Schema::table('kiosks', function (Blueprint $table) {
            $table->dropColumn('fiscal_print');
        });
    }
};
