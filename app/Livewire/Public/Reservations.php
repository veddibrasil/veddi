<?php

namespace App\Livewire\Public;

use App\Models\Branch;
use App\Models\BranchReservationSetting;
use App\Models\Company;
use App\Services\Reservations\ReservationService;
use App\Support\CompanyFeature;
use Illuminate\Support\Carbon;
use Livewire\Component;

class Reservations extends Component
{
    public Company $storeCompany;

    public ?int $branchId = null;

    public string $mode = 'reservation';

    public string $guestName = '';

    public string $guestPhone = '';

    public int $partySize = 2;

    public string $reservedDate = '';

    public string $reservedTime = '19:30';

    public string $notes = '';

    public ?string $confirmationCode = null;

    public ?int $waitlistPosition = null;

    public function mount(string $company): void
    {
        $resolved = Company::query()->where('slug', $company)->where('active', true)->first();
        abort_unless($resolved && CompanyFeature::enabled('reservations', $resolved->id), 404);

        $this->storeCompany = $resolved;
        $this->reservedDate = now()->addDay()->toDateString();

        $enabledBranchIds = BranchReservationSetting::withoutGlobalScopes()
            ->where('company_id', $resolved->id)
            ->where(function ($q) {
                $q->where('reservations_enabled', true)->orWhere('waitlist_enabled', true);
            })
            ->pluck('branch_id');

        $this->branchId = Branch::withoutGlobalScopes()
            ->where('company_id', $resolved->id)
            ->where('active', true)
            ->whereIn('id', $enabledBranchIds)
            ->value('id');
    }

    public function submitReservation(ReservationService $service): void
    {
        $this->validate([
            'branchId' => ['required', 'integer'],
            'guestName' => ['required', 'string', 'min:2', 'max:120'],
            'guestPhone' => ['required', 'string', 'min:8', 'max:30'],
            'partySize' => ['required', 'integer', 'min:1', 'max:30'],
            'reservedDate' => ['required', 'date'],
            'reservedTime' => ['required', 'date_format:H:i'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $branch = Branch::withoutGlobalScopes()
            ->where('company_id', $this->storeCompany->id)
            ->where('active', true)
            ->findOrFail($this->branchId);

        $reservedFor = Carbon::parse("{$this->reservedDate} {$this->reservedTime}");
        $reservation = $service->createReservation(
            $branch,
            $this->guestName,
            $this->guestPhone,
            $this->partySize,
            $reservedFor,
            $this->notes ?: null,
        );

        $this->confirmationCode = $reservation->code;
        $this->reset('guestName', 'guestPhone', 'notes');
    }

    public function submitWaitlist(ReservationService $service): void
    {
        $this->validate([
            'branchId' => ['required', 'integer'],
            'guestName' => ['required', 'string', 'min:2', 'max:120'],
            'guestPhone' => ['required', 'string', 'min:8', 'max:30'],
            'partySize' => ['required', 'integer', 'min:1', 'max:30'],
        ]);

        $branch = Branch::withoutGlobalScopes()
            ->where('company_id', $this->storeCompany->id)
            ->where('active', true)
            ->findOrFail($this->branchId);

        $entry = $service->joinWaitlist($branch, $this->guestName, $this->guestPhone, $this->partySize);
        $this->waitlistPosition = $entry->position;
        $this->reset('guestName', 'guestPhone');
    }

    public function render()
    {
        $settingsByBranch = BranchReservationSetting::withoutGlobalScopes()
            ->where('company_id', $this->storeCompany->id)
            ->where(function ($q) {
                $q->where('reservations_enabled', true)->orWhere('waitlist_enabled', true);
            })
            ->get()
            ->keyBy('branch_id');

        $branches = Branch::withoutGlobalScopes()
            ->where('company_id', $this->storeCompany->id)
            ->where('active', true)
            ->whereIn('id', $settingsByBranch->keys())
            ->orderBy('name')
            ->get();

        $activeSettings = $this->branchId ? $settingsByBranch->get($this->branchId) : null;

        return view('livewire.public.reservations', [
            'company' => $this->storeCompany,
            'branches' => $branches,
            'activeSettings' => $activeSettings,
        ])->layout('layouts.table', ['title' => 'Reservas — '.$this->storeCompany->name]);
    }
}
