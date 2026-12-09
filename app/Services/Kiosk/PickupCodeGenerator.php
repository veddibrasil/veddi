<?php

namespace App\Services\Kiosk;

use Illuminate\Support\Facades\DB;

/**
 * Senha de retirada por filial e dia local (America/Sao_Paulo, sem converter para UTC). Sequência com
 * lockForUpdate: duas vendas simultâneas nunca recebem a mesma senha. Passou de 999 continua em 1000,
 * nunca reinicia no mesmo dia.
 */
class PickupCodeGenerator
{
    /** @return array{code: int, date: string} */
    public function next(int $branchId): array
    {
        $date = now(config('app.timezone'))->toDateString();

        return DB::transaction(function () use ($branchId, $date) {
            $row = DB::table('pickup_code_sequences')
                ->where('branch_id', $branchId)
                ->where('date', $date)
                ->lockForUpdate()
                ->first();

            if (! $row) {
                try {
                    DB::table('pickup_code_sequences')->insert([
                        'branch_id' => $branchId, 'date' => $date, 'last' => 1,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);

                    return ['code' => 1, 'date' => $date];
                } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                    // Outro totem criou a linha do dia no mesmo instante: relê e incrementa.
                    $row = DB::table('pickup_code_sequences')->where('branch_id', $branchId)->where('date', $date)->lockForUpdate()->first();
                }
            }

            $next = ((int) $row->last) + 1;

            DB::table('pickup_code_sequences')->where('id', $row->id)->update(['last' => $next, 'updated_at' => now()]);

            return ['code' => $next, 'date' => $date];
        });
    }

    public static function format(int $code): string
    {
        return str_pad((string) $code, 3, '0', STR_PAD_LEFT);
    }
}
