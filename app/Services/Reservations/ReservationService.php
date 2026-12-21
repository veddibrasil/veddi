<?php

namespace App\Services\Reservations;

use App\Models\Branch;
use App\Models\BranchReservationSetting;
use App\Models\Order;
use App\Models\RestaurantTable;
use App\Models\TableReservation;
use App\Models\TableWaitlistEntry;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Reservas e fila de espera (N6, onda 4).
 * Controle de capacidade por faixa horária com trava transacional e integração direta ao Mapa do Salão/comanda.
 */
class ReservationService
{
    public function settingsFor(Branch $branch): BranchReservationSetting
    {
        return BranchReservationSetting::withoutGlobalScopes()->firstOrCreate(
            [
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
            ],
            [
                'reservations_enabled' => false,
                'waitlist_enabled' => false,
                'max_party_size' => 12,
                'slot_interval_minutes' => 30,
                'max_covers_per_slot' => 40,
                'hold_minutes' => 15,
                'advance_days_limit' => 30,
                'auto_confirm' => true,
            ]
        );
    }

    public function createReservation(
        Branch $branch,
        string $guestName,
        string $guestPhone,
        int $partySize,
        CarbonInterface $reservedFor,
        ?string $notes = null,
        ?int $customerId = null,
    ): TableReservation {
        $settings = $this->settingsFor($branch);

        if (! $settings->reservations_enabled) {
            throw ValidationException::withMessages(['branch' => 'Reservas não estão habilitadas nesta filial.']);
        }

        if ($partySize < 1 || $partySize > $settings->max_party_size) {
            throw ValidationException::withMessages([
                'party_size' => "Número de pessoas deve estar entre 1 e {$settings->max_party_size}.",
            ]);
        }

        if ($reservedFor->isPast()) {
            throw ValidationException::withMessages(['reserved_for' => 'Escolha um horário futuro para a reserva.']);
        }

        if ($reservedFor->greaterThan(now()->addDays($settings->advance_days_limit)->endOfDay())) {
            throw ValidationException::withMessages([
                'reserved_for' => "Reservas aceitas com até {$settings->advance_days_limit} dias de antecedência.",
            ]);
        }

        return DB::transaction(function () use ($branch, $settings, $guestName, $guestPhone, $partySize, $reservedFor, $notes, $customerId) {
            // Trava o registro de configuração da filial para evitar overbooking concorrente na mesma faixa.
            BranchReservationSetting::withoutGlobalScopes()
                ->whereKey($settings->id)
                ->lockForUpdate()
                ->first();

            $slotStart = $reservedFor->copy()->subMinutes(max(1, $settings->slot_interval_minutes - 1));
            $slotEnd = $reservedFor->copy()->addMinutes(max(1, $settings->slot_interval_minutes - 1));

            $bookedCovers = (int) TableReservation::withoutGlobalScopes()
                ->where('company_id', $branch->company_id)
                ->where('branch_id', $branch->id)
                ->whereIn('status', TableReservation::ACTIVE_STATUSES)
                ->whereBetween('reserved_for', [$slotStart, $slotEnd])
                ->sum('party_size');

            if (($bookedCovers + $partySize) > $settings->max_covers_per_slot) {
                throw ValidationException::withMessages([
                    'reserved_for' => 'Não há lugares disponíveis neste horário. Escolha outro horário ou entre na fila de espera.',
                ]);
            }

            $status = $settings->auto_confirm ? 'confirmed' : 'pending';

            return TableReservation::withoutGlobalScopes()->create([
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'customer_id' => $customerId,
                'code' => $this->generateUniqueCode(),
                'guest_name' => mb_substr(trim($guestName), 0, 120),
                'guest_phone' => mb_substr(preg_replace('/\D/', '', $guestPhone) ?: trim($guestPhone), 0, 30),
                'party_size' => $partySize,
                'reserved_for' => $reservedFor,
                'status' => $status,
                'notes' => $notes ? mb_substr(trim($notes), 0, 500) : null,
                'confirmed_at' => $status === 'confirmed' ? now() : null,
            ]);
        });
    }

    /**
     * Senta a reserva numa mesa do salão e opcionalmente já abre a comanda (integração M-PDV-1).
     */
    public function seatReservation(
        TableReservation $reservation,
        ?RestaurantTable $table = null,
        bool $openTab = false,
        ?int $attendantId = null,
    ): array {
        return DB::transaction(function () use ($reservation, $table, $openTab, $attendantId) {
            if ($table && ((int) $table->company_id !== (int) $reservation->company_id || (int) $table->branch_id !== (int) $reservation->branch_id)) {
                throw ValidationException::withMessages(['table' => 'Mesa não pertence a esta filial.']);
            }

            $reservation->update([
                'restaurant_table_id' => $table?->id,
                'status' => 'seated',
                'seated_at' => now(),
            ]);

            $tab = null;
            if ($openTab && $table) {
                $tab = $this->findOrOpenTab($table, $reservation->guest_name, $attendantId);
            }

            return ['reservation' => $reservation->refresh(), 'tab' => $tab];
        });
    }

