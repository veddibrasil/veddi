<?php

namespace App\Services\Ai;

use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

final class ReportPeriod
{
    /** Texto em ASCII minúsculo. Início inclusivo e fim exclusivo.
     * @return array{Carbon, Carbon}
     */
    public static function resolve(string $text): array
    {
        $now = now();
        $today = $now->copy()->startOfDay();

        if (preg_match('/\b(?:ultimos?\s+)?(\d+)\s+dias?\b/', $text, $match)) {
            $days = (int) $match[1];
            if ($days < 1 || $days > 90) {
                throw ValidationException::withMessages(['question' => 'Escolha um período de 1 a 90 dias.']);
            }

            return [$today->subDays($days - 1), $now];
        }

        if (preg_match('/\b(anteontem|ontem)\b/', $text, $match)) {
            $from = $today->subDays($match[1] === 'ontem' ? 1 : 2);

            return [$from, $from->copy()->addDay()];
        }

        if (preg_match('/\b(semana passada|semana anterior|ultima semana)\b/', $text)) {
            $until = $today->startOfWeek(Carbon::MONDAY);

            return [$until->copy()->subWeek(), $until];
        }

        if (preg_match('/\b(mes passado|mes anterior|ultimo mes)\b/', $text)) {
            $until = $today->startOfMonth();

            return [$until->copy()->subMonth(), $until];
        }

        return match (true) {
            (bool) preg_match('/\bsemana\b/', $text) => [$today->startOfWeek(Carbon::MONDAY), $now],
            (bool) preg_match('/\bmes\b/', $text) => [$today->startOfMonth(), $now],
            default => [$today, $now],
        };
    }
}
