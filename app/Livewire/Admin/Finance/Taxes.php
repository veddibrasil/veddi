<?php

namespace App\Livewire\Admin\Finance;

use App\Models\TaxEstimate;
use App\Models\TaxProfile;
use App\Models\TaxRevenueHistory;
use App\Services\Finance\Bank\AmountParser;
use App\Services\Finance\FinanceSetupService;
use App\Services\Finance\Tax\RevenueHistoryCsvImporter;
use App\Services\Finance\Tax\TaxEstimationService;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Impostos (docs/plano-modulo-financeiro.md §10): perfil tributário por CNPJ raiz, histórico de receita,
 * estimativa mensal e comparação com o que foi pago. Estimativa para planejamento, não apuração.
 * Configuração da empresa toda: gerente de filial não abre.
 */
class Taxes extends Component
{
    use WithFileUploads;

    /** @var array<int, array{regime:string, annex:string, state:string, icms:string, opening:string, ibs_outside:bool}> */
    public array $profiles = [];

    public bool $provision = false;

    public bool $excludeServiceFee = false;

    public bool $segregateMonophasic = false;

    public string $histProfileId = '';

    public string $histMonth = '';

    public string $histAmount = '';

    public string $csvProfileId = '';

    public $csvUpload = null;

    /** @var array<int, string> */
    public array $csvErrors = [];

    public function mount(): void
    {
        $company = app('current.company');
        $user = auth()->user();

        abort_unless($company->hasFinanceModule() && $user->hasPermission('finance.view', $company) && $user->hasPermission('finance.reports', $company) && ! $user->lockedBranchId($company), 403);

        app(FinanceSetupService::class)->ensure($company);
        $this->loadForm(app(TaxEstimationService::class)->ensureProfiles($company));

        $this->provision = (bool) $company->financeSetting('tax.provision', false);
        $this->excludeServiceFee = (bool) $company->financeSetting('tax.exclude_service_fee', false);
        $this->segregateMonophasic = (bool) $company->financeSetting('tax.segregate_monophasic', false);
        $this->histMonth = now()->subMonthNoOverflow()->format('Y-m');
    }

    private function canEdit(): bool
    {
        return auth()->user()->hasPermission('finance.settings', app('current.company'));
    }

    /** @param  \Illuminate\Support\Collection<int, TaxProfile>  $profiles */
    private function loadForm($profiles): void
    {
        foreach ($profiles as $p) {
            $this->profiles[$p->id] = [
                'regime' => $p->regime, 'annex' => (string) $p->simples_annex, 'state' => (string) $p->state,
                'icms' => $p->icms_rate_default !== null ? rtrim(rtrim(number_format((float) $p->icms_rate_default, 4, ',', ''), '0'), ',') : '',
                'opening' => $p->opening_month?->format('Y-m') ?? '',
                'ibs_outside' => (bool) data_get($p->ibs_cbs_mode, 'regular', false),
            ];
        }
    }

    public function saveProfile(int $id): void
    {
        abort_unless($this->canEdit(), 403);
        $profile = TaxProfile::query()->findOrFail($id);
        $row = $this->profiles[$id] ?? abort(404);

        $this->validate([
            "profiles.{$id}.regime" => ['required', 'in:mei,simples,presumido,real'],
            "profiles.{$id}.annex" => ['nullable', 'in:I,IS'],
            "profiles.{$id}.state" => ['nullable', 'alpha', 'size:2'],
            "profiles.{$id}.icms" => ['nullable', 'string', 'max:8', 'regex:/^\d+(?:[.,]\d+)?$/D'],
            "profiles.{$id}.opening" => ['nullable', 'date_format:Y-m'],
            "profiles.{$id}.ibs_outside" => ['boolean'],
        ]);

        $icms = $row['icms'] === '' ? null : (float) str_replace(',', '.', $row['icms']);
        if ($icms !== null && ($icms < 0 || $icms > 100)) {
            $this->addError("profiles.{$id}.icms", 'Percentual inválido (0 a 100).');

            return;
        }

        $profile->update([
            'regime' => $row['regime'], 'simples_annex' => $row['annex'] ?: 'I', 'state' => $row['state'] !== '' ? strtoupper($row['state']) : null,
            'ibs_cbs_mode' => ! empty($row['ibs_outside']) ? ['regular' => true, 'from' => '2027-01'] : null,
            'icms_rate_default' => $icms, 'opening_month' => $row['opening'] !== '' ? Carbon::createFromFormat('!Y-m', $row['opening'])->startOfMonth()->toDateString() : null,
        ]);

        session()->flash('status', 'Perfil tributário salvo.');
    }

