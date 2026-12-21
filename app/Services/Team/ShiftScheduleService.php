<?php

namespace App\Services\Team;

use App\Models\Branch;
use App\Models\StaffShift;
use App\Models\StaffShiftCheckin;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Escalas operacionais e check-in simples de turno (N7, onda 4).
 * Não substitui folha de pagamento nem ponto homologado (REP-P/Portaria 671).
 */
class ShiftScheduleService
{
    public function schedule(
        Branch $branch,
        User $user,
        string $role,
        string $shiftDate,
        string $startsAt,
        string $endsAt,
        ?string $notes = null,
        ?int $ignoreShiftId = null,
    ): StaffShift {
        if ($endsAt <= $startsAt) {
            throw ValidationException::withMessages(['ends_at' => 'O horário de término deve ser maior que o de início.']);
        }

        $conflict = StaffShift::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('user_id', $user->id)
            ->whereDate('shift_date', $shiftDate)
            ->whereNotIn('status', ['absent'])
            ->when($ignoreShiftId !== null, fn ($q) => $q->where('id', '!=', $ignoreShiftId))
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->exists();

        if ($conflict) {
            throw ValidationException::withMessages([
                'user_id' => "{$user->name} já possui outra escala sobreposta nesta data e horário.",
            ]);
        }

        return StaffShift::withoutGlobalScopes()->create([
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'role' => $role,
            'shift_date' => $shiftDate,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'status' => 'scheduled',
            'notes' => $notes ? mb_substr(trim($notes), 0, 255) : null,
        ]);
    }

    public function checkIn(Branch $branch, User $user, ?int $recordedBy = null, ?int $shiftId = null): StaffShiftCheckin
    {
        if ($shiftId !== null) {
            $shift = StaffShift::withoutGlobalScopes()
                ->where('company_id', $branch->company_id)
                ->where('branch_id', $branch->id)
                ->where('user_id', $user->id)
                ->find($shiftId);

            // O check-in só vale para o turno do dia: marcar um turno de outra data distorceria o rateio da taxa de serviço.
            if ($shift && ! $shift->shift_date?->isSameDay(now())) {
                throw ValidationException::withMessages([
                    'shift' => 'O check-in só pode ser feito no dia do turno ('.$shift->shift_date?->format('d/m').').',
                ]);
            }

            $shiftId = $shift?->id;
        }

        $open = StaffShiftCheckin::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->where('user_id', $user->id)
            ->whereNull('checked_out_at')
            ->first();

        if ($open) {
            return $open;
        }

        return StaffShiftCheckin::withoutGlobalScopes()->create([
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'staff_shift_id' => $shiftId,
            'checked_in_at' => now(),
            'recorded_by' => $recordedBy,
        ]);
    }

    public function checkOut(StaffShiftCheckin $checkin): StaffShiftCheckin
    {
        if ($checkin->checked_out_at === null) {
            $checkin->update(['checked_out_at' => now()]);
        }

        return $checkin->refresh();
    }
}
