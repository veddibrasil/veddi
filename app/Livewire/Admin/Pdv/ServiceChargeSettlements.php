<?php

namespace App\Livewire\Admin\Pdv;

use App\Models\Branch;
use App\Models\ServiceChargePayoutRule;
use App\Models\ServiceChargeSettlement;
use App\Models\ServiceChargeSettlementLine;
use App\Services\Pdv\ServiceChargeDistributionService;
use App\Support\Money;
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

    public ?int $adjustLineId = null;

    public string $adjustAmount = '';

    public string $adjustReason = '';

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

        try {
            $start = Carbon::parse($this->periodStart);
            $end = Carbon::parse($this->periodEnd);
        } catch (\Throwable) {
            $this->addError('periodStart', 'Informe o início e o fim do período.');

            return;
        }
        if ($end->lessThan($start)) {
            $this->addError('periodEnd', 'O fim do período deve ser posterior ao início.');

            return;
        }

        $service->createDraft($branch, $start, $end);
        session()->flash('status', 'Rascunho de acerto gerado. Confira os valores e feche quando estiver certo.');
    }

    public function discardDraft(int $settlementId): void
    {
        $this->authorizeAccess();
        $company = app('current.company');
        $settlement = ServiceChargeSettlement::query()
            ->where('company_id', $company->id)
            ->where('status', 'draft')
            ->findOrFail($settlementId);

        abort_unless(auth()->user()->canAccessBranch($company, (int) $settlement->branch_id), 403);

        $settlement->lines()->delete();
        $settlement->delete();
        session()->flash('status', 'Rascunho descartado.');
    }

    public function startAdjust(int $lineId): void
    {
        $this->authorizeAccess();
        $line = $this->draftLine($lineId);

        $this->resetValidation();
        $this->adjustLineId = $line->id;
        $this->adjustAmount = $line->adjusted_cents !== 0 ? number_format($line->adjusted_cents / 100, 2, ',', '') : '';
        $this->adjustReason = (string) $line->adjustment_reason;
    }

    public function cancelAdjust(): void
    {
        $this->reset('adjustLineId', 'adjustAmount', 'adjustReason');
        $this->resetValidation();
    }

    public function saveAdjust(ServiceChargeDistributionService $service): void
    {
        $this->authorizeAccess();
        abort_unless($this->adjustLineId, 404);
        $line = $this->draftLine($this->adjustLineId);

        $this->validate([
            'adjustAmount' => ['required', 'string', 'max:20'],
            'adjustReason' => ['nullable', 'string', 'max:255'],
        ], [], ['adjustAmount' => 'ajuste', 'adjustReason' => 'motivo']);

        try {
            $delta = Money::toCents($this->adjustAmount);
        } catch (\InvalidArgumentException) {
            $this->addError('adjustAmount', 'Informe um valor como 5,00 ou -5,00.');

            return;
        }

        $service->adjustLine($line, $delta, $this->adjustReason);
        $this->cancelAdjust();
        session()->flash('status', 'Ajuste salvo. O acerto continua em rascunho.');
    }

    /** Linha de rascunho da empresa e de filial que o usuário pode acessar; senão 404/403. */
    private function draftLine(int $lineId): ServiceChargeSettlementLine
    {
        $company = app('current.company');
        $line = ServiceChargeSettlementLine::query()
            ->where('company_id', $company->id)
            ->with('settlement')
            ->findOrFail($lineId);

        abort_unless($line->settlement && (int) $line->settlement->company_id === (int) $company->id, 404);
        abort_unless(auth()->user()->canAccessBranch($company, (int) $line->settlement->branch_id), 403);
        abort_unless($line->settlement->status === 'draft', 422);

        return $line;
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

        try {
            $preview = $branch
                ? $service->preview($branch, Carbon::parse($this->periodStart), Carbon::parse($this->periodEnd))
                : null;
        } catch (\Throwable) {
            $preview = null;
        }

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