    public function saveOptions(): void
    {
        abort_unless($this->canEdit(), 403);

        $company = app('current.company');
        $settings = (array) $company->finance_settings;
        $settings['tax'] = ['provision' => $this->provision, 'exclude_service_fee' => $this->excludeServiceFee, 'segregate_monophasic' => $this->segregateMonophasic] + (array) ($settings['tax'] ?? []);
        $company->update(['finance_settings' => $settings]);

        session()->flash('status', 'Opções salvas. A provisão vale para os próximos cálculos.');
    }

    public function addHistory(): void
    {
        abort_unless($this->canEdit(), 403);

        $this->validate([
            'histProfileId' => ['required', 'integer'],
            'histMonth' => ['required', 'date_format:Y-m'],
            'histAmount' => ['required', 'string', 'max:20'],
        ]);

        $profile = TaxProfile::query()->findOrFail((int) $this->histProfileId);
        $cents = AmountParser::toCents($this->histAmount);
        if ($cents === null || $cents < 0) {
            $this->addError('histAmount', 'Valor inválido.');

            return;
        }

        $month = Carbon::createFromFormat('!Y-m', $this->histMonth)->startOfMonth();
        $row = TaxRevenueHistory::query()->where('cnpj_root', $profile->cnpj_root)->whereDate('month', $month->toDateString())->first();
        $data = ['amount' => Money::toDecimal($cents), 'source' => 'manual'];
        $row ? $row->update($data) : TaxRevenueHistory::create($data + ['company_id' => $profile->company_id, 'cnpj_root' => $profile->cnpj_root, 'month' => $month->toDateString()]);

        $this->histAmount = '';
        session()->flash('status', 'Receita do mês registrada no histórico.');
    }

    /** Importa o histórico de receita por CSV (mês;valor). Linha ruim é listada, as boas entram. */
    public function importHistoryCsv(): void
    {
        abort_unless($this->canEdit(), 403);

        $this->csvErrors = [];
        $this->validate([
            'csvProfileId' => ['required', 'integer'],
            'csvUpload' => ['required', 'file', 'max:512', 'extensions:csv,txt'],
        ], [], ['csvProfileId' => 'perfil', 'csvUpload' => 'arquivo']);

        $profile = TaxProfile::query()->findOrFail((int) $this->csvProfileId);
        $importer = app(RevenueHistoryCsvImporter::class);
        $parsed = $importer->parse((string) file_get_contents($this->csvUpload->getRealPath()));

        $this->csvErrors = $parsed['errors'];

        if ($parsed['rows'] === []) {
            $this->addError('csvUpload', 'Nenhuma linha válida no arquivo. Use duas colunas: mês (MM/AAAA) e receita bruta.');

            return;
        }

        $result = $importer->import($profile, $parsed['rows']);
        $this->reset('csvUpload');

        session()->flash('status', "Histórico importado: {$result['created']} novo(s), {$result['updated']} atualizado(s)".($this->csvErrors ? ', '.count($this->csvErrors).' linha(s) ignorada(s).' : '.'));
    }

    public function removeHistory(int $id): void
    {
        abort_unless($this->canEdit(), 403);
        TaxRevenueHistory::query()->findOrFail($id)->delete();
    }

    public function recalculate(): void
    {
        // Contador só lê: recalcular grava estimativas, então pede gerir o financeiro.
        abort_unless(auth()->user()->hasPermission('finance.manage', app('current.company')) || $this->canEdit(), 403);

        $company = app('current.company');
        $service = app(TaxEstimationService::class);
        $provision = $this->canEdit() && (bool) $company->financeSetting('tax.provision', false);

        foreach (TaxProfile::query()->get() as $profile) {
            foreach ([0, 1, 2] as $back) {
                $service->estimate($company, $profile, now()->subMonthsNoOverflow($back)->startOfMonth(), $provision);
            }
        }

        session()->flash('status', 'Estimativas recalculadas (mês atual e dois anteriores).');
    }

    public function render()
    {
        $profiles = TaxProfile::query()->with('branches:id,name')->orderBy('cnpj_root')->get();
        $estimates = TaxEstimate::query()->with('entry:id,status,amount,settled_amount')->orderByDesc('month')->limit(36)->get()->groupBy('tax_profile_id');
        $history = TaxRevenueHistory::query()->orderByDesc('month')->limit(24)->get();

        return view('livewire.admin.finance.taxes', [
            'profileModels' => $profiles,
            'estimates' => $estimates,
            'history' => $history,
            'canEdit' => $this->canEdit(),
            'regimes' => TaxProfile::REGIMES,
        ])->layout('layouts.app', ['title' => 'Impostos']);
    }
}
