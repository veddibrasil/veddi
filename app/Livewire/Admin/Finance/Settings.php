<?php

namespace App\Livewire\Admin\Finance;

use App\Livewire\Admin\Concerns\EmbeddedInSetup;
use App\Models\AcquirerFeeRule;
use App\Models\FinanceAccount;
use App\Services\Finance\FinanceSetupService;
use App\Support\Money;
use Flux\Flux;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Taxas da maquininha por bandeira/parcelas e termos de repasse dos marketplaces. É o que dá o líquido
 * e a data certos dos recebíveis (docs/plano-modulo-financeiro.md §6.3 e §6.5). Config da empresa toda:
 * gerente de filial não abre.
 */
class Settings extends Component
{
    use EmbeddedInSetup;

    public const MARKETPLACES = ['ifood' => 'iFood', '99food' => '99Food', 'keeta' => 'Keeta'];

    public const METHODS = ['credit' => 'Crédito', 'debit' => 'Débito', 'pix' => 'Pix'];

    public const WEEKDAYS = [0 => 'Domingo', 1 => 'Segunda', 2 => 'Terça', 3 => 'Quarta', 4 => 'Quinta', 5 => 'Sexta', 6 => 'Sábado'];

    #[Locked]
    public ?int $editingId = null;

    public string $rule_account_id = '';

    public string $rule_method = 'credit';

    public string $rule_brand = '';

    public string $rule_installments_from = '1';

    public string $rule_installments_to = '1';

    public string $rule_fee_rate = '';

    public string $rule_fee_fixed = '';

    public string $rule_settlement_days = '30';

    public bool $rule_business_days = false;

    public bool $rule_monthly_installments = false;

    public string $rule_valid_from = '';

    /** @var array<string, array{commission_pct: string, payment_fee_pct: string, payout_weekday: string, payout_delay_days: string}> */
    public array $marketplaces = [];

    public function mount(): void
    {
        $company = app('current.company');
        $user = auth()->user();

        abort_unless($company->hasFinanceModule() && $user->hasPermission('finance.manage', $company) && ! $user->lockedBranchId($company), 403);

        app(FinanceSetupService::class)->ensure($company);

        foreach (array_keys(self::MARKETPLACES) as $key) {
            $terms = (array) $company->financeSetting("marketplaces.{$key}", []);
            $this->marketplaces[$key] = [
                'commission_pct' => isset($terms['commission_pct']) ? $this->decimal($terms['commission_pct']) : '',
                'payment_fee_pct' => isset($terms['payment_fee_pct']) ? $this->decimal($terms['payment_fee_pct']) : '',
                'payout_weekday' => isset($terms['payout_weekday']) ? (string) $terms['payout_weekday'] : '',
                'payout_delay_days' => isset($terms['payout_delay_days']) ? (string) $terms['payout_delay_days'] : '',
            ];
        }
    }

    public function saveMarketplaces(): void
    {
        $this->guard();
        $company = app('current.company');

        $this->validate([
            'marketplaces.*.commission_pct' => ['nullable', 'string', 'max:10'],
            'marketplaces.*.payment_fee_pct' => ['nullable', 'string', 'max:10'],
            'marketplaces.*.payout_weekday' => ['nullable', 'in:0,1,2,3,4,5,6'],
            'marketplaces.*.payout_delay_days' => ['nullable', 'integer', 'min:0', 'max:60'],
        ]);

        $settings = (array) $company->finance_settings;
        foreach (array_keys(self::MARKETPLACES) as $key) {
            $row = $this->marketplaces[$key] ?? [];
            $commission = $this->percent($row['commission_pct'] ?? '');
            $paymentFee = $this->percent($row['payment_fee_pct'] ?? '');

            if ($commission === false || $paymentFee === false) {
                $field = $commission === false ? 'commission_pct' : 'payment_fee_pct';
                $this->addError("marketplaces.{$key}.{$field}", 'Percentual inválido (use de 0 a 100).');

                return;
            }

            $settings['marketplaces'][$key] = array_filter([
                'commission_pct' => $commission,
                'payment_fee_pct' => $paymentFee,
                'payout_weekday' => ($row['payout_weekday'] ?? '') === '' ? null : (int) $row['payout_weekday'],
                'payout_delay_days' => ($row['payout_delay_days'] ?? '') === '' ? null : (int) $row['payout_delay_days'],
            ], fn ($v) => $v !== null);
        }

        $company->update(['finance_settings' => $settings]);
        session()->flash('status', 'Termos dos marketplaces salvos. Valem para as vendas aceitas daqui para frente.');
        $this->returnToSetup();
    }

    public function openRuleCreate(): void
    {
        $this->guard();
        $this->reset('editingId', 'rule_brand', 'rule_fee_rate', 'rule_fee_fixed', 'rule_valid_from', 'rule_business_days', 'rule_monthly_installments');
        $this->rule_account_id = (string) ($this->acquirerAccounts()->first()?->id ?? '');
        $this->rule_method = 'credit';
        $this->rule_installments_from = '1';
        $this->rule_installments_to = '1';
        $this->rule_settlement_days = '30';
        $this->resetErrorBag();
        Flux::modal('rule-form')->show();
    }

