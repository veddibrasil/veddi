<?php

namespace App\Livewire\Admin\Pdv;

use App\Http\Middleware\CheckCompanyRole;
use App\Models\Branch;
use App\Models\BranchServiceCharge;
use App\Models\ServiceChargePayoutRule;
use App\Models\ServiceChargeSettlement;
use App\Models\ServiceChargeSettlementLine;
use App\Services\Pdv\ServiceChargeDistributionService;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

class ServiceChargeSettlements extends Component
{
    #[Url(as: 'branch')]
    public ?int $branchId = null;

    public bool $service_fee_enabled = false;

    public string $service_fee_type = 'percent';

    public string $service_fee_value = '0';

    public bool $couvert_enabled = false;

    public string $couvert_type = 'fixed';

    public string $couvert_value = '0';

    public string $periodStart = '';

    public string $periodEnd = '';

    public string $distributionMode = ServiceChargePayoutRule::MODE_BY_ATTENDANT;

    public string $houseRetentionPct = '0';

    public int $weightGarcom = 70;

    public int $weightCozinha = 20;

    public int $weightBar = 10;

    public bool $postToFinance = false;

    #[Locked]
    public ?int $adjustLineId = null;

    public string $adjustAmount = '';

    public string $adjustReason = '';

    public function mount(): void
    {
        $this->authorizeAccess();

        $company = app('current.company');
        $user = auth()->user();
        $locked = $user?->lockedBranchId($company);
        $requested = $locked ?? $this->branchId;

        $resolved = $requested
            ? Branch::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('active', true)
                ->find($requested)
            : null;

        if (! $resolved || ($user && ! $user->canAccessBranch($company, (int) $resolved->id))) {
            $resolved = Branch::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('active', true)
                ->when($locked, fn ($query, $id) => $query->whereKey($id))
                ->orderBy('name')
                ->first();
        }

        $this->branchId = $resolved?->id;
        $this->periodStart = now()->startOfDay()->format('Y-m-d\TH:i');
        $this->periodEnd = now()->endOfDay()->format('Y-m-d\TH:i');
        $this->loadBranchData();
    }

    public function updatedBranchId(): void
    {
        $company = app('current.company');
        $user = auth()->user();
        $locked = $user?->lockedBranchId($company);

        if ($locked !== null) {
            $this->branchId = $locked;
        }

        if (! $this->resolveBranch()) {
            $fallback = Branch::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('active', true)
                ->when($locked, fn ($query, $id) => $query->whereKey($id))
                ->orderBy('name')
                ->first();
            $this->branchId = $fallback?->id;
        }

        $this->cancelAdjust();
        $this->loadBranchData();
    }

    public function saveCharges(): void
    {
        $this->authorizeAccess();
        $branch = $this->resolveBranch();
        abort_unless($branch, 404);
        $this->authorizeSaveCharges($branch);

        $this->service_fee_value = self::normalizeDecimal($this->service_fee_value);
        $this->couvert_value = self::normalizeDecimal($this->couvert_value);

        $serviceMax = $this->service_fee_type === 'percent' ? 100 : 100000;
        $couvertMax = $this->couvert_type === 'percent' ? 100 : 100000;

        $this->validate([
            'service_fee_enabled' => ['boolean'],
            'service_fee_type' => ['required', 'in:fixed,percent'],
            'service_fee_value' => ['required', 'numeric', 'min:0', "max:{$serviceMax}"],
            'couvert_enabled' => ['boolean'],
            'couvert_type' => ['required', 'in:fixed,percent'],
            'couvert_value' => ['required', 'numeric', 'min:0', "max:{$couvertMax}"],
        ], [
            'service_fee_value.max' => $this->service_fee_type === 'percent' ? 'Percentual não pode exceder 100%.' : 'Valor muito alto.',
            'couvert_value.max' => $this->couvert_type === 'percent' ? 'Percentual não pode exceder 100%.' : 'Valor muito alto.',
        ]);

        BranchServiceCharge::updateOrCreate(
            ['branch_id' => $branch->id],
            [
                'company_id' => $branch->company_id,
                'service_fee_enabled' => $this->service_fee_enabled,
                'service_fee_type' => $this->service_fee_type,
                'service_fee_value' => (float) $this->service_fee_value,
                'couvert_enabled' => $this->couvert_enabled,
                'couvert_type' => $this->couvert_type,
                'couvert_value' => (float) $this->couvert_value,
            ]
        );

        Cache::forget("branches:company:{$branch->company_id}");

        session()->flash('status', 'Taxa de serviço e couvert salvos.');
    }

