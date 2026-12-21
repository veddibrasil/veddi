<?php

namespace App\Livewire\Admin\Reservations;

use App\Models\Branch;
use App\Models\RestaurantTable;
use App\Models\TableReservation;
use App\Models\TableWaitlistEntry;
use App\Services\Reservations\ReservationService;
use App\Support\CompanyFeature;
use Livewire\Attributes\Url;
use Livewire\Component;

class Index extends Component
{
    #[Url(as: 'branch')]
    public ?int $branchId = null;

    public bool $reservationsEnabled = false;

    public bool $waitlistEnabled = false;

    public int $maxPartySize = 12;

    public int $maxCoversPerSlot = 40;

    public int $slotIntervalMinutes = 30;

    public int $holdMinutes = 15;

    public bool $autoConfirm = true;

    public array $selectedTableByReservation = [];

    public array $selectedTableByWaitlist = [];

    public function mount(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless($company && CompanyFeature::enabled('reservations', $company->id), 404);
        $this->authorizeView();

        $locked = auth()->user()?->lockedBranchId($company);
        $this->branchId = $locked ?? $this->branchId ?? $company->branches()->where('active', true)->value('id');
        $this->loadSettings();
    }

    public function updatedBranchId(): void
    {
        $this->loadSettings();
    }

    public function saveSettings(ReservationService $service): void
    {
        $this->authorizeManage();
        $branch = $this->resolveBranch();
        abort_unless($branch, 404);

        $validated = $this->validate([
            'reservationsEnabled' => ['boolean'],
            'waitlistEnabled' => ['boolean'],
            'maxPartySize' => ['required', 'integer', 'min:1', 'max:100'],
            'maxCoversPerSlot' => ['required', 'integer', 'min:1', 'max:500'],
            'slotIntervalMinutes' => ['required', 'integer', 'min:15', 'max:180'],
            'holdMinutes' => ['required', 'integer', 'min:5', 'max:120'],
            'autoConfirm' => ['boolean'],
        ]);

        $service->settingsFor($branch)->update([
            'reservations_enabled' => $validated['reservationsEnabled'],
            'waitlist_enabled' => $validated['waitlistEnabled'],
            'max_party_size' => $validated['maxPartySize'],
            'max_covers_per_slot' => $validated['maxCoversPerSlot'],
            'slot_interval_minutes' => $validated['slotIntervalMinutes'],
            'hold_minutes' => $validated['holdMinutes'],
            'auto_confirm' => $validated['autoConfirm'],
        ]);

        session()->flash('status', 'Configurações de reservas salvas.');
    }

    public function confirmReservation(int $id): void
    {
        $this->authorizeManage();
        $res = TableReservation::query()->where('company_id', app('current.company')->id)->findOrFail($id);
        $res->update(['status' => 'confirmed', 'confirmed_at' => now()]);
        session()->flash('status', "Reserva {$res->code} confirmada.");
    }

    public function seatReservation(int $id, bool $openTab, ReservationService $service): void
    {
        $this->authorizeManage();
        $company = app('current.company');
        $res = TableReservation::query()->where('company_id', $company->id)->findOrFail($id);
        $tableId = $this->selectedTableByReservation[$id] ?? null;
        $table = $tableId ? RestaurantTable::query()->where('company_id', $company->id)->where('branch_id', $res->branch_id)->find($tableId) : null;

        $service->seatReservation($res, $table, $openTab, auth()->id());
        session()->flash('status', "Reserva {$res->code} alocada no salão.");
    }

    public function cancelReservation(int $id, string $status = 'cancelled'): void
    {
        $this->authorizeManage();
        $res = TableReservation::query()->where('company_id', app('current.company')->id)->findOrFail($id);
        $res->update(['status' => in_array($status, ['cancelled', 'no_show'], true) ? $status : 'cancelled']);
    }

    public function notifyNext(int $id, ReservationService $service): void
    {
        $this->authorizeManage();
        $entry = TableWaitlistEntry::query()->where('company_id', app('current.company')->id)->findOrFail($id);
        $service->notifyWaitlistEntry($entry);
        session()->flash('status', "{$entry->guest_name} chamado(a) para a mesa.");
    }

    public function seatWaitlist(int $id, bool $openTab, ReservationService $service): void
    {
        $this->authorizeManage();
        $company = app('current.company');
        $entry = TableWaitlistEntry::query()->where('company_id', $company->id)->findOrFail($id);
        $tableId = $this->selectedTableByWaitlist[$id] ?? null;
        $table = $tableId ? RestaurantTable::query()->where('company_id', $company->id)->where('branch_id', $entry->branch_id)->find($tableId) : null;

        $service->seatWaitlistEntry($entry, $table, $openTab, auth()->id());
        session()->flash('status', "{$entry->guest_name} sentado(a) no salão.");
    }

    private function loadSettings(): void
    {
        $branch = $this->resolveBranch();
        if (! $branch) {
            return;
        }
        $settings = app(ReservationService::class)->settingsFor($branch);
        $this->reservationsEnabled = (bool) $settings->reservations_enabled;
        $this->waitlistEnabled = (bool) $settings->waitlist_enabled;
        $this->maxPartySize = (int) $settings->max_party_size;
        $this->maxCoversPerSlot = (int) $settings->max_covers_per_slot;
        $this->slotIntervalMinutes = (int) $settings->slot_interval_minutes;
        $this->holdMinutes = (int) $settings->hold_minutes;
        $this->autoConfirm = (bool) $settings->auto_confirm;
    }

    private function resolveBranch(): ?Branch
    {
        $company = app('current.company');
        $locked = auth()->user()?->lockedBranchId($company);
        $id = $locked ?? $this->branchId;

        return $id ? Branch::withoutGlobalScopes()->where('company_id', $company->id)->find($id) : null;
    }

    private function authorizeView(): void
    {
        $user = auth()->user();
        $company = app('current.company');
        abort_unless($user->isSuperAdmin() || $user->hasPermission('orders.view', $company), 403);
    }

    private function authorizeManage(): void
    {
        $user = auth()->user();
        $company = app('current.company');
        abort_unless($user->isSuperAdmin() || $user->hasPermission('orders.update', $company), 403);
    }

    public function render()
    {
        $company = app('current.company');
        $branches = Branch::withoutGlobalScopes()->where('company_id', $company->id)->where('active', true)->orderBy('name')->get();
        $branch = $this->resolveBranch();

        $tables = $branch
            ? RestaurantTable::query()->where('company_id', $company->id)->where('branch_id', $branch->id)->where('active', true)->orderBy('number')->get()
            : collect();

        $reservations = $branch
            ? TableReservation::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->with('table')
                ->where('reserved_for', '>=', now()->startOfDay())
                ->orderBy('reserved_for')
                ->limit(100)
                ->get()
            : collect();

        $waitlist = $branch
            ? TableWaitlistEntry::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereIn('status', TableWaitlistEntry::OPEN_STATUSES)
                ->orderBy('position')
                ->get()
            : collect();

        return view('livewire.admin.reservations.index', [
            'company' => $company,
            'branches' => $branches,
            'branch' => $branch,
            'tables' => $tables,
            'reservations' => $reservations,
            'waitlist' => $waitlist,
        ])->layout('layouts.app', ['title' => 'Reservas e fila']);
    }
}
