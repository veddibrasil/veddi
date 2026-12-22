<?php

namespace App\Livewire\Admin\Stock;

use App\Livewire\Admin\Stock\Concerns\EnsuresSupplyStockModule;
use App\Models\Branch;
use App\Models\PurchaseQuote;
use App\Models\StockItem;
use App\Models\Supplier;
use App\Services\Supply\PurchaseQuoteService;
use App\Support\Stock\StockCsvBuilder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Quotes extends Component
{
    use EnsuresSupplyStockModule;
    use WithPagination;

    #[Url(as: 'branch')]
    public ?int $branchId = null;

    public string $title = '';

    public int $expiresInDays = 3;

    public array $selectedSupplierIds = [];

    public array $quoteLines = [
        ['stock_item_id' => '', 'quantity' => '1'],
    ];

    public ?int $selectedQuoteId = null;

    // Micro-modal: adicionar WhatsApp ao fornecedor sem sair de Cotações (M2.5)
    public bool $showPhoneModal = false;

    public ?int $phoneSupplierId = null;

    public string $phoneSupplierName = '';

    public string $phoneInput = '';

    public function mount(): void
    {
        abort_unless(config('stock.quotes_enabled', true), 404);
        $company = $this->ensureSupplyStockModule();

        if (! Gate::allows('supplies.view')) {
            abort(403);
        }

        $locked = auth()->user()?->lockedBranchId($company);
        $allowedBranchIds = Branch::withModule('stock')->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->when($locked !== null, fn ($q) => $q->whereKey($locked))
            ->orderBy('name')
            ->pluck('id');

        if ($locked !== null) {
            $this->branchId = $allowedBranchIds->contains($locked) ? $locked : null;
        } elseif (! $this->branchId || ! $allowedBranchIds->contains($this->branchId)) {
            $this->branchId = $allowedBranchIds->first();
        }

        $this->title = 'Cotação '.now()->format('d/m/Y');

        $prefill = session()->pull('stock.quote_prefill');
        if (is_array($prefill) && (int) ($prefill['company_id'] ?? 0) === $company->id) {
            $prefillBranch = isset($prefill['branch_id']) ? (int) $prefill['branch_id'] : null;
            if ($prefillBranch && $allowedBranchIds->contains($prefillBranch)) {
                $this->branchId = $prefillBranch;
            }
            if (! empty($prefill['title'])) {
                $this->title = mb_substr((string) $prefill['title'], 0, 140);
            }
            $validItemIds = StockItem::where('company_id', $company->id)->active()->pluck('id')->flip();
            $lines = [];
            foreach ((array) ($prefill['items'] ?? []) as $line) {
                $itemId = (int) ($line['stock_item_id'] ?? 0);
                $qty = (float) ($line['quantity'] ?? 0);
                if ($itemId > 0 && $qty > 0 && $validItemIds->has($itemId)) {
                    $lines[] = [
                        'stock_item_id' => (string) $itemId,
                        'quantity' => (string) round($qty, 3),
                    ];
                }
            }
            if ($lines !== []) {
                $this->quoteLines = $lines;
            }
            $validSupplierIds = Supplier::where('company_id', $company->id)->pluck('id')->flip();
            $prefillSuppliers = array_values(array_filter(
                array_map('intval', (array) ($prefill['supplier_ids'] ?? [])),
                fn (int $id) => $validSupplierIds->has($id),
            ));
            if ($prefillSuppliers !== []) {
                $this->selectedSupplierIds = $prefillSuppliers;
            }
        }
    }

    public function addLine(): void
    {
        $this->quoteLines[] = ['stock_item_id' => '', 'quantity' => '1'];
    }

    public function removeLine(int $index): void
    {
        if (count($this->quoteLines) > 1) {
            array_splice($this->quoteLines, $index, 1);
        }
    }

    public function createQuote(PurchaseQuoteService $service): void
    {
        $this->authorize('supplies.receive');

        $company = app('current.company');
        $branch = $this->resolveBranch();
        abort_unless($branch, 404);

        $this->validate([
            'title' => ['required', 'string', 'max:140'],
            'expiresInDays' => ['required', 'integer', 'min:1', 'max:30'],
            'selectedSupplierIds' => ['required', 'array', 'min:1'],
            'quoteLines' => ['required', 'array', 'min:1'],
            'quoteLines.*.stock_item_id' => ['required', 'integer', 'distinct'],
            'quoteLines.*.quantity' => ['required', 'numeric', 'min:0.001'],
        ], [
            'title.required' => 'Dê um título para a cotação.',
            'expiresInDays.min' => 'A cotação precisa ficar aberta por pelo menos 1 dia.',
            'expiresInDays.max' => 'A cotação pode ficar aberta por no máximo 30 dias.',
            'selectedSupplierIds.required' => 'Escolha ao menos um fornecedor para receber o link.',
            'selectedSupplierIds.min' => 'Escolha ao menos um fornecedor para receber o link.',
            'quoteLines.*.stock_item_id.required' => 'Escolha o insumo.',
            'quoteLines.*.stock_item_id.distinct' => 'Este insumo já está na lista.',
            'quoteLines.*.quantity.required' => 'Informe a quantidade.',
            'quoteLines.*.quantity.min' => 'A quantidade deve ser maior que zero.',
        ]);

        $items = array_map(fn (array $l) => [
            'stock_item_id' => (int) $l['stock_item_id'],
            'quantity' => (float) $l['quantity'],
        ], $this->quoteLines);

        $quote = $service->createQuote(
            $branch,
            $this->title,
            $items,
            array_map('intval', $this->selectedSupplierIds),
            now()->addDays($this->expiresInDays),
            auth()->id(),
        );

        $this->selectedQuoteId = $quote->id;
        $this->selectedSupplierIds = [];
        $this->quoteLines = [['stock_item_id' => '', 'quantity' => '1']];
        session()->flash('status', "Cotação '{$quote->title}' criada com links exclusivos para cada fornecedor.");
    }

    public function selectQuote(int $quoteId): void
    {
        $this->selectedQuoteId = $this->findQuote($quoteId)->id;
    }

    public function closeQuote(int $quoteId, PurchaseQuoteService $service): void
    {
        $this->authorize('supplies.receive');

        try {
            $service->closeQuote($this->findQuote($quoteId));
            session()->flash('status', 'Cotação encerrada. Novos envios pelos fornecedores foram bloqueados.');
        } catch (ValidationException $e) {
            session()->flash('error', collect($e->errors())->flatten()->first() ?: 'Não foi possível encerrar a cotação.');
        }
    }

    public function cancelQuote(int $quoteId, PurchaseQuoteService $service): void
    {
        $this->authorize('supplies.receive');

        try {
            $service->cancelQuote($this->findQuote($quoteId));
            session()->flash('status', 'Cotação cancelada.');
        } catch (ValidationException $e) {
            session()->flash('error', collect($e->errors())->flatten()->first() ?: 'Não foi possível cancelar a cotação.');
        }
    }

    public function reopenQuote(int $quoteId, PurchaseQuoteService $service): void
    {
        $this->authorize('supplies.receive');

        try {
            $service->reopenQuote($this->findQuote($quoteId));
            session()->flash('status', 'Cotação reaberta para novas respostas.');
        } catch (ValidationException $e) {
            session()->flash('error', collect($e->errors())->flatten()->first() ?: 'Não foi possível reabrir a cotação.');
        }
    }

    public function openSupplierPhoneModal(int $supplierId): void
    {
        $this->authorize('suppliers.manage');

        $company = app('current.company');
        $supplier = Supplier::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->findOrFail($supplierId);

        $this->phoneSupplierId = $supplier->id;
        $this->phoneSupplierName = $supplier->name;
        $this->phoneInput = (string) ($supplier->phone ?? '');
        $this->resetErrorBag(['phoneInput']);
        $this->showPhoneModal = true;
    }

    public function saveSupplierPhone(): void
    {
        $this->authorize('suppliers.manage');

        $validated = $this->validate([
            'phoneInput' => ['required', 'string', 'max:20'],
        ], [
            'phoneInput.required' => 'Informe o telefone/WhatsApp do fornecedor.',
        ]);

        $company = app('current.company');
        $supplier = Supplier::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->findOrFail((int) $this->phoneSupplierId);

        $supplier->update(['phone' => trim($validated['phoneInput'])]);

        $this->showPhoneModal = false;
        $this->phoneSupplierId = null;
        $this->phoneSupplierName = '';
        $this->phoneInput = '';
        session()->flash('status', "WhatsApp de '{$supplier->name}' atualizado.");
    }

    public function exportCsv(?int $quoteId = null, ?PurchaseQuoteService $service = null): mixed
    {
        $this->ensureSupplyStockModule();
        abort_unless(Gate::allows('supplies.view'), 403);

        $targetId = $quoteId ?? $this->selectedQuoteId;
        $quote = $targetId
            ? $this->findQuote($targetId)->load(['items.stockItem', 'invites.supplier', 'invites.responses'])
            : null;

        if (! $quote) {
            session()->flash('error', 'Selecione uma cotação para exportar.');

            return null;
        }

        $service ??= app(PurchaseQuoteService::class);
        $comparison = $service->compare($quote);
        $header = ['item', 'quantidade', 'unidade'];
        foreach ($quote->invites as $inv) {
            $header[] = ($inv->supplier?->name ?? "Fornecedor #{$inv->supplier_id}").' (R$)';
        }

        return StockCsvBuilder::streamDownload(
            "cotacao-{$quote->id}.csv",
            $header,
            function (callable $emit) use ($quote, $comparison): void {
                foreach ($quote->items as $item) {
                    $row = [
                        $item->stockItem?->name ?? '',
                        StockCsvBuilder::decimal((float) $item->quantity, 3),
                        $item->unit_name ?? '',
                    ];
                    foreach ($quote->invites as $inv) {
                        $resp = $inv->responses->firstWhere('quote_item_id', $item->id);
                        if ($resp && $resp->available && $resp->unit_price_cents > 0) {
                            $row[] = StockCsvBuilder::money($resp->unit_price_cents / 100);
                        } elseif ($resp && ! $resp->available) {
                            $row[] = 'Indisponivel';
                        } else {
                            $row[] = '';
                        }
                    }
                    $emit($row);
                }

                $freightRow = ['Frete', '', ''];
                $totalRow = ['Total com frete', '', ''];
                foreach ($quote->invites as $inv) {
                    $freightRow[] = $inv->responded_at ? StockCsvBuilder::money($inv->freight_cents / 100) : '';
                    $totalCents = $comparison['totals_by_invite'][$inv->id] ?? null;
                    $totalRow[] = $totalCents !== null ? StockCsvBuilder::money($totalCents / 100) : '';
                }
                $emit($freightRow);
                $emit($totalRow);
            }
        );
    }

    /** Cada insumo vai para o fornecedor de menor preço (pode gerar mais de uma entrada). */
    public function convertBestToEntries(int $quoteId, PurchaseQuoteService $service): void
    {
        $this->authorize('supplies.receive');

        $this->runConversion($this->findQuote($quoteId), $service, []);
    }

    /** Todos os insumos que o fornecedor escolhido respondeu como disponíveis vão para uma entrada só dele. */
    public function convertToSupplier(int $quoteId, int $inviteId, PurchaseQuoteService $service): void
    {
        $this->authorize('supplies.receive');

        $quote = $this->findQuote($quoteId)->load('invites.responses', 'items');
        $invite = $quote->invites->firstWhere('id', $inviteId);
        abort_unless($invite, 404);

        $map = [];
        foreach ($quote->items as $item) {
            $resp = $invite->responses->firstWhere('quote_item_id', $item->id);
            if ($resp && $resp->available && $resp->unit_price_cents > 0) {
                $map[$item->id] = $invite->id;
            }
        }

        if ($map === []) {
            session()->flash('error', 'Este fornecedor ainda não enviou preços para os itens da cotação.');

            return;
        }

        $this->runConversion($quote, $service, $map);
    }

    private function runConversion(PurchaseQuote $quote, PurchaseQuoteService $service, array $map): void
    {
        if ($quote->status === 'converted') {
            session()->flash('error', 'Esta cotação já virou entrada de estoque.');

            return;
        }

        try {
            $entries = $service->convertToDraftEntries($quote, $map);
        } catch (\Illuminate\Validation\ValidationException $e) {
            session()->flash('error', collect($e->errors())->flatten()->first() ?: 'Não foi possível gerar as entradas.');

            return;
        }

        $this->selectedQuoteId = $quote->id;
        session()->flash('drafts_link', true);
        session()->flash('status', count($entries) === 1
            ? 'Entrada em rascunho gerada. Confira os valores e lance em Entradas quando a mercadoria chegar.'
            : count($entries).' entradas em rascunho geradas (uma por fornecedor). Confira os valores e lance em Entradas quando a mercadoria chegar.');
    }

    private function findQuote(int $quoteId): PurchaseQuote
    {
        $company = app('current.company');
        $locked = auth()->user()?->lockedBranchId($company);

        return PurchaseQuote::query()
            ->where('company_id', $company->id)
            ->when($locked !== null, fn ($q) => $q->where('branch_id', $locked))
            ->findOrFail($quoteId);
    }

    private function resolveBranch(): ?Branch
    {
        $company = app('current.company');
        $locked = auth()->user()?->lockedBranchId($company);
        $id = $locked ?? $this->branchId;

        return $id
            ? Branch::withModule('stock')->withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('active', true)
                ->when($locked !== null, fn ($q) => $q->whereKey($locked))
                ->find($id)
            : null;
    }

    public function render(PurchaseQuoteService $service)
    {
        $company = app('current.company');
        $locked = auth()->user()?->lockedBranchId($company);
        $branches = Branch::withModule('stock')->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->when($locked !== null, fn ($q) => $q->whereKey($locked))
            ->orderBy('name')
            ->get();
        $branch = $this->resolveBranch();
        $allowedBranchIds = $branches->pluck('id')->all();

        $quotes = $allowedBranchIds !== []
            ? PurchaseQuote::query()
                ->where('company_id', $company->id)
                ->whereIn('branch_id', $allowedBranchIds)
                ->when($branch, fn ($q) => $q->where('branch_id', $branch->id))
                ->with(['items.stockItem', 'invites.supplier', 'invites.responses'])
                ->latest('id')
                ->paginate(15)
            : new \Illuminate\Pagination\LengthAwarePaginator([], 0, 15);

        $activeQuote = $this->selectedQuoteId
            ? ($quotes->getCollection()->firstWhere('id', $this->selectedQuoteId)
                ?? PurchaseQuote::query()
                    ->where('company_id', $company->id)
                    ->whereIn('branch_id', $allowedBranchIds)
                    ->with(['items.stockItem', 'invites.supplier', 'invites.responses'])
                    ->find($this->selectedQuoteId))
            : $quotes->getCollection()->first();

        $comparison = $activeQuote ? $service->compare($activeQuote) : null;

        return view('livewire.admin.stock.quotes', [
            'company' => $company,
            'branches' => $branches,
            'suppliers' => Supplier::where('company_id', $company->id)->orderBy('name')->get(['id', 'name', 'phone']),
            'stockItems' => StockItem::where('company_id', $company->id)->active()->orderBy('name')->get(['id', 'name', 'unit']),
            'quotes' => $quotes,
            'activeQuote' => $activeQuote,
            'comparison' => $comparison,
            'canReceive' => Gate::allows('supplies.receive'),
            'canManageSuppliers' => Gate::allows('suppliers.manage'),
        ])->layout('layouts.app', ['title' => 'Cotações de compra']);
    }
}
