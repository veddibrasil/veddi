<?php

namespace App\Services\Finance;

use App\Enums\OrderChannel;
use App\Models\AcquirerFeeRule;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Models\FinanceEntry;
use App\Models\FinancePaymentPosting;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTerminal;
use App\Services\Payment\PaymentSplitCalculator;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Cada Payment pago vira receita por competência e recebível, somado no agregado do dia
 * (docs/plano-modulo-financeiro.md §6.1-6.3): um título `in` por dia x filial x conta x meio x
 * bandeira x parcelas x categoria de venda, com a taxa prevista no próprio título.
 *
 * - idempotente por Payment (`finance_payment_postings.payment_id`): webhook repetido ou retry não soma 2x;
 * - o agregado muda por diferença (+bruto/+taxa, -bruto/-taxa) sob lock da linha;
 * - estorno de agregado ainda sem baixa encolhe o título; já baixado vira título de saída "Estorno";
 * - empresa sem o módulo não grava nada; consultas usam company_id explícito (roda em job, sem tenant).
 */
class PaymentReceivableService
{
    /** Prazos padrão da maquininha sem regra de taxa cadastrada ([A CONFIRMAR], editáveis em acquirer_fee_rules). */
    private const DEFAULT_SETTLEMENT_DAYS = ['debit' => 1, 'credit' => 30, 'pix' => 1];

    public function __construct(
        private readonly FinanceLedger $ledger,
        private readonly FinanceSetupService $setup,
        private readonly TransactionService $transactions,
        private readonly PaymentSplitCalculator $splits = new PaymentSplitCalculator,
    ) {}

    public function post(Payment $payment): ?FinanceEntry
    {
        if ($payment->status !== 'paid' || ! $payment->order_id) {
            return null;
        }

        $order = Order::withoutGlobalScopes()->find($payment->order_id);
        $company = $order ? Company::withoutGlobalScopes()->find($order->company_id) : null;
        if (! $order || ! $company || ! $company->hasFinanceModule()) {
            return null;
        }

        $plan = $this->plan($company, $order, $payment);
        if ($plan === null) {
            return null;
        }

        // Crédito recebido parcelado vira uma parcela por mês; cada uma soma no agregado do mês dela.
        $parts = $this->installmentParts($plan);
        $first = null;
        foreach ($parts as $index => $part) {
            $ref = count($parts) === 1 ? "payment:{$payment->id}" : 'payment:'.$payment->id.':p'.($index + 1);
            $entry = $this->book($company, $ref, ['payment_id' => $payment->id, 'order_id' => $order->id], $part);
            $first ??= $entry;
        }

        return $first;
    }

    /** Pagamento deixou de estar pago (estorno, cancelamento): tira do agregado ou lança o estorno (todas as parcelas). */
    public function reverse(Payment $payment): void
    {
        $refs = FinancePaymentPosting::withoutGlobalScopes()
            ->where('payment_id', $payment->id)->whereNull('reversed_at')->orderBy('id')->pluck('ref');

        foreach ($refs as $ref) {
            $this->unbook($ref, ['payment_id' => $payment->id]);
        }
    }

    /**
     * Parcelas mensais de um crédito parcelado: bruto e taxa rateados sem perder centavo, 1ª no prazo da regra e
     * as demais um mês depois da anterior. Sem parcelamento mensal devolve o plano inteiro.
     *
     * @return list<array>
     */
    private function installmentParts(array $plan): array
    {
        $count = (int) ($plan['monthly_installments'] ?? 0);
        if ($count < 2 || $plan['gross'] < $count) {
            return [$plan];
        }

        $grosses = Money::split($plan['gross'], $count);
        $fees = Money::allocate($plan['fee'], $grosses);
        $firstDue = Carbon::parse($plan['due']);
        $parts = [];

        foreach ($grosses as $i => $gross) {
            $due = $firstDue->copy()->addMonthsNoOverflow($i);
            $parts[] = array_merge($plan, [
                'key' => $plan['key'].':p'.($i + 1).':'.$due->format('Ym'),
                'description' => $plan['description'].' · parcela '.($i + 1).'/'.$count,
                'gross' => $gross,
                'fee' => $fees[$i],
                'due' => $due->toDateString(),
            ]);
        }

        return $parts;
    }

