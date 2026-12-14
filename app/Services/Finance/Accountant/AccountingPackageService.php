<?php

namespace App\Services\Finance\Accountant;

use App\Jobs\BuildAccountingPackageJob;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Models\FinanceAccountingPackage;
use App\Models\FinanceCategory;
use App\Models\FinanceEntry;
use App\Models\FinanceSettlement;
use App\Models\FinanceTransfer;
use App\Models\FiscalExport;
use App\Models\Order;
use App\Models\TaxEstimate;
use App\Services\Finance\FinanceReportService;
use App\Services\Fiscal\FiscalMonthlyExportService;
use App\Support\Money;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Pacote mensal do contador (docs/plano-modulo-financeiro.md §11.1): ZIP com CSVs do mês, DRE e
 * memória do imposto em PDF e as notas do lote fiscal já gerado. Vendas e imposto são estimativas
 * gerenciais; quem apura é o contador (isso vai no LEIA-ME do pacote).
 */
class AccountingPackageService
{
    public function __construct(private readonly FinanceReportService $reports) {}

    public function request(Company $company, CarbonImmutable $month, ?int $userId): FinanceAccountingPackage
    {
        return FinanceAccountingPackage::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'month' => $month->startOfMonth()->toDateString(),
            'status' => FinanceAccountingPackage::STATUS_PENDING,
            'requested_by' => $userId,
        ]);
    }

    /**
     * Pede o pacote e põe na fila. Sem lote fiscal do mês (empresa toda, produção) gerado depois do fim do mês,
     * abre o lote primeiro e o pacote é montado quando o ZIP das notas fica pronto: o admin não precisa passar
     * por Notas fiscais antes. Um pacote em andamento por mês: clique repetido devolve null.
     */
    public function queue(Company $company, CarbonImmutable $month, ?int $userId): ?FinanceAccountingPackage
    {
        $month = $month->startOfMonth();

        $running = FinanceAccountingPackage::withoutGlobalScopes()->where('company_id', $company->id)
            ->whereDate('month', $month->toDateString())
            ->whereIn('status', [FinanceAccountingPackage::STATUS_PENDING, FinanceAccountingPackage::STATUS_BUILDING])->exists();

        if ($running) {
            return null;
        }

        $package = $this->request($company, $month, $userId);
        $job = new BuildAccountingPackageJob($package->id);

        if ($this->needsFiscalLot($company, $month)) {
            try {
                if (app(FiscalMonthlyExportService::class)->start($company->id, $userId, $month->format('Y-m'), 'producao', null, $job)) {
                    return $package;
                }
            } catch (Throwable $e) {
                // Sem fila para o lote: o pacote sai sem as notas (o LEIA-ME avisa).
                report($e);
            }
        }

        dispatch($job);

        return $package;
    }

    /** Lote fiscal a gerar: módulo fiscal ligado e nenhum lote da empresa toda pronto (ou em andamento) que cubra o mês inteiro. */
    private function needsFiscalLot(Company $company, CarbonImmutable $month): bool
    {
        if (! $company->canUseFiscalNotes()) {
            return false;
        }

        $exports = $this->companyLots($company, $month)->whereIn('status', ['processing', 'ready', 'partial'])->get(['id', 'status', 'created_at']);

        // Lote em andamento: não abre outro (o pacote sai com o último pronto, ou sem notas e com aviso).
        if ($exports->contains('status', 'processing')) {
            return false;
        }

        $monthEnd = Carbon::instance($month->endOfMonth());

        return ! $exports->contains(fn ($e) => $e->created_at !== null && $e->created_at->gt($monthEnd));
    }

    /** Lotes de produção da empresa toda (sem filial) na competência. */
    private function companyLots(Company $company, CarbonImmutable $month): \Illuminate\Database\Eloquent\Builder
    {
        return FiscalExport::withoutGlobalScopes()->where('company_id', $company->id)->where('month', $month->format('Y-m'))
            ->where('environment', 'producao')->whereNull('branch_id');
    }

    /** Monta o ZIP. Qualquer falha marca o pacote como `failed` com mensagem curta (detalhe no log). */
    public function build(FinanceAccountingPackage $package): void
    {
        $company = Company::findOrFail($package->company_id);
        $month = CarbonImmutable::parse($package->month)->startOfMonth();
        $disk = Storage::disk('local');
        $directory = 'finance-packages/'.$company->id;
        $relative = $directory.'/'.$package->filename();
        $temporary = null;
        $zip = new ZipArchive;
        $open = false;

        $package->update(['status' => FinanceAccountingPackage::STATUS_BUILDING, 'error' => null]);

        try {
            $disk->makeDirectory($directory);
            $temporary = $disk->path($relative.'.tmp');

            if ($zip->open($temporary, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Não foi possível criar o arquivo do pacote.');
            }
            $open = true;

            $warnings = [];
            $files = [];
            $add = function (string $name, string $content) use ($zip, &$files) {
                if (! $zip->addFromString($name, $content)) {
                    throw new RuntimeException("Não foi possível gravar {$name} no pacote.");
                }
                $files[] = $name;
            };

            $add('vendas_diarias.csv', $this->dailySales($company, $month)->toString());

            foreach (['in' => 'recebimentos.csv', 'out' => 'pagamentos.csv'] as $direction => $name) {
                $add($name, $this->settlements($company, $month, $direction)->toString());
            }

            $add('titulos_abertos.csv', $this->openEntries($company, $month)->toString());
            $add('transferencias.csv', $this->transfers($company, $month)->toString());

            foreach ($this->statements($company, $month) as $name => $csv) {
                $add($name, $csv->toString());
            }

            [$ledger, $ledgerWarnings] = $this->ledgerLines($company, $month);
            $warnings = array_merge($warnings, $ledgerWarnings);
            if ($ledger !== null) {
                $add('lancamentos_contabeis.csv', $ledger->toString());
            }

            $add('dre.pdf', $this->drePdf($company, $month));

            if (($taxPdf = $this->taxPdf($company, $month)) !== null) {
                $add('imposto_estimado.pdf', $taxPdf);
            } else {
                $warnings[] = 'Sem estimativa de imposto do mês: abra Financeiro > Impostos para gerar.';
            }

            foreach ($this->fiscalNotes($company, $month, $zip, $warnings) as $name) {
                $files[] = $name;
            }

            $add('LEIA-ME.txt', $this->readme($company, $month, $files, $warnings));

            if (! $zip->close()) {
                throw new RuntimeException('Não foi possível concluir o pacote.');
            }
            $open = false;

            if (! $disk->move($relative.'.tmp', $relative)) {
                throw new RuntimeException('Não foi possível armazenar o pacote.');
            }

            $package->update([
                'status' => FinanceAccountingPackage::STATUS_READY, 'path' => $relative, 'files_count' => count($files),
                'size_bytes' => (int) $disk->size($relative), 'warnings' => $warnings ?: null, 'built_at' => now(),
            ]);
        } catch (Throwable $e) {
            if ($open) {
                @$zip->close();
            }
            if ($temporary !== null) {
                $disk->delete($relative.'.tmp');
            }

            // Só o tipo da falha vai ao log (nada de valor, nome de fornecedor ou CNPJ).
            report($e);
            $package->update(['status' => FinanceAccountingPackage::STATUS_FAILED, 'error' => 'Falha ao montar o pacote. Tente de novo.']);
        }
    }

    private function dailySales(Company $company, CarbonImmutable $month): CsvBuilder
    {
        $confirmed = "'".implode("','", Order::CONFIRMED_STATUSES)."'";
        $csv = new CsvBuilder(['Dia', 'Filial', 'Canal', 'Forma de pagamento', 'Pedidos', 'Bruto (itens)', 'Descontos', 'Taxa de entrega', 'Taxa de serviço', 'Couvert', 'Total', 'Com NFC-e', 'Sem NFC-e', 'Cancelados (qtd)', 'Cancelados (valor)']);

        $rows = DB::table('orders')
            ->leftJoin('branches', 'branches.id', '=', 'orders.branch_id')
            ->where('orders.company_id', $company->id)->whereNull('orders.staff_user_id')
            ->whereBetween('orders.created_at', [$month->startOfDay(), $month->endOfMonth()->endOfDay()])
            ->groupByRaw('DATE(orders.created_at), branches.name, orders.channel, orders.payment_method')
            ->orderByRaw('DATE(orders.created_at), branches.name, orders.channel, orders.payment_method')
            ->selectRaw("DATE(orders.created_at) as day, branches.name as branch, orders.channel as channel, orders.payment_method as method,
                SUM(CASE WHEN orders.status IN ({$confirmed}) THEN 1 ELSE 0 END) as orders_count,
                SUM(CASE WHEN orders.status IN ({$confirmed}) THEN orders.subtotal ELSE 0 END) as gross,
                SUM(CASE WHEN orders.status IN ({$confirmed}) THEN COALESCE(orders.discount, 0) + COALESCE(orders.manual_discount, 0) ELSE 0 END) as discounts,
                SUM(CASE WHEN orders.status IN ({$confirmed}) THEN orders.delivery_fee ELSE 0 END) as delivery,
                SUM(CASE WHEN orders.status IN ({$confirmed}) THEN COALESCE(orders.service_fee, 0) ELSE 0 END) as service,
                SUM(CASE WHEN orders.status IN ({$confirmed}) THEN COALESCE(orders.couvert_fee, 0) ELSE 0 END) as couvert,
                SUM(CASE WHEN orders.status IN ({$confirmed}) THEN orders.total ELSE 0 END) as total,
                SUM(CASE WHEN orders.status IN ({$confirmed}) AND EXISTS (SELECT 1 FROM fiscal_notes WHERE fiscal_notes.order_id = orders.id AND fiscal_notes.status = 'authorized') THEN 1 ELSE 0 END) as with_note,
                SUM(CASE WHEN orders.status IN ('cancelled','refunded') THEN 1 ELSE 0 END) as cancelled_count,
                SUM(CASE WHEN orders.status IN ('cancelled','refunded') THEN orders.total ELSE 0 END) as cancelled_total")
            ->cursor();

        foreach ($rows as $r) {
            if ((int) $r->orders_count === 0 && (int) $r->cancelled_count === 0) {
                continue;
            }
            $csv->add([
                $r->day, $r->branch ?? '', $r->channel ?? '', $r->method ?? '', (int) $r->orders_count,
                CsvBuilder::money(Money::toCents($r->gross)), CsvBuilder::money(Money::toCents($r->discounts)),
                CsvBuilder::money(Money::toCents($r->delivery)), CsvBuilder::money(Money::toCents($r->service)),
                CsvBuilder::money(Money::toCents($r->couvert)), CsvBuilder::money(Money::toCents($r->total)),
                (int) $r->with_note, (int) $r->orders_count - (int) $r->with_note,
                (int) $r->cancelled_count, CsvBuilder::money(Money::toCents($r->cancelled_total)),
            ]);
        }

        return $csv;
    }

    private function settlements(Company $company, CarbonImmutable $month, string $direction): CsvBuilder
    {
        $csv = new CsvBuilder(['Data da baixa', 'Conta', 'Filial', 'Descrição', 'Documento', 'Contraparte', 'CNPJ/CPF', 'Categoria', 'Valor do título', 'Juros', 'Multa', 'Desconto', 'Taxa', 'Retenção', 'Efeito no caixa', 'Estorno', 'Observação']);

        FinanceSettlement::withoutGlobalScopes()->where('company_id', $company->id)
            ->whereDate('settled_at', '>=', $month->toDateString())->whereDate('settled_at', '<=', $month->endOfMonth()->toDateString())
            ->whereHas('entry', fn ($q) => $q->withoutGlobalScopes()->where('direction', $direction))
            ->with([
                'account' => fn ($q) => $q->withoutGlobalScopes(),
                'entry' => fn ($q) => $q->withoutGlobalScopes(),
                'entry.category' => fn ($q) => $q->withoutGlobalScopes(),
                'entry.branch' => fn ($q) => $q->withoutGlobalScopes(),
                'entry.supplier' => fn ($q) => $q->withoutGlobalScopes(),
            ])
            ->orderBy('settled_at')->orderBy('id')
            ->chunkById(500, function ($chunk) use ($csv) {
                foreach ($chunk as $s) {
                    $e = $s->entry;
                    $csv->add([
                        $s->settled_at->format('Y-m-d'), $s->account?->name, $e->branch?->name, $e->description, $e->document_number,
                        $e->supplier?->name ?? $e->counterparty_name, $e->supplier?->document, $e->category?->name,
                        CsvBuilder::money(Money::toCents($s->amount)), CsvBuilder::money(Money::toCents($s->interest)), CsvBuilder::money(Money::toCents($s->fine)),
                        CsvBuilder::money(Money::toCents($s->discount)), CsvBuilder::money(Money::toCents($s->fee)), CsvBuilder::money(Money::toCents($s->tax_withheld)),
                        CsvBuilder::money($s->cashCents()), $s->reverses_id ? 'sim' : '', $s->notes,
                    ]);
                }
            });

        return $csv;
    }

    private function openEntries(Company $company, CarbonImmutable $month): CsvBuilder
    {
        $end = $month->endOfMonth()->toDateString();
        $csv = new CsvBuilder(['Tipo', 'Vencimento', 'Competência', 'Filial', 'Descrição', 'Documento', 'Contraparte', 'Categoria', 'Valor', 'Baixado até o fim do mês', 'Em aberto']);

        FinanceEntry::withoutGlobalScopes()->where('company_id', $company->id)
            ->where('status', '!=', FinanceEntry::STATUS_CANCELLED)->whereDate('competence_date', '<=', $end)
            ->with(['category' => fn ($q) => $q->withoutGlobalScopes(), 'branch' => fn ($q) => $q->withoutGlobalScopes(), 'supplier' => fn ($q) => $q->withoutGlobalScopes()])
            ->orderBy('due_date')->orderBy('id')
            ->chunkById(500, function ($chunk) use ($csv, $end) {
                $settled = FinanceSettlement::withoutGlobalScopes()->whereIn('entry_id', $chunk->pluck('id'))->whereDate('settled_at', '<=', $end)
                    ->groupBy('entry_id')->selectRaw('entry_id, SUM(amount) as total')->pluck('total', 'entry_id');

                foreach ($chunk as $e) {
                    $paid = Money::toCents($settled[$e->id] ?? 0);
                    $open = Money::toCents($e->amount) - $paid;
                    if ($open <= 0) {
                        continue;
                    }
                    $csv->add([
                        $e->direction === 'in' ? 'A receber' : 'A pagar', $e->due_date->format('Y-m-d'), $e->competence_date->format('Y-m-d'), $e->branch?->name,
                        $e->description, $e->document_number, $e->supplier?->name ?? $e->counterparty_name, $e->category?->name,
                        CsvBuilder::money(Money::toCents($e->amount)), CsvBuilder::money($paid), CsvBuilder::money($open),
                    ]);
                }
            });

        return $csv;
    }

    private function transfers(Company $company, CarbonImmutable $month): CsvBuilder
    {
        $csv = new CsvBuilder(['Data', 'Origem', 'Destino', 'Valor', 'Tarifa', 'Descrição', 'Estorno']);

        FinanceTransfer::withoutGlobalScopes()->where('company_id', $company->id)
            ->whereDate('transferred_at', '>=', $month->toDateString())->whereDate('transferred_at', '<=', $month->endOfMonth()->toDateString())
            ->with(['fromAccount' => fn ($q) => $q->withoutGlobalScopes(), 'toAccount' => fn ($q) => $q->withoutGlobalScopes()])
            ->orderBy('transferred_at')->orderBy('id')
            ->chunkById(500, function ($chunk) use ($csv) {
                foreach ($chunk as $t) {
                    $csv->add([$t->transferred_at->format('Y-m-d'), $t->fromAccount?->name, $t->toAccount?->name, CsvBuilder::money(Money::toCents($t->amount)), CsvBuilder::money(Money::toCents($t->fee)), $t->description, $t->reverses_id ? 'sim' : '']);
                }
            });

        return $csv;
    }

    /** @return array<string, CsvBuilder> um arquivo por conta com extrato no mês */
    private function statements(Company $company, CarbonImmutable $month): array
    {
        $files = [];
        $accounts = FinanceAccount::withoutGlobalScopes()->where('company_id', $company->id)
            ->whereIn('id', BankTransaction::withoutGlobalScopes()->where('company_id', $company->id)
                ->whereDate('posted_at', '>=', $month->toDateString())->whereDate('posted_at', '<=', $month->endOfMonth()->toDateString())->select('account_id'))
            ->get();

        foreach ($accounts as $account) {
            $csv = new CsvBuilder(['Data', 'Histórico', 'Favorecido', 'Valor', 'Situação', 'Ligado a']);

            BankTransaction::withoutGlobalScopes()->where('company_id', $company->id)->where('account_id', $account->id)
                ->whereDate('posted_at', '>=', $month->toDateString())->whereDate('posted_at', '<=', $month->endOfMonth()->toDateString())
                ->with(['matches.settlement.entry' => fn ($q) => $q->withoutGlobalScopes(), 'matches.transfer'])
                ->orderBy('posted_at')->orderBy('id')
                ->chunkById(500, function ($chunk) use ($csv) {
                    foreach ($chunk as $tx) {
                        $links = $tx->matches->map(fn ($m) => $m->settlement?->entry?->description ?? ($m->transfer ? 'Transferência: '.$m->transfer->description : null))->filter()->implode(' | ');
                        $csv->add([$tx->posted_at->format('Y-m-d'), $tx->memo, $tx->payee, CsvBuilder::money(Money::toCents($tx->amount)), ['matched' => 'conciliado', 'ignored' => 'ignorado', 'unmatched' => 'não identificado'][$tx->status] ?? $tx->status, $links]);
                    }
                });

            $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(\Illuminate\Support\Str::ascii($account->name))), '-') ?: 'conta';
            $files['extrato_conciliado_'.$slug.'-'.$account->id.'.csv'] = $csv;
        }

        return $files;
    }

    /**
     * Lançamentos por baixa e transferência com o de-para (débito/crédito). Só sai com de-para
     * preenchido; linhas sem código ficam de fora e viram aviso. É sugestão para o contador revisar.
     *
     * @return array{0:?CsvBuilder, 1:list<string>}
     */
    private function ledgerLines(Company $company, CarbonImmutable $month): array
    {
        $hasMapping = FinanceCategory::withoutGlobalScopes()->where('company_id', $company->id)->whereNotNull('accounting_code')->where('accounting_code', '!=', '')->exists()
            || FinanceAccount::withoutGlobalScopes()->where('company_id', $company->id)->whereNotNull('accounting_code')->where('accounting_code', '!=', '')->exists();

        if (! $hasMapping) {
            return [null, ['De-para contábil não preenchido: lancamentos_contabeis.csv não foi gerado.']];
        }

        $csv = new CsvBuilder(['Data', 'Conta débito', 'Conta crédito', 'Valor', 'Histórico']);
        $skipped = [];
        $from = $month->toDateString();
        $to = $month->endOfMonth()->toDateString();

        $settlements = FinanceSettlement::withoutGlobalScopes()->where('company_id', $company->id)
            ->whereDate('settled_at', '>=', $from)->whereDate('settled_at', '<=', $to)
            ->with(['account' => fn ($q) => $q->withoutGlobalScopes(), 'entry' => fn ($q) => $q->withoutGlobalScopes(), 'entry.category' => fn ($q) => $q->withoutGlobalScopes()])
            ->orderBy('settled_at')->orderBy('id')->cursor();

        foreach ($settlements as $s) {
            $cents = $s->cashCents();
            $bank = trim((string) $s->account?->accounting_code);
            $category = trim((string) $s->entry->category?->accounting_code);

            if ($cents === 0) {
                continue;
            }
            if ($bank === '' || $category === '') {
                $skipped[$bank === '' ? 'conta: '.$s->account?->name : 'categoria: '.($s->entry->category?->name ?? 'sem categoria')] = true;

                continue;
            }

            // Entrada: débito no banco, crédito na receita. Saída: o inverso. Estorno (valor negativo) inverte o par.
            [$debit, $credit] = $s->entry->direction === 'in' ? [$bank, $category] : [$category, $bank];
            if ($cents < 0) {
                [$debit, $credit] = [$credit, $debit];
            }
            $csv->add([$s->settled_at->format('d/m/Y'), $debit, $credit, CsvBuilder::money(abs($cents)), mb_substr((string) $s->entry->description, 0, 120)]);
        }

        $transfers = FinanceTransfer::withoutGlobalScopes()->where('company_id', $company->id)
            ->whereDate('transferred_at', '>=', $from)->whereDate('transferred_at', '<=', $to)
            ->with(['fromAccount' => fn ($q) => $q->withoutGlobalScopes(), 'toAccount' => fn ($q) => $q->withoutGlobalScopes()])
            ->orderBy('transferred_at')->orderBy('id')->cursor();

        foreach ($transfers as $t) {
            $origin = trim((string) $t->fromAccount?->accounting_code);
            $target = trim((string) $t->toAccount?->accounting_code);

            if ($origin === '' || $target === '') {
                $skipped['conta: '.($origin === '' ? $t->fromAccount?->name : $t->toAccount?->name)] = true;

                continue;
            }
            $csv->add([$t->transferred_at->format('d/m/Y'), $target, $origin, CsvBuilder::money(Money::toCents($t->amount)), mb_substr((string) ($t->description ?: 'Transferência entre contas'), 0, 120)]);
        }

        $warnings = $skipped === [] ? [] : ['Lançamentos sem código no de-para ficaram de fora do lancamentos_contabeis.csv ('.implode('; ', array_keys($skipped)).').'];

        return [$csv, $warnings];
    }

    private function drePdf(Company $company, CarbonImmutable $month): string
    {
        $dre = $this->reports->dre($company, Carbon::instance($month->toMutable()), Carbon::instance($month->endOfMonth()->toMutable()), FinanceReportService::BASIS_ACCRUAL, null);

        return Pdf::loadView('pdf.finance-dre', ['company' => $company, 'month' => $month, 'dre' => $dre])->setPaper('a4')->output();
    }

    private function taxPdf(Company $company, CarbonImmutable $month): ?string
    {
        $estimates = TaxEstimate::withoutGlobalScopes()->where('company_id', $company->id)->whereDate('month', $month->toDateString())
            ->with(['profile' => fn ($q) => $q->withoutGlobalScopes()])->get();

        if ($estimates->isEmpty()) {
            return null;
        }

        return Pdf::loadView('pdf.finance-tax', ['company' => $company, 'month' => $month, 'estimates' => $estimates])->setPaper('a4')->output();
    }

    /**
     * Copia para notas/ o lote fiscal mais recente do mês (produção, empresa toda). queue() gera o lote antes
     * quando falta.
     *
     * @return list<string> nomes gravados no pacote
     */
    private function fiscalNotes(Company $company, CarbonImmutable $month, ZipArchive $target, array &$warnings): array
    {
        // Só lote da empresa toda: o de uma filial deixaria as outras de fora sem aviso.
        $export = $this->companyLots($company, $month)->whereIn('status', ['ready', 'partial'])->whereNotNull('path')->latest('id')->first();

        $disk = Storage::disk('local');

        if (! $export || ! $disk->exists($export->path)) {
            $warnings[] = $company->canUseFiscalNotes()
                ? 'Sem lote fiscal do mês (nenhuma nota de produção na competência ou lote ainda em geração): os XMLs ficaram de fora.'
                : 'Notas fiscais desligadas na empresa: o pacote não leva XMLs.';

            return [];
        }

        $source = new ZipArchive;
        if ($source->open($disk->path($export->path)) !== true) {
            $warnings[] = 'O lote fiscal do mês não pôde ser lido; os XMLs ficaram de fora.';

            return [];
        }

        $names = [];
        for ($i = 0; $i < $source->numFiles; $i++) {
            $name = (string) $source->getNameIndex($i);
            // Nome vindo de ZIP: nada de caminho absoluto ou subida de diretório.
            if ($name === '' || str_ends_with($name, '/') || str_contains($name, '..') || str_starts_with($name, '/')) {
                continue;
            }
            $body = $source->getFromIndex($i);
            if ($body !== false && $target->addFromString('notas/'.$name, $body)) {
                $names[] = 'notas/'.$name;
            }
        }
        $source->close();

        if ($export->status === 'partial') {
            $warnings[] = 'O lote fiscal do mês tem pendências (veja notas/relatorio.csv).';
        }

        return $names;
    }

    private function readme(Company $company, CarbonImmutable $month, array $files, array $warnings): string
    {
        $lines = [
            'Pacote do contador — '.$company->name,
            'Competência: '.$month->format('m/Y'),
            'Gerado em: '.now()->format('d/m/Y H:i'),
            'Arquivos: '.count($files),
            '',
            'Leia antes de usar:',
            '- DRE, vendas e imposto são estimativas gerenciais do Veddi. Não substituem a apuração do contador (PGDAS-D, guias e obrigações acessórias).',
            '- vendas_diarias.csv usa a data de criação do pedido; cancelados aparecem em colunas separadas.',
            '- titulos_abertos.csv mostra o que ainda estava em aberto no último dia do mês (títulos cancelados ficam de fora).',
            '- Valores de baixa: "Efeito no caixa" = valor + juros + multa − desconto − taxa − retenção; estorno aparece com valor negativo.',
            '- lancamentos_contabeis.csv é sugestão pelo de-para de contas cadastrado no Veddi, em regime de caixa (data da baixa). Revise antes de importar.',
            '- O layout de importação do Domínio Sistemas ainda não está disponível neste pacote.',
        ];

        if ($warnings !== []) {
            $lines[] = '';
            $lines[] = 'Avisos:';
            foreach ($warnings as $warning) {
                $lines[] = '- '.$warning;
            }
        }

        return implode("\n", $lines)."\n";
    }
}