    public function editRule(int $id): void
    {
        $this->guard();
        $rule = AcquirerFeeRule::findOrFail($id);

        $this->editingId = $rule->id;
        $this->rule_account_id = (string) $rule->account_id;
        $this->rule_method = $rule->method;
        $this->rule_brand = (string) ($rule->brand ?? '');
        $this->rule_installments_from = (string) $rule->installments_from;
        $this->rule_installments_to = (string) $rule->installments_to;
        $this->rule_fee_rate = $this->decimal($rule->fee_rate);
        $this->rule_fee_fixed = number_format(Money::toCents($rule->fee_fixed) / 100, 2, ',', '.');
        $this->rule_settlement_days = (string) $rule->settlement_days;
        $this->rule_business_days = (bool) $rule->business_days;
        $this->rule_monthly_installments = (bool) $rule->monthly_installments;
        $this->rule_valid_from = $rule->valid_from?->toDateString() ?? '';
        $this->resetErrorBag();
        Flux::modal('rule-form')->show();
    }

    public function saveRule(): void
    {
        $this->guard();
        $company = app('current.company');

        $this->validate([
            'rule_account_id' => ['required', 'integer'],
            'rule_method' => ['required', 'in:credit,debit,pix'],
            'rule_brand' => ['nullable', 'string', 'max:30'],
            'rule_installments_from' => ['required', 'integer', 'min:1', 'max:24'],
            'rule_installments_to' => ['required', 'integer', 'min:1', 'max:24', 'gte:rule_installments_from'],
            'rule_settlement_days' => ['required', 'integer', 'min:0', 'max:365'],
            'rule_valid_from' => ['nullable', 'date'],
        ], [], ['rule_account_id' => 'maquininha', 'rule_installments_to' => 'parcelas até']);

        $rate = $this->percent($this->rule_fee_rate);
        if ($rate === false || $rate === null) {
            $this->addError('rule_fee_rate', 'Informe a taxa em % (de 0 a 100).');

            return;
        }

        try {
            $fixedCents = Money::toCents($this->rule_fee_fixed);
            if ($fixedCents < 0) {
                $this->addError('rule_fee_fixed', 'A tarifa fixa não pode ser negativa.');

                return;
            }
            $fixed = Money::toDecimal($fixedCents);
        } catch (\InvalidArgumentException) {
            $this->addError('rule_fee_fixed', 'Valor inválido.');

            return;
        }

        // Só conta de maquininha da própria empresa (o escopo de tenant barra id de outra).
        $account = FinanceAccount::where('type', 'acquirer')->where('active', true)->whereKey((int) $this->rule_account_id)->first();
        if (! $account) {
            $this->addError('rule_account_id', 'Escolha uma maquininha da lista.');

            return;
        }

        $data = [
            'account_id' => $account->id,
            'method' => $this->rule_method,
            'brand' => $this->rule_brand !== '' ? mb_strtolower(trim($this->rule_brand)) : null,
            'installments_from' => (int) $this->rule_installments_from,
            'installments_to' => (int) $this->rule_installments_to,
            'fee_rate' => $rate,
            'fee_fixed' => $fixed,
            'settlement_days' => (int) $this->rule_settlement_days,
            'business_days' => $this->rule_business_days,
            'monthly_installments' => $this->rule_method === 'credit' && (int) $this->rule_installments_to > 1 && $this->rule_monthly_installments,
            'valid_from' => $this->rule_valid_from ?: null,
        ];

        if ($this->editingId) {
            AcquirerFeeRule::findOrFail($this->editingId)->update($data);
        } else {
            AcquirerFeeRule::create($data + ['company_id' => $company->id]);
        }

        session()->flash('status', 'Taxa salva. Vale para os pagamentos recebidos daqui para frente.');
        $this->editingId = null;
        Flux::modal('rule-form')->close();
        $this->returnToSetup();
    }

    public function deleteRule(int $id): void
    {
        $this->guard();
        AcquirerFeeRule::findOrFail($id)->delete();
        session()->flash('status', 'Taxa removida.');
    }

    private function guard(): void
    {
        $company = app('current.company');
        $user = auth()->user();

        abort_unless($company->hasFinanceModule() && $user->hasPermission('finance.manage', $company) && ! $user->lockedBranchId($company), 403);
    }

    private function acquirerAccounts()
    {
        return FinanceAccount::where('type', 'acquirer')->where('active', true)->orderBy('name')->get(['id', 'name']);
    }

    /** "3,19" ou "3.19" -> 3.19; vazio -> null; fora de 0..100 ou não numérico -> false. */
    private function percent(?string $value): float|false|null
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $value = str_replace(',', '.', $value);
        if (! is_numeric($value) || (float) $value < 0 || (float) $value > 100) {
            return false;
        }

        return round((float) $value, 4);
    }

    private function decimal(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 4, ',', ''), '0'), ',');
    }

    public function render()
    {
        return view('livewire.admin.finance.settings', [
            'rules' => AcquirerFeeRule::with('account:id,name')->orderBy('account_id')->orderBy('method')->orderBy('installments_from')->get(),
            'acquirers' => $this->acquirerAccounts(),
        ])->layout('layouts.app', ['title' => 'Taxas e repasses']);
    }
}
