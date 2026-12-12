<?php

namespace App\Services\Finance\Tax;

use App\Models\TaxTable;
use Carbon\CarbonInterface;

/** Acha a tabela tributária vigente no mês (mesma venda em dez/2026 e jan/2027 usa tabelas diferentes). */
class TaxTableRepository
{
    public function find(string $regime, ?string $annex, CarbonInterface $month): ?TaxTable
    {
        $date = $month->copy()->startOfMonth()->toDateString();

        return TaxTable::query()
            ->where('regime', $regime)
            ->when($annex !== null, fn ($q) => $q->where('annex', $annex), fn ($q) => $q->whereNull('annex'))
            ->whereDate('valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $date))
            ->orderByDesc('valid_from')
            ->first();
    }

    public function version(TaxTable $table): string
    {
        return $table->regime.($table->annex ? '-'.$table->annex : '').'@'.$table->valid_from->toDateString();
    }
}
