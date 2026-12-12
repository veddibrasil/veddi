<?php

namespace App\Livewire\Admin\Finance;

use App\Models\Branch;
use App\Services\Finance\Accountant\CsvBuilder;
use App\Services\Finance\FinanceReportService;
use App\Services\Finance\FinanceSetupService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * DRE gerencial (docs/plano-modulo-financeiro.md §9). Só leitura: consolidado ou por filial, por
 * competência ou por caixa. Gerente de filial só vê a própria filial.
 */
class Dre extends Component
{
    #[Url(as: 'de')]
    public string $from = '';

    #[Url(as: 'ate')]
    public string $to = '';

    #[Url(as: 'base')]
    public string $basis = FinanceReportService::BASIS_ACCRUAL;

    #[Url(as: 'filial')]
    public string $branchFilter = '';

    /** '' = sem comparação; 'previous' = período anterior de mesma duração; 'year' = mesmo período do ano passado. */
    #[Url(as: 'comparar')]
    public string $compare = '';

    public function mount(): void
    {
        $company = app('current.company');

        abort_unless(auth()->user()->hasPermission('finance.view', $company) && auth()->user()->hasPermission('finance.reports', $company), 403);

        app(FinanceSetupService::class)->ensure($company);

        $this->from = $this->validDate($this->from) ?? now()->startOfMonth()->toDateString();
        $this->to = $this->validDate($this->to) ?? now()->toDateString();
        $this->basis = $this->basis === FinanceReportService::BASIS_CASH ? FinanceReportService::BASIS_CASH : FinanceReportService::BASIS_ACCRUAL;
        $this->compare = in_array($this->compare, ['previous', 'year'], true) ? $this->compare : '';
    }