    public function saveRule(ServiceChargeDistributionService $service): void
    {
        $this->authorizeAccess();
        $branch = $this->resolveBranch();
        abort_unless($branch, 404);
        $this->authorizeSplitForBranch($branch);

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
        $this->authorizeSplitForBranch($branch);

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
            ->with('branch')
            ->findOrFail($settlementId);

        abort_unless(auth()->user()->canAccessBranch($company, (int) $settlement->branch_id), 403);
        abort_unless($settlement->branch !== null, 404);
        $this->authorizeSplitForBranch($settlement->branch);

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
            ->with('settlement.branch')
            ->findOrFail($lineId);

        abort_unless($line->settlement && (int) $line->settlement->company_id === (int) $company->id, 404);
        abort_unless(auth()->user()->canAccessBranch($company, (int) $line->settlement->branch_id), 403);
        abort_unless($line->settlement->branch !== null, 404);
        $this->authorizeSplitForBranch($line->settlement->branch);
        abort_unless($line->settlement->status === 'draft', 422);

        return $line;
    }

    public function closeSettlement(int $settlementId, ServiceChargeDistributionService $service): void
    {
        $this->authorizeAccess();
        $company = app('current.company');
        $settlement = ServiceChargeSettlement::query()
            ->where('company_id', $company->id)
            ->where('status', 'draft')
            ->with('branch')
            ->findOrFail($settlementId);

        abort_unless(auth()->user()->canAccessBranch($company, (int) $settlement->branch_id), 403);
        abort_unless($settlement->branch !== null, 404);
        $this->authorizeSplitForBranch($settlement->branch);

        $postToFinance = $this->postToFinance && $this->canPostToFinance($settlement->branch);
        $service->closeSettlement($settlement, auth()->user(), $postToFinance);
        session()->flash('status', 'Acerto de taxa de serviço fechado.');
    }

    private function loadBranchData(): void
    {
        $this->loadCharge();
        $this->loadRule();
    }

    private function loadCharge(): void
    {
        $branch = $this->resolveBranch();
        $charge = $branch
            ? BranchServiceCharge::query()->where('branch_id', $branch->id)->first()
            : null;

        if (! $charge) {
            $this->service_fee_enabled = false;
            $this->service_fee_type = 'percent';
            $this->service_fee_value = '0';
            $this->couvert_enabled = false;
            $this->couvert_type = 'fixed';
            $this->couvert_value = '0';

            return;
        }

        $this->service_fee_enabled = (bool) $charge->service_fee_enabled;
        $this->service_fee_type = (string) $charge->service_fee_type;
        $this->service_fee_value = (string) $charge->service_fee_value;
        $this->couvert_enabled = (bool) $charge->couvert_enabled;
        $this->couvert_type = (string) $charge->couvert_type;
        $this->couvert_value = (string) $charge->couvert_value;
    }

