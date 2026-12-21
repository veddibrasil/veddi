<?php

namespace App\Livewire\Admin\Team;

use App\Models\Branch;
use App\Models\StaffShift;
use App\Models\StaffShiftCheckin;
use App\Services\Team\ShiftDemandForecastService;
use App\Services\Team\ShiftScheduleService;
use App\Support\CompanyFeature;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use Livewire\Component;

class Schedules extends Component
{
    #[Url(as: 'branch')]
    public ?int $branchId = null;

    public string $weekStart = '';

    public ?int $userId = null;

    public string $role = 'garcom';

    public string $shiftDate = '';

    public string $startsAt = '18:00';

    public string $endsAt = '23:00';

    public string $notes = '';

    public function mount(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless($company && CompanyFeature::enabled('team', $company->id), 404);
        $this->authorizeManage();

        $locked = auth()->user()?->lockedBranchId($company);
        $this->branchId = $locked ?? $this->branchId ?? $company->branches()->where('active', true)->value('id');
        $this->weekStart = now()->startOfWeek()->toDateString();
        $this->shiftDate = now()->toDateString();
    }

    public function updatedWeekStart(): void
    {
        try {
            $this->weekStart = Carbon::parse($this->weekStart)->startOfWeek()->toDateString();
        } catch (\Throwable) {
            $this->weekStart = now()->startOfWeek()->toDateString();
        }
    }

    public function shiftWeek(int $weeks): void
    {
        $this->weekStart = Carbon::parse($this->weekStart)->addWeeks($weeks)->startOfWeek()->toDateString();
    }

    public function thisWeek(): void
    {
        $this->weekStart = now()->startOfWeek()->toDateString();
    }

    public function addShift(ShiftScheduleService $service): void
    {
        $this->authorizeManage();
        $company = app('current.company');
        $branch = $this->resolveBranch();
        abort_unless($branch, 404);

        $validated = $this->validate([
            'userId' => ['required', 'integer'],
            'role' => ['required', 'string', 'max:40'],
            'shiftDate' => ['required', 'date'],
            'startsAt' => ['required', 'date_format:H:i'],
            'endsAt' => ['required', 'date_format:H:i'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $user = $company->users()->whereKey($validated['userId'])->firstOrFail();
        $service->schedule(
            $branch,
            $user,
            $validated['role'],
            $validated['shiftDate'],
            $validated['startsAt'],
            $validated['endsAt'],
            $validated['notes'] ?: null,
        );

        $this->notes = '';
        session()->flash('status', "Turno agendado para {$user->name}.");
    }

    public function deleteShift(int $id): void
    {
        $this->authorizeManage();
        StaffShift::query()->where('company_id', app('current.company')->id)->findOrFail($id)->delete();
        session()->flash('status', 'Escala removida.');
    }

    public function checkIn(int $userId, ShiftScheduleService $service, ?int $shiftId = null): void
    {
        $this->authorizeManage();
        $company = app('current.company');
        $branch = $this->resolveBranch();
        abort_unless($branch, 404);

        $user = $company->users()->whereKey($userId)->firstOrFail();
        $service->checkIn($branch, $user, auth()->id(), $shiftId);
        session()->flash('status', "Check-in registrado para {$user->name}.");
    }

    public function checkOut(int $checkinId, ShiftScheduleService $service): void
    {
        $this->authorizeManage();
        $checkin = StaffShiftCheckin::query()->where('company_id', app('current.company')->id)->findOrFail($checkinId);
        $service->checkOut($checkin);
        session()->flash('status', 'Check-out registrado.');
    }

    private function resolveBranch(): ?Branch
    {
        $company = app('current.company');
        $locked = auth()->user()?->lockedBranchId($company);
        $id = $locked ?? $this->branchId;

        return $id ? Branch::withoutGlobalScopes()->where('company_id', $company->id)->find($id) : null;
    }

    private function authorizeManage(): void
    {
        $user = auth()->user();
        $company = app('current.company');
        abort_unless($user->isSuperAdmin() || $user->hasPermission('users.manage', $company), 403);
    }

    public function render(ShiftDemandForecastService $forecast)
    {
        $company = app('current.company');
        $branches = Branch::withoutGlobalScopes()->where('company_id', $company->id)->where('active', true)->orderBy('name')->get();
        $branch = $this->resolveBranch();
        $members = $company->users()->orderBy('name')->get();

        $start = Carbon::parse($this->weekStart)->startOfDay();
        $end = $start->copy()->addDays(6)->endOfDay();

        $shifts = $branch
            ? StaffShift::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereBetween('shift_date', [$start->toDateString(), $end->toDateString()])
                ->with('user')
                ->orderBy('shift_date')
                ->orderBy('starts_at')
                ->get()
            : collect();

        $activeCheckins = $branch
            ? StaffShiftCheckin::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereNull('checked_out_at')
                ->with('user')
                ->get()
            : collect();

        $heatmap = $branch ? $forecast->heatmapFor($branch) : null;

        return view('livewire.admin.team.schedules', [
            'weekFrom' => $start,
            'weekTo' => $end,
            'branches' => $branches,
            'branch' => $branch,
            'members' => $members,
            'shifts' => $shifts,
            'activeCheckins' => $activeCheckins,
            'heatmap' => $heatmap,
        ])->layout('layouts.app', ['title' => 'Escalas da equipe']);
    }
}