    /**
     * Pedido de marketplace aceito (iFood, 99Food, Keeta não passam por Payment): a parte paga online vira
     * recebível do marketplace (comissão e ciclo de repasse configuráveis); a cobrada na entrega entra no caixa.
     */
    public function postOrder(Order $order): void
    {
        $channel = OrderChannel::tryFrom((string) $order->channel);
        if (! $channel?->isMarketplace() || ! $order->branch_id || ! in_array($order->status, Order::CONFIRMED_STATUSES, true)) {
            return;
        }

        $company = Company::withoutGlobalScopes()->find($order->company_id);
        if (! $company || ! $company->hasFinanceModule()) {
            return;
        }

        foreach ($this->marketplacePlans($company, $order, $channel) as $part => $plan) {
            $this->book($company, "order:{$order->id}:{$part}", ['order_id' => $order->id], $plan);
        }
    }

    /** Pedido de marketplace cancelado/estornado: desfaz as duas partes. */
    public function reverseOrder(Order $order): void
    {
        foreach (['mkt', 'cod'] as $part) {
            $this->unbook("order:{$order->id}:{$part}", ['order_id' => $order->id]);
        }
    }

    /** Soma o plano no agregado do dia (idempotente por `ref`) e baixa na hora o que já entrou no caixa. */
    private function book(Company $company, string $ref, array $origin, array $plan): ?FinanceEntry
    {
        return DB::transaction(function () use ($company, $ref, $origin, $plan) {
            $posting = FinancePaymentPosting::withoutGlobalScopes()->where('ref', $ref)->lockForUpdate()->first();
            if ($posting && ! $posting->reversed_at) {
                return FinanceEntry::withoutGlobalScopes()->find($posting->entry_id);
            }

            $entry = FinanceEntry::withoutGlobalScopes()
                ->where('company_id', $company->id)->where('source_type', 'daily_receivable')->where('source_key', $plan['key'])
                ->lockForUpdate()->first();

            if ($entry) {
                $entry = $this->ledger->resizeEntry(
                    $entry,
                    Money::toCents($entry->amount) + $plan['gross'],
                    Money::toCents($entry->expected_fee) + $plan['fee'],
                );
            } else {
                $entry = $this->ledger->createEntry($company, [
                    'direction' => 'in',
                    'description' => $plan['description'],
                    'amount' => $plan['gross'],
                    'competence_date' => $plan['competence'],
                    'due_date' => $plan['due'],
                    'branch_id' => $plan['branch_id'],
                    'category_id' => $plan['category_id'],
                    'account_id' => $plan['account']->id,
                    'source_type' => 'daily_receivable',
                    'source_key' => $plan['key'],
                    'expected_fee' => $plan['fee'],
                    'expected_net' => $plan['gross'] - $plan['fee'],
                ]);
            }

            if ($plan['fee_missing'] && ! data_get($entry->meta, 'fee_rule_missing')) {
                $entry->update(['meta' => array_merge((array) $entry->meta, ['fee_rule_missing' => true])]);
            }

            FinancePaymentPosting::withoutGlobalScopes()->updateOrCreate(
                ['ref' => $ref],
                $origin + [
                    'company_id' => $company->id,
                    'entry_id' => $entry->id,
                    'gross' => Money::toDecimal($plan['gross']),
                    'fee' => Money::toDecimal($plan['fee']),
                    'reversed_at' => null,
                    'refund_entry_id' => null,
                ],
            );

            if ($plan['immediate']) {
                $this->ledger->settle($entry, $plan['account'], $plan['gross'], $plan['competence'], ['notes' => 'Recebido na hora']);
            }

            return $entry->fresh();
        });
    }