    public function joinWaitlist(Branch $branch, string $guestName, string $guestPhone, int $partySize): TableWaitlistEntry
    {
        $settings = $this->settingsFor($branch);
        if (! $settings->waitlist_enabled) {
            throw ValidationException::withMessages(['branch' => 'Fila de espera não está habilitada nesta filial.']);
        }

        if ($partySize < 1 || $partySize > $settings->max_party_size) {
            throw ValidationException::withMessages([
                'party_size' => "Número de pessoas deve estar entre 1 e {$settings->max_party_size}.",
            ]);
        }

        return DB::transaction(function () use ($branch, $guestName, $guestPhone, $partySize) {
            $nextPos = ((int) TableWaitlistEntry::withoutGlobalScopes()
                ->where('company_id', $branch->company_id)
                ->where('branch_id', $branch->id)
                ->whereIn('status', TableWaitlistEntry::OPEN_STATUSES)
                ->max('position')) + 1;

            return TableWaitlistEntry::withoutGlobalScopes()->create([
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'guest_name' => mb_substr(trim($guestName), 0, 120),
                'guest_phone' => mb_substr(preg_replace('/\D/', '', $guestPhone) ?: trim($guestPhone), 0, 30),
                'party_size' => $partySize,
                'position' => $nextPos,
                'estimated_wait_minutes' => max(10, $nextPos * 10),
                'status' => 'waiting',
            ]);
        });
    }

    public function notifyWaitlistEntry(TableWaitlistEntry $entry): TableWaitlistEntry
    {
        $entry->update([
            'status' => 'notified',
            'notified_at' => now(),
        ]);

        return $entry->refresh();
    }

    /** Tira a pessoa da fila (desistiu ou foi removida) e fecha o buraco que ela deixou. */
    public function removeWaitlistEntry(TableWaitlistEntry $entry): TableWaitlistEntry
    {
        DB::transaction(function () use ($entry) {
            $entry->update(['status' => 'cancelled']);
            $this->compactWaitlist((int) $entry->company_id, (int) $entry->branch_id);
        });

        return $entry->refresh();
    }

    /**
     * Renumera a fila aberta da filial (1, 2, 3...) pela ordem de chegada e refaz a estimativa de espera,
     * para a posição mostrada ao cliente não ficar com buracos depois de alguém sentar ou desistir.
     */
    public function compactWaitlist(int $companyId, int $branchId): void
    {
        $open = TableWaitlistEntry::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId)
            ->whereIn('status', TableWaitlistEntry::OPEN_STATUSES)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        foreach ($open->values() as $index => $row) {
            $position = $index + 1;
            $estimate = max(10, $position * 10);

            if ((int) $row->position !== $position || (int) $row->estimated_wait_minutes !== $estimate) {
                $row->update(['position' => $position, 'estimated_wait_minutes' => $estimate]);
            }
        }
    }

    /** Reserva ainda não sentada que já passou da tolerância de atraso da filial. */
    public function isPastHold(TableReservation $reservation, BranchReservationSetting $settings): bool
    {
        return in_array($reservation->status, ['pending', 'confirmed'], true)
            && $reservation->reserved_for !== null
            && $reservation->reserved_for->copy()->addMinutes((int) $settings->hold_minutes)->isPast();
    }

    public function seatWaitlistEntry(
        TableWaitlistEntry $entry,
        ?RestaurantTable $table = null,
        bool $openTab = false,
        ?int $attendantId = null,
    ): array {
        return DB::transaction(function () use ($entry, $table, $openTab, $attendantId) {
            if ($table && ((int) $table->company_id !== (int) $entry->company_id || (int) $table->branch_id !== (int) $entry->branch_id)) {
                throw ValidationException::withMessages(['table' => 'Mesa não pertence a esta filial.']);
            }

            $entry->update([
                'restaurant_table_id' => $table?->id,
                'status' => 'seated',
                'seated_at' => now(),
            ]);

            $tab = null;
            if ($openTab && $table) {
                $tab = $this->findOrOpenTab($table, $entry->guest_name, $attendantId);
            }

            $this->compactWaitlist((int) $entry->company_id, (int) $entry->branch_id);

            return ['entry' => $entry->refresh(), 'tab' => $tab];
        });
    }

    private function findOrOpenTab(RestaurantTable $table, string $guestName, ?int $attendantId): Order
    {
        $existing = Order::withoutGlobalScopes()
            ->where('company_id', $table->company_id)
            ->where('branch_id', $table->branch_id)
            ->where('restaurant_table_id', $table->id)
            ->where('is_open_tab', true)
            ->whereNotIn('status', ['cancelled', 'refunded', 'delivered'])
            ->first();

        if ($existing) {
            return $existing;
        }

        return Order::withoutGlobalScopes()->create([
            'company_id' => $table->company_id,
            'branch_id' => $table->branch_id,
            'restaurant_table_id' => $table->id,
            'attendant_id' => $attendantId,
            'is_open_tab' => true,
            'tab_label' => "Mesa {$table->number} · {$guestName}",
            'order_type' => 'pdv',
            'channel' => 'pdv',
            'status' => 'pending',
            'payment_method' => 'cash',
            'subtotal' => 0,
            'delivery_fee' => 0,
            'discount' => 0,
            'total' => 0,
            'fee' => 0,
            'net_value' => 0,
            'notes' => '',
        ]);
    }

    private function generateUniqueCode(): string
    {
        do {
            $code = 'R'.Str::upper(Str::random(7));
        } while (TableReservation::withoutGlobalScopes()->where('code', $code)->exists());

        return $code;
    }
}