    private function loadRule(): void
    {
        $branch = $this->resolveBranch();
        if (! $branch || ! $this->splitEnabledForBranch($branch)) {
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
        $user = auth()->user();
        $locked = $user?->lockedBranchId($company);
        $id = $locked ?? $this->branchId;

        if (! $id) {
            return null;
        }

        $branch = Branch::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->find($id);

        if (! $branch) {
            return null;
        }

        if ($user && ! $user->canAccessBranch($company, (int) $branch->id)) {
            return null;
        }

        return $branch;
    }

    private function splitEnabledForBranch(Branch $branch): bool
    {
        $company = app()->bound('current.company') ? app('current.company') : null;

        return (bool) config('pdv.service_charge_split_enabled', true)
            && $company !== null
            && (bool) $company->pdv_module_enabled
            && $branch->hasModule('pdv');
    }

    private function authorizeSplitForBranch(Branch $branch): void
    {
        abort_unless(config('pdv.service_charge_split_enabled', true), 404);
        abort_unless($this->splitEnabledForBranch($branch), 403, 'O módulo PDV não está ativo nesta filial.');
    }

    private function canEditBranchCharges(Branch $branch): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        $company = app()->bound('current.company') ? app('current.company') : null;

        if ($user->isSuperAdmin()) {
            return $company === null || (bool) $company->pdv_module_enabled && $branch->hasModule('pdv');
        }

        return $company !== null
            && (int) $branch->company_id === (int) $company->id
            && (bool) $company->pdv_module_enabled
            && $branch->hasModule('pdv')
            && CheckCompanyRole::allows($user, $company, ['company_admin', 'branch_manager'])
            && $user->hasPermission('branches.update', $company)
            && $user->canAccessBranch($company, (int) $branch->id);
    }

    private function canPostToFinance(Branch $branch): bool
    {
        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;

        return $user !== null
            && $company !== null
            && $company->hasFinanceModule()
            && $branch->hasModule('finance')
            && ($user->isSuperAdmin() || $user->hasPermission('finance.manage', $company));
    }

    private function authorizeSaveCharges(Branch $branch): void
    {
        abort_unless($this->canEditBranchCharges($branch), 403);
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

    private static function normalizeDecimal(string $value): string
    {
        $trimmed = trim($value);

        if (preg_match('/^\d+,\d+$/', $trimmed)) {
            return str_replace(',', '.', $trimmed);
        }

        return $trimmed;
    }

    public function render(ServiceChargeDistributionService $service)
    {
        $company = app('current.company');
        $user = auth()->user();
        $locked = $user?->lockedBranchId($company);

        $branches = Branch::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->when($locked, fn ($query, $id) => $query->whereKey($id))
            ->orderBy('name')
            ->get();

        $branch = $this->resolveBranch();
        $splitFeatureEnabled = (bool) config('pdv.service_charge_split_enabled', true);
        $splitEnabled = $branch !== null && $this->splitEnabledForBranch($branch);
        $savedCharge = $branch
            ? BranchServiceCharge::query()->where('branch_id', $branch->id)->first()
            : null;

        try {
            $preview = $splitEnabled
                ? $service->preview($branch, Carbon::parse($this->periodStart), Carbon::parse($this->periodEnd))
                : null;
        } catch (\Throwable) {
            $preview = null;
        }

        $settlements = $splitEnabled
            ? ServiceChargeSettlement::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->with('lines.user')
                ->latest('id')
                ->limit(15)
                ->get()
            : collect();

        $canEditCharges = $branch ? $this->canEditBranchCharges($branch) : false;
        $canPostToFinance = $branch ? $this->canPostToFinance($branch) : false;
        $canViewBranch = $branch && $user && (
            $user->isSuperAdmin()
            || (CheckCompanyRole::allows($user, $company, ['company_admin', 'branch_manager'])
                && $user->canAccessBranch($company, (int) $branch->id)
                && ($user->hasPermission('branches.view', $company) || $user->hasPermission('branches.update', $company)))
        );

        $pageTitle = $splitFeatureEnabled ? 'Taxa de serviço e gorjetas' : 'Taxa de serviço e couvert';

        return view('livewire.admin.pdv.service-charge-settlements', [
            'branches' => $branches,
            'branch' => $branch,
            'savedCharge' => $savedCharge,
            'preview' => $preview,
            'settlements' => $settlements,
            'canPostToFinance' => $canPostToFinance,
            'canEditCharges' => $canEditCharges,
            'canViewBranch' => $canViewBranch,
            'splitEnabled' => $splitEnabled,
            'splitFeatureEnabled' => $splitFeatureEnabled,
            'pageTitle' => $pageTitle,
        ])->layout('layouts.app', ['title' => $pageTitle]);
    }
}