    /** Desfaz um lançamento: encolhe o agregado ainda sem baixa; já baixado vira saída "Estorno". */
    private function unbook(string $ref, array $meta): void
    {
        DB::transaction(function () use ($ref, $meta) {
            $posting = FinancePaymentPosting::withoutGlobalScopes()->where('ref', $ref)->lockForUpdate()->first();
            if (! $posting || $posting->reversed_at) {
                return;
            }

            $company = Company::withoutGlobalScopes()->findOrFail($posting->company_id);
            if (! $company->hasFinanceModule()) {
                return;
            }

            $entry = FinanceEntry::withoutGlobalScopes()->where('company_id', $company->id)->lockForUpdate()->findOrFail($posting->entry_id);
            $gross = Money::toCents($posting->gross);
            $fee = Money::toCents($posting->fee);
            $newAmount = Money::toCents($entry->amount) - $gross;
            $refundEntryId = null;

            // Mês fechado nunca muda (resizeEntry recusaria e o `safely` engoliria o estorno, deixando a receita
            // inflada): o estorno entra como saída no mês corrente, como no título já baixado.
            $monthClosed = $this->ledger->isMonthClosed($company->id, Carbon::parse($entry->competence_date));

            if (! $monthClosed && $entry->status !== FinanceEntry::STATUS_CANCELLED && $newAmount >= Money::toCents($entry->settled_amount)) {
                $this->ledger->resizeEntry($entry, $newAmount, max(0, Money::toCents($entry->expected_fee) - $fee));
            } else {
                $refund = $this->ledger->createEntry($company, [
                    'direction' => 'out',
                    'description' => 'Estorno de venda de '.$entry->competence_date->format('d/m/Y'),
                    'amount' => $gross,
                    'competence_date' => now()->toDateString(),
                    'due_date' => now()->toDateString(),
                    'branch_id' => $entry->branch_id,
                    'category_id' => $this->setup->categoryId($company->id, 'deductions.refunds'),
                    'account_id' => $entry->account_id,
                    'source_type' => 'payment_refund',
                    'source_key' => $ref,
                    'meta' => $meta + ['daily_entry_id' => $entry->id],
                ]);
                $refundEntryId = $refund->id;

                // Dinheiro sai do caixa na hora; nos demais meios o estorno fica a pagar até aparecer no extrato.
                $account = $entry->account_id ? FinanceAccount::withoutGlobalScopes()->where('company_id', $company->id)->find($entry->account_id) : null;
                if ($account && str_starts_with((string) $account->system_key, 'cash:')) {
                    $this->ledger->settle($refund, $account, $gross, now()->toDateString(), ['notes' => 'Estorno pago na hora']);
                }
            }

            $posting->update(['reversed_at' => now(), 'refund_entry_id' => $refundEntryId]);
        });
    }

    /**
     * Partes de um pedido de marketplace: `mkt` (pago online, a receber no repasse) e `cod` (cobrado na entrega).
     *
     * @return array<string, array>
     */
    private function marketplacePlans(Company $company, Order $order, OrderChannel $channel): array
    {
        $this->setup->ensure($company);

        $total = Money::toCents($order->total);
        if ($total <= 0) {
            return [];
        }

        $prepaid = $total;
        $details = $order->marketplaceDetails();
        if ($details && $details->paymentLines() !== []) {
            $prepaid = min($total, Money::toCents(collect($details->paymentLines())->where('prepaid', true)->sum('value')));
        }

        $competence = Carbon::parse($order->created_at ?? now())->startOfDay();
        if ($this->ledger->isMonthClosed($company->id, $competence)) {
            $competence = now()->startOfDay();
        }

        $categoryKey = DefaultChartOfAccounts::salesKeyFor($channel->value);
        $categoryId = $this->setup->categoryId($company->id, $categoryKey);
        $plans = [];

        if ($prepaid > 0) {
            $terms = (array) $company->financeSetting("marketplaces.{$channel->value}", []);
            $commission = $terms['commission_pct'] ?? null;
            $fee = ($commission !== null ? Money::percent($total, (string) $commission) : 0)
                + Money::percent($prepaid, (string) ($terms['payment_fee_pct'] ?? 0));
            $account = $this->setup->marketplaceAccount($company, $channel->value);
            $plans['mkt'] = [
                'key' => implode(':', [$competence->toDateString(), $order->branch_id, $account->id, 'marketplace', '-', 1, $categoryKey]),
                'description' => 'Vendas '.$channel->label().' de '.$competence->format('d/m/Y'),
                'gross' => $prepaid,
                'fee' => min($fee, $prepaid),
                'competence' => $competence->toDateString(),
                'due' => $this->payoutDate($competence, $terms)->toDateString(),
                'branch_id' => (int) $order->branch_id,
                'category_id' => $categoryId,
                'account' => $account,
                'immediate' => false,
                'fee_missing' => $commission === null,
            ];
        }

        if ($total - $prepaid > 0) {
            $account = $this->setup->cashAccount($company, $order->branch_id);
            $plans['cod'] = [
                'key' => implode(':', [$competence->toDateString(), $order->branch_id, $account->id, 'marketplace_cod', '-', 1, $categoryKey]),
                'description' => 'Vendas '.$channel->label().' cobradas na entrega de '.$competence->format('d/m/Y'),
                'gross' => $total - $prepaid,
                'fee' => 0,
                'competence' => $competence->toDateString(),
                'due' => $competence->toDateString(),
                'branch_id' => (int) $order->branch_id,
                'category_id' => $categoryId,
                'account' => $account,
                'immediate' => true,
                'fee_missing' => false,
            ];
        }

        return $plans;
    }

