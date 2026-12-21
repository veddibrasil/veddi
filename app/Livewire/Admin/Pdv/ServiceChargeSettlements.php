<?php

namespace App\Livewire\Admin\Pdv;

use App\Models\Branch;
use App\Models\ServiceChargePayoutRule;
use App\Models\ServiceChargeSettlement;
use App\Services\Pdv\ServiceChargeDistributionService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Url;
use Livewire\Component;

class ServiceChargeSettlements extends Component
{
    #[Url(as: 'branch')]
    public ?int $branchId = null;

    public string $periodStart = '';

    public string $periodEnd = '';

    public string $distributionMode = ServiceChargePayoutRule::MODE_BY_ATTENDANT;

    public string $houseRetentionPct = '0';

    public int $weightGarcom = 70;

    public int $weightCozinha = 20;

    public int $weightBar = 10;

    public bool $postToFinance = false;

    public function mount(): void
    {
        abort_unless(config('pdv.service_charge_split_enabled', true), 404);
        $this->authorizeAccess();

        $company = app('current.company');
        $locked = auth()->user()?->lockedBranchId($company);
        $this->branchId = $locked ?? $this->branchId ?? $company->branches()->where('active', true)->value('id');
        $this->periodStart = now()->startOfDay()->format('Y-m-d\TH:i');
        $this->periodEnd = now()->endOfDay()->format('Y-m-d\TH:i');
        $this->loadRule();
    }

    public function updatedBranchId(): void
    {
        $this->loadRule();
    }

    public function saveRule(ServiceChargeDistributionService $service): void
    {
        $this->authorizeAccess();
        $branch = $this->resolveBranch();
        abort_unless($branch, 404);

        $validated = $this->validate([
            'distributionMode' => ['required', Rule::in(array_keys(ServiceChargePayoutRule::MODES))],
            'houseRetentionPct' => ['required', 'numeric', 'min:0', 'max:100'],
            'weightGarcom' => ['required', 'integer', 'min:0', 'max:100'],
            'weightCozinha' => ['required', 'integer', 'min:0', 'max:100'],
            'weightBar' => ['required', 'integer', 'min:0', 'max:100'],
        ]);

        $rule = $service->ruleFor($branch);
        $rule->update([
            'distribution_mode' => $validated['distributionMode'],
            'house_retention_pct' => $validated['houseRetentionPct'],
            'role_weights' => [
                'garcom' => $validated['weightGarcom'],
                'cozinha' => $validated['weightCozinha'],
                'bar' => $validated['weightBar'],
            ],
        ]);

        session()->flash('status', 'Regra de rateio salva.');
    }

    public function generateSettlement(ServiceChargeDistributionService $service): void
    {
        $this->authorizeAccess();
        $branch = $this->resolveBranch();
        abort_unless($branch, 404);

        $start = Carbon::parse($this->periodStart);
        $end = Carbon::parse($this->periodEnd);
        if ($end->lessThan($start)) {
            $this->addError('periodEnd', 'O fim do período deve ser posterior ao início.');

            return;
        }

        $service->createDraft($branch, $start, $end);
        session()->flash('status', 'Prévia de acerto de gorjetas gerada.');
    }

    public function closeSettlement(int $settlementId, ServiceChargeDistributionService $service): void
    {
        $this->authorizeAccess();
        $company = app('current.company');
        $settlement = ServiceChargeSettlement::query()
            ->where('company_id', $company->id)
            ->findOrFail($settlementId);

        abort_unless(auth()->user()->canAccessBranch($company, (int) $settlement->branch_id), 403);

        $service->closeSettlement($settlement, auth()->user(), $this->postToFinance);
        session()->flash('status', 'Acerto de taxa de serviço fechado.');
    }

    private function loadRule(): void
    {
        $branch = $this->resolveBranch();
        if (! $branch) {
            return;
        }

        $rule = app(ServiceChargeDistributionService::class)->ruleFor($branch);
        $this->distributionMode = $rule->distribution_mode;
        $this->houseRetentionPct = (string) $rule->house_retention_pct;
        $weights = (array) ($rule->role_weights ?? []);
        $this->weightGarcom = (int) ($weights['garcom'] ?? 70);
        $this->weightCozinha = (int) ($weights['cozinha'] ?? 20);
        $this->weightBar = (int) ($weights['bar'] ?? 10);
    }

    private function resolveBranch(): ?Branch
    {
        $company = app('current.company');
        $locked = auth()->user()?->lockedBranchId($company);
        $id = $locked ?? $this->branchId;

        return $id ? Branch::withoutGlobalScopes()->where('company_id', $company->id)->find($id) : null;
    }

    private function authorizeAccess(): void
    {
        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless(
            $user && $company && (
                $user->isSuperAdmin()
                || $user->hasPermission('pdv.operate', $company)
                || $user->hasPermission('finance.manage', $company)
            ),
            403
        );
    }

    public function render(ServiceChargeDistributionService $service)
    {
        $company = app('current.company');
        $branches = Branch::withoutGlobalScopes()->where('company_id', $company->id)->where('active', true)->orderBy('name')->get();
        $branch = $this->resolveBranch();

        $preview = $branch
            ? $service->preview($branch, Carbon::parse($this->periodStart), Carbon::parse($this->periodEnd))
            : null;

        $settlements = $branch
            ? ServiceChargeSettlement::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->with('lines.user')
                ->latest('id')
                ->limit(15)
                ->get()
            : collect();

        return view('livewire.admin.pdv.service-charge-settlements', [
            'branches' => $branches,
            'branch' => $branch,
            'preview' => $preview,
            'settlements' => $settlements,
            'hasFinance' => $company->hasFinanceModule(),
        ])->layout('layouts.app', ['title' => 'Rateio de gorjetas']);
    }
}
