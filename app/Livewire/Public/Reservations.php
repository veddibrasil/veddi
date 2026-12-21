<?php

namespace App\Livewire\Public;

use App\Models\Branch;
use App\Models\BranchReservationSetting;
use App\Models\Company;
use App\Services\Reservations\ReservationService;
use App\Support\CompanyFeature;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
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

    public ?int $waitlistEstimate = null;

    /** Resumo da última reserva ("sex, 22/12 às 19:30 · 4 pessoas") e se ainda aguarda o restaurante. */
    public ?string $confirmationSummary = null;

    public bool $confirmationPending = false;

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

        $this->mode = $this->defaultMode();
    }

    public function updatedBranchId(): void
    {
        $this->resetResult();
        $this->resetErrorBag();
        $this->mode = $this->defaultMode();
    }

    /** Filial só com fila de espera abre direto nela. */
    private function defaultMode(): string
    {
        $settings = $this->branchId
            ? BranchReservationSetting::withoutGlobalScopes()
                ->where('company_id', $this->storeCompany->id)
                ->where('branch_id', $this->branchId)
                ->first()
            : null;

        return $settings && ! $settings->reservations_enabled && $settings->waitlist_enabled ? 'waitlist' : 'reservation';
    }

    public function updatedMode(): void
    {
        $this->resetResult();
        $this->resetErrorBag();
    }

    public function newRequest(): void
    {
        $this->resetResult();
    }

    private function resetResult(): void
    {
        $this->reset('confirmationCode', 'confirmationSummary', 'confirmationPending', 'waitlistPosition', 'waitlistEstimate');
    }

    /** O service responde com chaves de API (reserved_for, party_size); o formulário usa as propriedades do componente. */
    private function mapServiceErrors(\Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (ValidationException $e) {
            $map = ['reserved_for' => 'reservedDate', 'party_size' => 'partySize', 'branch' => 'branchId'];
            $errors = [];
            foreach ($e->errors() as $key => $messages) {
                $errors[$map[$key] ?? $key] = $messages;
            }

            throw ValidationException::withMessages($errors);
        }
    }

    /** Página pública sem login: limita pedidos por IP para não encher a agenda/fila de spam. */
    private function throttle(): void
    {
        $key = 'public-reservation:'.$this->storeCompany->id.':'.request()->ip();
        if (RateLimiter::tooManyAttempts($key, 6)) {
            throw ValidationException::withMessages([
                'guestName' => 'Muitas tentativas seguidas. Aguarde alguns minutos ou ligue para o restaurante.',
            ]);
        }
        RateLimiter::hit($key, 600);
    }

    public function submitReservation(ReservationService $service): void
    {
        $this->throttle();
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
        $partySize = $this->partySize;
        $reservation = $this->mapServiceErrors(fn () => $service->createReservation(
            $branch,
            $this->guestName,
            $this->guestPhone,
            $this->partySize,
            $reservedFor,
            $this->notes ?: null,
        ));

        $this->confirmationCode = $reservation->code;
        $this->confirmationPending = $reservation->status === 'pending';
        $this->confirmationSummary = $reservedFor->locale('pt_BR')->isoFormat('ddd, DD/MM [às] HH:mm').' · '.$partySize.($partySize === 1 ? ' pessoa' : ' pessoas');
        $this->reset('guestName', 'guestPhone', 'notes');
    }

    public function submitWaitlist(ReservationService $service): void
    {
        $this->throttle();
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

        $entry = $this->mapServiceErrors(fn () => $service->joinWaitlist($branch, $this->guestName, $this->guestPhone, $this->partySize));
        $this->waitlistPosition = $entry->position;
        $this->waitlistEstimate = $entry->estimated_wait_minutes;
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
