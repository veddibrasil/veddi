<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\Kiosk;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Totem ativo, em horário de funcionamento da filial e sem heartbeat há mais de 10 minutos: avisa no
 * Discord (uma vez a cada 30 minutos por totem). Só ids e nome do totem: nunca dados de cliente.
 */
class KioskReportOffline extends Command
{
    protected $signature = 'kiosk:report-offline {--minutes=10 : Minutos sem sinal para alertar}';

    protected $description = 'Alerta totens ativos que ficaram sem sinal em horário de funcionamento';

    public function handle(): int
    {
        $limit = now()->subMinutes(max(3, (int) $this->option('minutes')));
        $reported = 0;

        // Manutenção global: varre todas as empresas e mantém o company_id em cada consulta.
        Kiosk::withoutGlobalScopes()
            ->where('status', Kiosk::STATUS_ACTIVE)
            ->whereNotNull('last_seen_at')
            ->where('last_seen_at', '<', $limit)
            ->each(function (Kiosk $kiosk) use (&$reported) {
                $branch = Branch::withoutGlobalScopes()->where('company_id', $kiosk->company_id)->find($kiosk->branch_id);

                if (! $branch || ! $branch->active || ! $branch->isOpen()) {
                    return;
                }

                if (! Cache::add("kiosk:offline-alert:{$kiosk->id}", true, now()->addMinutes(30))) {
                    return;
                }

                Log::channel('discord')->critical('Totem sem sinal em horário de funcionamento', [
                    'type' => 'kiosk',
                    'company_id' => $kiosk->company_id,
                    'kiosk_id' => $kiosk->id,
                    'branch_id' => $kiosk->branch_id,
                    'last_seen_at' => $kiosk->last_seen_at->toIso8601String(),
                ]);

                $reported++;
            });

        $this->info("Totens sem sinal alertados: {$reported}");

        return self::SUCCESS;
    }
}