    public function preset(string $name): void
    {
        [$this->from, $this->to] = match ($name) {
            'last_month' => [now()->subMonthNoOverflow()->startOfMonth()->toDateString(), now()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'year' => [now()->startOfYear()->toDateString(), now()->toDateString()],
            default => [now()->startOfMonth()->toDateString(), now()->toDateString()],
        };
    }

    private function validDate(string $value): ?string
    {
        try {
            return $value === '' ? null : Carbon::createFromFormat('Y-m-d', $value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * DRE do período escolhido e, se pedido, o do período comparado.
     *
     * @return array{dre:array, compare:?array, compareRange:?string, branches:\Illuminate\Support\Collection, locked:bool}
     */
    private function data(FinanceReportService $reports): array
    {
        $company = app('current.company');
        $locked = auth()->user()->lockedBranchId($company);

        $branches = Branch::query()->where('active', true)
            ->when($locked, fn ($q) => $q->whereKey($locked))->orderBy('name')->get(['id', 'name']);

        $branchId = $locked ?: ($this->branchFilter !== '' && $branches->contains('id', (int) $this->branchFilter) ? (int) $this->branchFilter : null);

        $from = Carbon::parse($this->validDate($this->from) ?? now()->startOfMonth()->toDateString());
        $to = Carbon::parse($this->validDate($this->to) ?? now()->toDateString());
        if ($to->lt($from)) {
            $to = $from->copy();
        }

        $dre = $reports->dre($company, $from, $to, $this->basis, $branchId);
        $compare = null;
        $range = null;

        if (in_array($this->compare, ['previous', 'year'], true)) {
            if ($this->compare === 'year') {
                $cFrom = $from->copy()->subYearNoOverflow();
                $cTo = $to->copy()->subYearNoOverflow();
            } else {
                $days = $from->diffInDays($to) + 1;
                $cTo = $from->copy()->subDay();
                $cFrom = $cTo->copy()->subDays($days - 1);
            }

            $compare = $reports->dre($company, $cFrom, $cTo, $this->basis, $branchId);
            $range = $cFrom->format('d/m/Y').' a '.$cTo->format('d/m/Y');
        }

        return ['dre' => $dre, 'compare' => $compare, 'compareRange' => $range, 'branches' => $branches, 'locked' => (bool) $locked];
    }

    /** Chave estável de cada valor do DRE para casar período e comparação. */
    private function flatten(array $dre): array
    {
        $map = [];
        foreach ($dre['sections'] as $section) {
            $map['sec:'.$section['key']] = $section['total'];
            foreach ($section['lines'] as $line) {
                $map['line:'.$section['key'].':'.$line['label']] = $line['cents'];
            }
        }
        foreach ($dre['subtotals'] as $key => $cents) {
            $map['sub:'.$key] = $cents;
        }

        return $map;
    }

    public function exportCsv(FinanceReportService $reports)
    {
        $data = $this->data($reports);
        $dre = $data['dre'];
        $previous = $data['compare'] ? $this->flatten($data['compare']) : null;

        $header = ['Seção', 'Linha', 'Valor'];
        if ($previous !== null) {
            array_push($header, 'Comparativo ('.$data['compareRange'].')', 'Variação %');
        }
        $csv = new CsvBuilder($header);

        $row = function (string $section, string $line, string $key, int $cents) use ($csv, $previous) {
            $cells = [$section, $line, CsvBuilder::money($cents)];
            if ($previous !== null) {
                $before = $previous[$key] ?? 0;
                array_push($cells, CsvBuilder::money($before), $before === 0 ? '' : number_format(($cents - $before) / abs($before) * 100, 1, ',', ''));
            }
            $csv->add($cells);
        };

        $subAfter = ['deductions' => 'net_revenue', 'cogs' => 'gross_profit', 'variable_expenses' => 'contribution_margin', 'marketing' => 'ebitda', 'financial' => 'result_before_tax', 'income_tax' => 'net_result'];
        $subLabel = ['net_revenue' => 'Receita líquida', 'gross_profit' => 'Lucro bruto', 'contribution_margin' => 'Margem de contribuição', 'ebitda' => 'Resultado operacional', 'result_before_tax' => 'Resultado antes dos impostos', 'net_result' => 'Resultado líquido'];

        foreach ($dre['sections'] as $section) {
            $row($section['label'], 'Total', 'sec:'.$section['key'], $section['total']);
            foreach ($section['lines'] as $line) {
                $row($section['label'], $line['label'], 'line:'.$section['key'].':'.$line['label'], $line['cents']);
            }
            if (isset($subAfter[$section['key']])) {
                $key = $subAfter[$section['key']];
                $row('Resultado', $subLabel[$key], 'sub:'.$key, $dre['subtotals'][$key]);
            }
        }

        $name = 'dre-'.$dre['from'].'-a-'.$dre['to'].'-'.($dre['basis'] === FinanceReportService::BASIS_CASH ? 'caixa' : 'competencia').'.csv';

        return response()->streamDownload(fn () => print ($csv->toString()), $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function exportPdf(FinanceReportService $reports)
    {
        $data = $this->data($reports);
        $dre = $data['dre'];
        $from = Carbon::parse($dre['from']);
        $to = Carbon::parse($dre['to']);
        $branch = $dre['branch_id'] ? $data['branches']->firstWhere('id', $dre['branch_id']) : null;

        $pdf = Pdf::loadView('pdf.finance-dre', [
            'company' => app('current.company'), 'month' => $from, 'dre' => $dre,
            'periodLabel' => $from->format('d/m/Y').' a '.$to->format('d/m/Y'),
            'basisLabel' => $dre['basis'] === FinanceReportService::BASIS_CASH ? 'por caixa' : 'por competência',
            'scopeLabel' => $branch ? 'filial '.$branch->name : 'consolidado',
        ])->setPaper('a4')->output();

        return response()->streamDownload(fn () => print ($pdf), 'dre-'.$dre['from'].'-a-'.$dre['to'].'.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function render(FinanceReportService $reports)
    {
        $data = $this->data($reports);

        return view('livewire.admin.finance.dre', [
            'dre' => $data['dre'],
            'previous' => $data['compare'] ? $this->flatten($data['compare']) : null,
            'compareRange' => $data['compareRange'],
            'branches' => $data['branches'],
            'locked' => $data['locked'],
        ])->layout('layouts.app', ['title' => 'DRE']);
    }
}