    /** Próximo dia de repasse (0=domingo..6=sábado) depois da venda, mais a carência; sem ciclo configurado: 7 dias. */
    private function payoutDate(Carbon $competence, array $terms): Carbon
    {
        $delay = max(0, (int) ($terms['payout_delay_days'] ?? 0));
        $base = $competence->copy()->addDays($delay);

        if (! isset($terms['payout_weekday']) || $terms['payout_weekday'] === '' || $terms['payout_weekday'] === null) {
            return $competence->copy()->addDays(7 + $delay);
        }

        $weekday = (int) $terms['payout_weekday'] % 7;
        do {
            $base->addDay();
        } while ($base->dayOfWeek !== $weekday);

        return $base;
    }

    /**
     * Onde, quando e quanto: conta, categoria, vencimento, taxa e chave do agregado do dia.
     *
     * @return array{key:string, description:string, gross:int, fee:int, competence:string, due:string, branch_id:int, category_id:?int, account:FinanceAccount, immediate:bool, fee_missing:bool}|null
     */
    private function plan(Company $company, Order $order, Payment $payment): ?array
    {
        $gateway = (string) $payment->payment_gateway;
        if ($gateway === 'staff_account' || ! $order->branch_id) {
            return null;
        }

        $this->setup->ensure($company);

        $gross = Money::toCents($payment->amount);
        if ($gross <= 0) {
            return null;
        }

        $paidOn = Carbon::parse($payment->paid_at ?? now())->startOfDay();
        $competence = $this->ledger->isMonthClosed($company->id, $paidOn) ? now()->startOfDay() : $paidOn;

        $method = $this->method($gateway, $order, $payment);
        $brand = $payment->card_brand ? Str::lower(trim($payment->card_brand)) : '-';
        $installments = max(1, (int) ($payment->installments ?: 1));
        $fee = 0;
        $feeMissing = false;
        $immediate = false;
        $monthlyInstallments = 0;
        $due = $competence->copy();

        switch ($method) {
            case 'cash':
                $account = $this->setup->cashAccount($company, $order->branch_id);
                $immediate = true;
                break;

            case 'pix_manual':
                $account = $this->setup->systemAccount($company, 'pix_manual', ['type' => 'other', 'name' => 'Pix manual (a conferir no extrato)']);
                break;

            case 'online_pix':
            case 'online_card':
                $account = $this->setup->systemAccount($company, 'vindi', ['type' => 'vindi', 'name' => 'Vindi (Pix e cartão online)', 'provider' => 'vindi']);
                $net = Money::toCents($this->splits->forPayment($order, $payment)->companyNet);
                $fee = max(0, $gross - $net);
                $due = Carbon::parse($this->transactions->releaseDateFor($order, $payment, $competence->toDateString()));
                break;

            default: // terminal_credit | terminal_debit | terminal_pix
                $terminal = $payment->payment_terminal_id ? PaymentTerminal::withoutGlobalScopes()->find($payment->payment_terminal_id) : null;
                $provider = $terminal?->acquirer_name ? Str::slug($terminal->acquirer_name) : null;
                $account = $this->setup->acquirerAccount($company, $provider ?: null);
                $kind = Str::after($method, 'terminal_');
                [$fee, $days, $business, $feeMissing, $monthly] = $this->terminalTerms($company, $account, $kind, $brand, $installments, $gross, $competence);
                $due = $this->addDays($competence, $days, $business);
                $monthlyInstallments = $monthly && $kind === 'credit' ? $installments : 0;
        }

        $key = implode(':', [$competence->toDateString(), $order->branch_id, $account->id, $method, $brand, $installments, $categoryKey = DefaultChartOfAccounts::salesKeyFor($order->channel, $order->order_type)]);

        return [
            'key' => $key,
            'description' => 'Vendas de '.$competence->format('d/m/Y').' · '.$this->label($method),
            'gross' => $gross,
            'fee' => min($fee, $gross),
            'competence' => $competence->toDateString(),
            'due' => $due->toDateString(),
            'branch_id' => (int) $order->branch_id,
            'category_id' => $this->setup->categoryId($company->id, $categoryKey),
            'account' => $account,
            'immediate' => $immediate,
            'fee_missing' => $feeMissing,
            'monthly_installments' => $monthlyInstallments,
        ];
    }

