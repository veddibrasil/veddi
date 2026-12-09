<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kiosks', function (Blueprint $table) {
            // Nota fiscal por totem (como o "Emitir nota" do PDV): desligada, o pedido nasce com
            // orders.fiscal_auto_skip e fica "sem nota" no Controle de notas. Ligada segue a NFC-e automática da filial.
            $table->boolean('issue_fiscal_note')->default(true)->after('ask_cpf');

            // Bloqueio do aparelho no navegador/PWA: tela cheia obrigatória e saída só pelo PIN do totem.
            $table->boolean('lock_screen')->default(true)->after('issue_fiscal_note');

            // O que o aparelho informa no heartbeat: 'fullscreen' | 'standalone' | 'browser' e se está em tela cheia agora.
            $table->string('last_display_mode', 20)->nullable()->after('last_paper_ok');
            $table->boolean('last_fullscreen')->nullable()->after('last_display_mode');
        });

        // Totem já cadastrado sem PIN não pode nascer bloqueado (o PIN é a única saída e o painel o exige com o bloqueio ligado).
        DB::table('kiosks')->whereNull('admin_pin_hash')->update(['lock_screen' => false]);
    }

    public function down(): void
    {
        Schema::table('kiosks', function (Blueprint $table) {
            $table->dropColumn(['issue_fiscal_note', 'lock_screen', 'last_display_mode', 'last_fullscreen']);
        });
    }
};
