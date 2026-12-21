<?php

namespace App\Services\Company;

use App\Models\Branch;
use App\Models\BranchModule;
use App\Models\Company;
use App\Models\CompanyModuleTrial;
use App\Models\CompanyNotification;
use App\Support\Modules\ModuleAccess;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Teste grátis de 14 dias por módulo (M-Plat-2, onda 4).
 * Decisão D5: ao fim dos 14 dias o teste expira automaticamente sem cobrar (a menos que
 * `plans.module_trial_auto_convert` seja explicitamente ativado).
 */
class ModuleTrialService
{
    public function __construct(
        private readonly BranchModuleService $branchModules,
        private readonly ModuleAccess $access,
    ) {}

    public function canStartTrial(Company $company, Branch $branch, string $module): bool
    {
        if (! config('plans.module_trial_enabled', true)) {
            return false;
        }

        if (! array_key_exists($module, AddonModulePricing::MODULES)) {
            return false;
        }

        if ((int) $branch->company_id !== (int) $company->id || ! $branch->active) {
            return false;
        }

        if ($this->access->has($branch, $module)) {
            return false;
        }

        if ($module === 'waiter' && ! $this->access->has($branch, 'pdv')) {
            return false;
        }

        return ! CompanyModuleTrial::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('module', $module)
            ->exists();
    }

    public function startTrial(Company $company, Branch $branch, string $module): CompanyModuleTrial
    {
        if (! config('plans.module_trial_enabled', true)) {
            throw new InvalidArgumentException('Teste grátis de módulos não está habilitado.');
        }

        if (! array_key_exists($module, AddonModulePricing::MODULES)) {
            throw new InvalidArgumentException("Módulo desconhecido: {$module}.");
        }

        if ((int) $branch->company_id !== (int) $company->id) {
            throw new InvalidArgumentException('A filial não pertence a esta empresa.');
        }

        if ($module === 'waiter' && ! $this->access->has($branch, 'pdv')) {
            throw new InvalidArgumentException('O módulo Garçom exige o módulo PDV ativo na filial.');
        }

        return DB::transaction(function () use ($company, $branch, $module) {
            $alreadyUsed = CompanyModuleTrial::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('module', $module)
                ->lockForUpdate()
                ->exists();

            if ($alreadyUsed) {
                throw new InvalidArgumentException('Esta empresa já utilizou o teste grátis deste módulo.');
            }

            if ($this->access->has($branch, $module)) {
                throw new InvalidArgumentException('Este módulo já está ativo nesta filial.');
            }

            $days = max(1, (int) config('plans.module_trial_days', 14));
            $startedAt = now();
            $endsAt = $startedAt->copy()->addDays($days);

            $this->branchModules->enable($branch, $module, complimentary: false);

            BranchModule::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->where('module', $module)
                ->update([
                    'trial_ends_at' => $endsAt,
                    'trial_converted_at' => null,
                    'trial_notice_sent_at' => null,
                ]);

            $this->access->flush();

            return CompanyModuleTrial::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'module' => $module,
                'started_at' => $startedAt,
                'ends_at' => $endsAt,
                'outcome' => CompanyModuleTrial::OUTCOME_ACTIVE,
            ]);
        });
    }

    public function cancelTrial(Company $company, Branch $branch, string $module): void
    {
        DB::transaction(function () use ($company, $branch, $module) {
            $bm = BranchModule::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->where('module', $module)
                ->whereNotNull('trial_ends_at')
                ->whereNull('trial_converted_at')
                ->first();

            if (! $bm) {
                return;
            }

            $this->branchModules->disable($branch, $module);

            CompanyModuleTrial::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('module', $module)
                ->where('outcome', CompanyModuleTrial::OUTCOME_ACTIVE)
                ->update(['outcome' => CompanyModuleTrial::OUTCOME_CANCELLED]);
        });
    }

    /**
     * Processa avisos D-3 e encerramento D0 de todos os testes grátis de módulos.
     *
     * @return array{notified: int, expired: int, converted: int}
     */
    public function processDueTrials(): array
    {
        $notified = 0;
        $expired = 0;
        $converted = 0;
        $autoConvert = (bool) config('plans.module_trial_auto_convert', false);

        // D-3: avisa 3 dias antes do fim do teste com valor exato.
        $dueNotice = BranchModule::withoutGlobalScopes()
            ->whereNotNull('trial_ends_at')
            ->whereNull('trial_converted_at')
            ->whereNull('trial_notice_sent_at')
            ->where('trial_ends_at', '>', now())
            ->where('trial_ends_at', '<=', now()->addDays(3))
            ->get();

        foreach ($dueNotice as $bm) {
            $label = AddonModulePricing::MODULES[$bm->module]['label'] ?? $bm->module;
            $price = number_format(AddonModulePricing::price($bm->module), 2, ',', '.');
            $endsFormatted = $bm->trial_ends_at->format('d/m/Y');

            CompanyNotification::create([
                'company_id' => $bm->company_id,
                'type' => 'module_trial_expiring',
                'is_admin_only' => true,
                'title' => "Teste grátis do {$label} termina em {$endsFormatted}",
                'subtitle' => $autoConvert
                    ? "Após o teste será cobrado R$ {$price}/mês. Cancele em Assinatura se não quiser continuar."
                    : "O acesso encerra em {$endsFormatted} sem cobrança. Contrate por R$ {$price}/mês em Assinatura.",
                'link' => route('admin.billing'),
            ]);

            $bm->update(['trial_notice_sent_at' => now()]);
            $notified++;
        }

        // D0: expira (D5 padrão) ou converte se explicitamente configurado.
        $dueEnd = BranchModule::withoutGlobalScopes()
            ->whereNotNull('trial_ends_at')
            ->whereNull('trial_converted_at')
            ->where('trial_ends_at', '<=', now())
            ->get();

        foreach ($dueEnd as $bm) {
            $branch = Branch::withoutGlobalScopes()->find($bm->branch_id);
            $label = AddonModulePricing::MODULES[$bm->module]['label'] ?? $bm->module;

            if ($autoConvert) {
                $bm->update(['trial_converted_at' => now()]);
                CompanyModuleTrial::withoutGlobalScopes()
                    ->where('company_id', $bm->company_id)
                    ->where('module', $bm->module)
                    ->update([
                        'outcome' => CompanyModuleTrial::OUTCOME_CONVERTED,
                        'converted_at' => now(),
                    ]);
                $converted++;

                continue;
            }

            if ($branch) {
                $this->branchModules->disable($branch, $bm->module);
            } else {
                $bm->delete();
            }

            CompanyModuleTrial::withoutGlobalScopes()
                ->where('company_id', $bm->company_id)
                ->where('module', $bm->module)
                ->where('outcome', CompanyModuleTrial::OUTCOME_ACTIVE)
                ->update(['outcome' => CompanyModuleTrial::OUTCOME_EXPIRED]);

            CompanyNotification::create([
                'company_id' => $bm->company_id,
                'type' => 'module_trial_expired',
                'is_admin_only' => true,
                'title' => "Teste grátis do {$label} encerrado",
                'subtitle' => 'Nenhuma cobrança foi feita. Você pode contratar o módulo em Assinatura quando quiser.',
                'link' => route('admin.billing'),
            ]);

            $expired++;
        }

        $this->access->flush();

        return compact('notified', 'expired', 'converted');
    }
}
