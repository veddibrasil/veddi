<?php

namespace App\Services\Finance\Accountant;

use App\Exceptions\Finance\FinanceException;
use App\Models\BankStatementImport;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Models\FinancePeriodClose;
use App\Models\FinancePeriodCloseLog;
use App\Models\TaxEstimate;
use App\Models\TaxProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Fechamento e reabertura de mês (docs/plano-modulo-financeiro.md §11.4). Mês fechado bloqueia
 * qualquer lançamento ou baixa nele (FinanceLedger::assertMonthOpen); reabrir exige motivo e fica na trilha.
 */
class PeriodCloseService
{
    /**
     * Situação do mês e checklist. `blocking` impede o fechamento; as demais pendências
     * só fecham com confirmação explícita.
     *
     * @return array{month:string, closed:bool, ended:bool, items:list<array{key:string,label:string,ok:bool,blocking:bool,detail:?string}>, pending:list<string>}
     */
    public function status(Company $company, CarbonImmutable $month): array
    {
        $month = $month->startOfMonth();
        $end = $month->endOfMonth()->startOfDay();
        $ended = $end->lt(CarbonImmutable::today());

        $items = [[
            'key' => 'month_ended', 'label' => 'O mês já terminou', 'ok' => $ended, 'blocking' => true,
            'detail' => $ended ? null : 'Só é possível fechar depois do último dia do mês.',
        ]];

        $items[] = $this->statementsItem($company, $month, $end);
        $items[] = $this->unmatchedItem($company, $month, $end);

        if (($taxItem = $this->taxItem($company, $month)) !== null) {
            $items[] = $taxItem;
        }

        $closed = FinancePeriodClose::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereDate('month', $month->toDateString())
            ->first()?->isClosed() ?? false;

        return [
            'month' => $month->toDateString(),
            'closed' => $closed,
            'ended' => $ended,
            'items' => $items,
            'pending' => array_values(array_map(fn ($i) => $i['key'], array_filter($items, fn ($i) => ! $i['ok']))),
        ];
    }

    public function close(Company $company, CarbonImmutable $month, User $user, bool $acceptPending = false): FinancePeriodClose
    {
        $month = $month->startOfMonth();

        return DB::transaction(function () use ($company, $month, $user, $acceptPending) {
            // Trava a linha do mês (ou a cria) para duas pessoas não fecharem ao mesmo tempo.
            // whereDate: o SQLite grava `date` com hora e a busca exata pela string não acharia a linha.
            $close = FinancePeriodClose::withoutGlobalScopes()->lockForUpdate()
                ->where('company_id', $company->id)->whereDate('month', $month->toDateString())->first()
                ?? new FinancePeriodClose(['company_id' => $company->id, 'month' => $month->toDateString()]);

            if ($close->exists && $close->isClosed()) {
                throw new FinanceException('Este mês já está fechado.');
            }

            $status = $this->status($company, $month);

            foreach ($status['items'] as $item) {
                if (! $item['ok'] && $item['blocking']) {
                    throw new FinanceException($item['detail'] ?: $item['label']);
                }
            }

            if ($status['pending'] !== [] && ! $acceptPending) {
                throw new FinanceException('Há pendências no checklist do mês. Resolva ou confirme o fechamento mesmo assim.');
            }

            $close->fill([
                'closed_by' => $user->id,
                'closed_at' => now(),
                // reopened_at nulo: isClosed() compara os dois horários e empataria no mesmo segundo.
                'reopened_by' => null,
                'reopened_at' => null,
                'reason' => null,
            ])->save();

            $this->log($company, $month, 'close', $user, null, $status['pending']);

            return $close;
        });
    }

    public function reopen(Company $company, CarbonImmutable $month, User $user, string $reason): FinancePeriodClose
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 5) {
            throw new FinanceException('Informe o motivo da reabertura.');
        }

        $month = $month->startOfMonth();

        return DB::transaction(function () use ($company, $month, $user, $reason) {
            $close = FinancePeriodClose::withoutGlobalScopes()->lockForUpdate()
                ->where('company_id', $company->id)->whereDate('month', $month->toDateString())->first();

            if (! $close || ! $close->isClosed()) {
                throw new FinanceException('Este mês não está fechado.');
            }

            $close->update(['reopened_by' => $user->id, 'reopened_at' => now(), 'reason' => mb_substr($reason, 0, 255)]);
            $this->log($company, $month, 'reopen', $user, $reason, []);

            return $close;
        });
    }

    private function statementsItem(Company $company, CarbonImmutable $month, CarbonImmutable $end): array
    {
        $accounts = FinanceAccount::withoutGlobalScopes()->where('company_id', $company->id)->where('type', 'bank')->where('active', true)->get();
        $missing = [];

        foreach ($accounts as $account) {
            $covered = BankStatementImport::withoutGlobalScopes()->where('company_id', $company->id)->where('account_id', $account->id)
                ->whereDate('period_end', '>=', $end->toDateString())->exists();

            if (! $covered) {
                $missing[] = $account->name;
            }
        }

        return [
            'key' => 'statements', 'label' => 'Extratos importados até o último dia do mês', 'ok' => $missing === [], 'blocking' => false,
            'detail' => $missing === [] ? null : 'Sem extrato até '.$end->format('d/m/Y').': '.implode(', ', $missing).'.',
        ];
    }

    private function unmatchedItem(Company $company, CarbonImmutable $month, CarbonImmutable $end): array
    {
        $count = BankTransaction::withoutGlobalScopes()->where('company_id', $company->id)->where('status', 'unmatched')
            ->whereDate('posted_at', '>=', $month->toDateString())->whereDate('posted_at', '<=', $end->toDateString())->count();

        return [
            'key' => 'unmatched', 'label' => 'Nenhuma linha de extrato não identificada', 'ok' => $count === 0, 'blocking' => false,
            'detail' => $count === 0 ? null : "{$count} linha(s) do extrato sem lançamento ligado.",
        ];
    }

    /** Só aparece quando a empresa já abriu a tela de impostos (há perfil tributário). */
    private function taxItem(Company $company, CarbonImmutable $month): ?array
    {
        $profiles = TaxProfile::withoutGlobalScopes()->where('company_id', $company->id)->get();

        if ($profiles->isEmpty()) {
            return null;
        }

        $provision = (bool) $company->financeSetting('tax.provision', false);
        $missing = [];

        foreach ($profiles as $profile) {
            $estimate = TaxEstimate::withoutGlobalScopes()->where('company_id', $company->id)->where('tax_profile_id', $profile->id)
                ->whereDate('month', $month->toDateString())->first();

            if (! $estimate || ($provision && $estimate->entry_id === null && (int) round(((float) $estimate->estimated_amount) * 100) > 0)) {
                $missing[] = $profile->name ?: $profile->cnpj_root;
            }
        }

        return [
            'key' => 'tax', 'label' => 'Imposto do mês estimado e lançado', 'ok' => $missing === [], 'blocking' => false,
            'detail' => $missing === [] ? null : 'Sem estimativa ou título do imposto: '.implode(', ', $missing).'.',
        ];
    }

    private function log(Company $company, CarbonImmutable $month, string $action, User $user, ?string $reason, array $pending): void
    {
        FinancePeriodCloseLog::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'month' => $month->toDateString(), 'action' => $action,
            'user_id' => $user->id, 'reason' => $reason ? mb_substr($reason, 0, 255) : null, 'pending' => $pending ?: null,
        ]);
    }
}
