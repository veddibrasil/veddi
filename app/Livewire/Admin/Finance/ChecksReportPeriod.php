<?php

namespace App\Livewire\Admin\Finance;

use Illuminate\Support\Carbon;

trait ChecksReportPeriod
{
    private function periodError(string $from, string $to, bool $optional = false, ?int $maxDays = null): ?string
    {
        foreach ([$from, $to] as $date) {
            if ($optional && $date === '') {
                continue;
            }
            if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                return 'Informe datas válidas para o período.';
            }
        }

        if ($from !== '' && $to !== '' && $from > $to) {
            return 'A data final deve ser igual ou posterior à inicial.';
        }
        if ($maxDays !== null && Carbon::parse($from)->diffInDays(Carbon::parse($to)) > $maxDays) {
            return "Escolha uma data final até {$maxDays} dias após a inicial.";
        }

        return null;
    }
}
