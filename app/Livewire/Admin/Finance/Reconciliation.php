<?php

namespace App\Livewire\Admin\Finance;

use App\Exceptions\Finance\FinanceException;
use App\Models\BankStatementImport;
use App\Models\BankTransaction;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\ReconciliationRule;
use App\Services\Finance\Bank\BankReconciliationService;
use App\Services\Finance\Bank\BankStatementImporter;
use App\Services\Finance\Bank\CsvStatementParser;
use App\Services\Finance\FinanceSetupService;
use App\Support\Money;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Conciliação bancária (docs/plano-modulo-financeiro.md §8): importa OFX/CSV de uma conta e casa cada linha
 * do extrato com baixas, transferências ou lançamentos rápidos. As sugestões são sempre recalculadas no
 * servidor; o navegador só diz qual aceitar.
 */
class Reconciliation extends Component
{
    use WithFileUploads;
    use WithPagination;

    #[Url(as: 'conta')]
    public string $accountId = '';

    #[Url(as: 'aba')]
    public string $tab = 'unmatched';

    public $upload = null;

    /** OFX de outra conta: pede confirmação antes de importar. */
    #[Locked]
    public bool $mismatch = false;

    #[Locked]
    public bool $needsCsvMap = false;

    /** @var array<string, string> */
    public array $csvMap = ['date' => '', 'description' => '', 'amount' => '', 'credit' => '', 'debit' => '', 'document' => '', 'date_format' => 'd/m/Y', 'has_header' => '1'];

    /** @var list<string> */
    #[Locked]
    public array $csvHeader = [];

    #[Locked]
    public array $csvSample = [];

    #[Locked]
    public ?int $quickId = null;

    public string $quick_category_id = '';

    public string $quick_description = '';

    #[Locked]
    public ?int $ruleTxId = null;

    public string $rule_text = '';

    public string $rule_category_id = '';

    public bool $rule_auto = false;

    #[Computed]
    public function previewRows(): array
    {
        return app(CsvStatementParser::class)->mappedSample($this->csvSample, $this->csvMapForImport());
    }

    public function mount(): void
    {
        $user = auth()->user();
        $company = app('current.company');

        abort_unless($company->hasFinanceModule() && $user->hasPermission('finance.view', $company) && $user->hasPermission('finance.reconcile', $company), 403);

        app(FinanceSetupService::class)->ensure($company);

        if ($this->accountId === '' && ($first = $this->accounts()->first())) {
            $this->accountId = (string) $first->id;
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['accountId', 'tab'], true)) {
            $this->resetPage();
            $this->reset('upload');
        }