    private function method(string $gateway, Order $order, Payment $payment): string
    {
        $isPix = str_contains(strtolower((string) $order->payment_method), 'pix');

        return match (true) {
            $gateway === 'cash' => 'cash',
            $gateway === 'pix_manual' => 'pix_manual',
            $gateway === 'card_machine' || $gateway === 'connecttef' => $payment->card_type === 'debit'
                ? 'terminal_debit'
                : ($payment->card_type === 'credit' || ! $isPix ? 'terminal_credit' : 'terminal_pix'),
            default => $isPix ? 'online_pix' : 'online_card',
        };
    }

    private function label(string $method): string
    {
        return [
            'cash' => 'Dinheiro',
            'pix_manual' => 'Pix manual',
            'online_pix' => 'Pix online',
            'online_card' => 'Cartão online',
            'terminal_credit' => 'Cartão crédito (maquininha)',
            'terminal_debit' => 'Cartão débito (maquininha)',
            'terminal_pix' => 'Pix (maquininha)',
        ][$method] ?? $method;
    }

    /** @return array{0:int, 1:int, 2:bool, 3:bool, 4:bool} taxa em centavos, dias até o depósito, dias úteis, regra faltando, parcelas mensais */
    private function terminalTerms(Company $company, FinanceAccount $account, string $kind, string $brand, int $installments, int $gross, Carbon $date): array
    {
        $rule = AcquirerFeeRule::withoutGlobalScopes()
            ->where('company_id', $company->id)->where('account_id', $account->id)->where('method', $kind)
            ->where('installments_from', '<=', $installments)->where('installments_to', '>=', $installments)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $date->toDateString()))
            ->where(fn ($q) => $q->whereNull('brand')->orWhere('brand', $brand))
            ->get()
            ->sortBy(fn (AcquirerFeeRule $r) => [$r->brand === null ? 1 : 0, -($r->valid_from?->timestamp ?? 0)])
            ->first();

        if (! $rule) {
            return [0, self::DEFAULT_SETTLEMENT_DAYS[$kind] ?? 1, false, true, false];
        }

        return [
            Money::percent($gross, (string) $rule->fee_rate) + Money::toCents($rule->fee_fixed),
            (int) $rule->settlement_days,
            (bool) $rule->business_days,
            false,
            (bool) $rule->monthly_installments,
        ];
    }

    private function addDays(Carbon $from, int $days, bool $business): Carbon
    {
        $date = $from->copy();
        if (! $business) {
            return $date->addDays($days);
        }

        // Fim de semana fica de fora; feriado nacional não ([A CONFIRMAR]: tabela de feriados).
        while ($days > 0) {
            $date->addDay();
            if (! $date->isWeekend()) {
                $days--;
            }
        }

        return $date;
    }

    /** Empresa com o módulo ativo? Cache curto: contratar/cancelar vale em até 1 min. */
    public static function enabledFor(int $companyId): bool
    {
        if (! config('finance.enabled')) {
            return false;
        }

        return Cache::remember("finance:enabled:{$companyId}", 60, fn () => (bool) Company::withoutGlobalScopes()->find($companyId)?->hasFinanceModule());
    }

    public static function safely(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            Log::channel('payments')->warning('Financeiro: falha ao lançar recebível de pagamento', ['error' => $e->getMessage()]);
        }
    }
}