        if (in_array($property, ['accountId', 'tab', 'upload'], true)) {
            $this->reset('mismatch', 'needsCsvMap', 'csvHeader', 'csvSample', 'csvMap');
            $this->resetValidation('upload');
        }
    }

    private function accounts()
    {
        $branchId = auth()->user()->lockedBranchId(app('current.company'));

        return FinanceAccount::query()
            ->where('active', true)->where('type', '!=', 'cash')
            ->whereNotIn('type', ['vindi', 'marketplace'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('name')->get();
    }

    private function account(): FinanceAccount
    {
        return $this->accounts()->firstWhere('id', (int) $this->accountId) ?? abort(404);
    }

    private function transaction(int $id): BankTransaction
    {
        return BankTransaction::query()->where('account_id', $this->account()->id)->findOrFail($id);
    }

    private function guard(): void
    {
        abort_unless(auth()->user()->hasPermission('finance.reconcile', app('current.company')), 403);
    }

    public function import(): void
    {
        $this->importStatement(false);
    }

    private function importStatement(bool $force): void
    {
        $this->guard();
        $account = $this->account();

        $this->validate(['upload' => ['required', 'file', 'max:5120', 'extensions:ofx,csv,txt']], [], ['upload' => 'arquivo']);

        $name = $this->upload->getClientOriginalName();
        $content = (string) file_get_contents($this->upload->getRealPath());
        $format = str_ends_with(strtolower($name), '.csv') ? 'csv' : (stripos($content, '<OFX') !== false ? 'ofx' : 'csv');

        $map = null;
        if ($format === 'csv') {
            $parser = app(CsvStatementParser::class);

            if (! $this->needsCsvMap) {
                $preview = $parser->preview($content);
                $this->csvSample = [$preview['header'], ...$preview['sample']];
                $saved = (array) data_get($account->settings, 'csv_map');
                if (($saved['header_hash'] ?? null) === hash('sha256', serialize($preview['header']))) {
                    foreach (['date', 'description', 'amount', 'credit', 'debit', 'document'] as $key) {
                        $this->csvMap[$key] = isset($saved[$key]) ? (string) ($saved[$key] + 1) : '';
                    }
                    $this->csvMap['date_format'] = $saved['date_format'];
                } else {
                    $this->csvMap = $parser->suggest($preview['header']) + $this->csvMap;
                }
                foreach ($parser->ambiguous($preview['header']) as $key) {
                    $this->csvMap[$key] = '';
                }
                $this->csvHeader = array_map(fn ($h, $i) => ($i + 1).' · '.mb_substr((string) $h, 0, 30), $preview['header'], array_keys($preview['header']));
                $this->needsCsvMap = true;

                return;
            }

            $map = $this->csvMapForImport();
            $selected = array_filter($map, 'is_int');
            $ambiguous = $map['has_header'] ? $parser->ambiguous($this->csvSample[0]) : [];
            if (array_diff($ambiguous, array_keys($selected))) {
                $this->addError('upload', 'Escolha manualmente as colunas repetidas do extrato.');

                return;
            }
            if (count($selected) !== count(array_unique($selected))
                || (isset($map['amount']) && (isset($map['credit']) || isset($map['debit'])))) {
                $this->addError('upload', 'Use colunas distintas. Escolha valor ou crédito e débito.');

                return;
            }
            if ($map['has_header']) {
                $map['header_hash'] = hash('sha256', serialize($this->csvSample[0]));
            }
        }

        try {
            $result = app(BankStatementImporter::class)->import($account, $content, $format, $name, auth()->id(), $force, $map);
        } catch (FinanceException $e) {
            $this->addError('upload', $e->getMessage());

            return;
        }

        if ($result['status'] === 'account_mismatch') {
            // Mantém o arquivo: o lojista confirma ("importar mesmo assim") ou troca a conta.
            $this->mismatch = true;

            return;
        }

        $this->reset('upload', 'needsCsvMap', 'mismatch', 'csvHeader', 'csvSample', 'csvMap');

        session()->flash('status', $result['status'] === 'duplicate_file'
            ? 'Este arquivo já foi importado.'
            : "{$result['new_lines']} lançamentos novos de {$result['lines']} no arquivo.");

        if ($result['status'] === 'ok' && $result['new_lines'] > 0) {
            $this->runAuto();
        }
    }

    /** Importa mesmo com a conta divergente (o lojista confirmou). */
    public function confirmMismatch(): void
    {
        if ($this->mismatch && $this->upload) {
            $this->importStatement(true);
        }
    }

    /** @return array<string, mixed> */
    private function csvMapForImport(): array
    {
        $col = fn (string $key) => $this->csvMap[$key] === '' ? null : ((int) $this->csvMap[$key] - 1);

        return array_filter([
            'date' => $col('date'), 'description' => $col('description'), 'amount' => $col('amount'),
            'credit' => $col('credit'), 'debit' => $col('debit'), 'document' => $col('document'),
            'date_format' => in_array($this->csvMap['date_format'], ['d/m/Y', 'Y-m-d', 'd-m-Y', 'd/m/y'], true) ? $this->csvMap['date_format'] : 'd/m/Y',
            'has_header' => $this->csvMap['has_header'] === '1',
        ], fn ($v) => $v !== null);
    }

    public function autoMatch(): void
    {
        $this->guard();
        $this->runAuto(true);
    }

    private function runAuto(bool $report = false): void
    {
        $r = app(BankReconciliationService::class)->autoMatch($this->account(), auth()->id());
        $done = $r['rule'] + $r['entries'];

        if ($report || $done > 0) {
            session()->flash('status', ($report ? '' : session('status').' ')."Conciliados sozinhos: {$done}. Para revisar: {$r['pending']}".($r['errors'] ? ", com problema: {$r['errors']}" : '').'.');
        }
    }

    public function accept(int $txId, int $index): void
    {
        $this->guard();
        $tx = $this->transaction($txId);
        $service = app(BankReconciliationService::class);
        $suggestion = $service->suggestions($tx)[$index] ?? null;

        if (! $suggestion) {
            session()->flash('error', 'A sugestão mudou. Revise a lista.');

            return;
        }

        try {
            match ($suggestion['type']) {
                'entries' => $service->applyEntries($tx, $suggestion['entry_ids'], auth()->id()),
                'settlement' => $service->applySettlement($tx, (int) $suggestion['settlement_id'], auth()->id()),
                'transfer' => $service->applyTransfer($tx, $this->transaction((int) $suggestion['pair_id']), auth()->id()),
                'vindi_transfer' => $service->applyVindiTransfer($tx, auth()->id()),
                'tax' => $service->applyTax($tx, (int) $suggestion['entry_ids'][0], auth()->id()),
                'rule' => $service->quickCreate($tx, $this->ruleData((int) $suggestion['rule_id']), auth()->id()),
            };
            session()->flash('status', 'Lançamento conciliado.');
        } catch (FinanceException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    private function ruleData(int $ruleId): array
    {
        $rule = ReconciliationRule::query()->findOrFail($ruleId);
        $rule->increment('hits');

        return ['category_id' => $rule->category_id, 'supplier_id' => $rule->supplier_id, 'source_type' => 'bank_rule'];
    }

    public function openQuick(int $txId): void
    {
        $this->guard();
        $tx = $this->transaction($txId);
        $this->quickId = $tx->id;
        $this->quick_category_id = '';
        $this->quick_description = (string) ($tx->memo ?: $tx->payee);
        $this->resetErrorBag();
        Flux::modal('quick-form')->show();
    }

    public function saveQuick(): void
    {
        $this->guard();
        $this->validate(['quick_description' => ['required', 'string', 'max:255'], 'quick_category_id' => ['nullable', 'integer']]);
        $tx = $this->transaction((int) $this->quickId);

        $category = $this->quick_category_id !== '' ? FinanceCategory::query()->find((int) $this->quick_category_id) : null;
        if ($this->quick_category_id !== '' && ! $category) {
            $this->addError('quick_category_id', 'Categoria inválida.');

            return;
        }

        try {
            app(BankReconciliationService::class)->quickCreate($tx, ['category_id' => $category?->id, 'description' => $this->quick_description], auth()->id());
        } catch (FinanceException $e) {
            $this->addError('quick_description', $e->getMessage());

            return;
        }

        $this->quickId = null;
        Flux::modal('quick-form')->close();
        session()->flash('status', 'Lançamento criado e conciliado.');
    }

    public function openRule(int $txId): void
    {
        $this->guard();
        $tx = $this->transaction($txId);
        $this->ruleTxId = $tx->id;
        $this->rule_text = mb_substr((string) ($tx->memo ?: $tx->payee), 0, 60);
        $this->rule_category_id = '';
        $this->rule_auto = false;
        $this->resetErrorBag();
        Flux::modal('rule-form')->show();
    }

    public function saveRule(): void
    {
        $this->guard();
        abort_unless(auth()->user()->hasPermission('finance.settings', app('current.company')), 403);
        $this->validate(['rule_text' => ['required', 'string', 'min:3', 'max:120'], 'rule_category_id' => ['nullable', 'integer']]);
        $tx = $this->transaction((int) $this->ruleTxId);

        $category = $this->rule_category_id !== '' ? FinanceCategory::query()->find((int) $this->rule_category_id) : null;
        if ($this->rule_category_id !== '' && ! $category) {
            $this->addError('rule_category_id', 'Categoria inválida.');

            return;
        }

        ReconciliationRule::create([
            'company_id' => app('current.company')->id, 'account_id' => $tx->account_id, 'match_text' => trim($this->rule_text),
            'direction' => $tx->amountCents() > 0 ? 'in' : 'out', 'category_id' => $category?->id, 'auto_create' => $this->rule_auto && $category !== null,
        ]);

        $this->ruleTxId = null;
        Flux::modal('rule-form')->close();
        session()->flash('status', 'Regra criada. Ela vale para os próximos extratos e para o botão "Conciliar sozinho".');
    }

    public function ignore(int $txId): void
    {
        $this->guard();
        try {
            app(BankReconciliationService::class)->ignore($this->transaction($txId), auth()->id());
        } catch (FinanceException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function unmatch(int $txId): void
    {
        $this->guard();
        try {
            app(BankReconciliationService::class)->unmatch($this->transaction($txId), auth()->id());
            session()->flash('status', 'Conciliação desfeita.');
        } catch (FinanceException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function syncOpenFinance(): void
    {
        $this->guard();
        $account = $this->accounts()->firstWhere('id', (int) $this->accountId);
        if (! $account) {
            return;
        }

        $conn = \App\Models\BankOpenFinanceConnection::query()
            ->where('company_id', app('current.company')->id)
            ->where('finance_account_id', $account->id)
            ->where('status', \App\Models\BankOpenFinanceConnection::STATUS_ACTIVE)
            ->first();

        if (! $conn) {
            session()->flash('error', 'Nenhuma conexão Open Finance ativa nesta conta.');

            return;
        }

        $result = app(\App\Services\Finance\Bank\OpenFinanceSyncService::class)->syncConnection($conn);
        match ($result['status']) {
            'ok' => session()->flash('status', $result['imported'] === 0
                ? 'Extrato do banco sincronizado: nenhum lançamento novo.'
                : "Extrato do banco sincronizado: {$result['imported']} lançamento(s) novo(s), {$result['auto_reconciled']} conciliado(s) sozinho(s)."),
            'expired' => session()->flash('error', 'O consentimento com o banco venceu. Renove a conexão para voltar a receber o extrato.'),
            'disabled' => session()->flash('error', 'O extrato automático não está liberado para esta empresa.'),
            default => session()->flash('error', 'Não foi possível buscar o extrato agora. Tente de novo em alguns minutos ou importe o arquivo.'),
        };
    }

    public function revokeOpenFinance(int $connectionId): void
    {
        $this->guard();
        $conn = \App\Models\BankOpenFinanceConnection::query()
            ->where('company_id', app('current.company')->id)
            ->findOrFail($connectionId);

        try {
            app(\App\Services\Finance\Bank\OpenFinanceSyncService::class)->revoke($conn);
            session()->flash('status', 'Conexão com o banco encerrada. Os lançamentos já importados continuam aqui.');
        } catch (\Throwable) {
            session()->flash('error', 'Não foi possível encerrar a conexão agora. Tente de novo em alguns minutos.');
        }
    }

    public function render()
    {
        $accounts = $this->accounts();
        $account = $accounts->firstWhere('id', (int) $this->accountId);
        $service = app(BankReconciliationService::class);
        $status = ['unmatched' => 'unmatched', 'matched' => 'matched', 'ignored' => 'ignored'][$this->tab] ?? 'unmatched';

        $transactions = $account
            ? BankTransaction::query()->where('account_id', $account->id)->where('status', $status)
                ->orderBy('posted_at', $status === 'unmatched' ? 'asc' : 'desc')->orderBy('id')->paginate(20)
            : null;

        $suggestions = [];
        if ($transactions && $status === 'unmatched') {
            foreach ($transactions as $tx) {
                $suggestions[$tx->id] = $service->suggestions($tx);
            }
        }

        $counts = $account ? BankTransaction::query()->where('account_id', $account->id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status') : collect();

        return view('livewire.admin.finance.reconciliation', [
            'accounts' => $accounts,
            'account' => $account,
            'transactions' => $transactions,
            'suggestions' => $suggestions,
            'counts' => $counts,
            'categories' => FinanceCategory::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'direction']),
            'lastImport' => $account ? BankStatementImport::query()->where('account_id', $account->id)->latest('id')->first() : null,
            'openFinanceConnection' => ($account && \App\Services\Finance\Bank\OpenFinanceSyncService::enabledFor(app('current.company')->id))
                ? \App\Models\BankOpenFinanceConnection::query()
                    ->where('company_id', app('current.company')->id)
                    ->where('finance_account_id', $account->id)
                    ->latest('id')
                    ->first()
                : null,
            'canCreateRule' => auth()->user()->hasPermission('finance.settings', app('current.company')),
            'quickDirection' => $this->quickId ? (BankTransaction::query()->find($this->quickId)?->amountCents() > 0 ? 'in' : 'out') : null,
            'money' => fn (int $c) => Money::format($c),
        ])->layout('layouts.app', ['title' => 'Conciliação bancária']);
    }
}
