<?php

namespace App\Livewire\Admin\Stock;

use App\Models\Branch;
use App\Models\PurchaseQuote;
use App\Models\StockItem;
use App\Models\Supplier;
use App\Services\Supply\PurchaseQuoteService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Component;

class Quotes extends Component
{
    #[Url(as: 'branch')]
    public ?int $branchId = null;

    public string $title = '';

    public int $expiresInDays = 3;

    public array $selectedSupplierIds = [];

    public array $quoteLines = [
        ['stock_item_id' => '', 'quantity' => '1'],
    ];

    public ?int $selectedQuoteId = null;

    public function mount(): void
    {
        abort_unless(config('stock.quotes_enabled', true), 404);
        if (! Gate::allows('supplies.view')) {
            abort(403);
        }

        $company = app('current.company');
        $locked = auth()->user()?->lockedBranchId($company);
        $this->branchId = $locked ?? $this->branchId ?? $company->branches()->where('active', true)->value('id');
        $this->title = 'Cotação '.now()->format('d/m/Y');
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
            'quoteLines.*.stock_item_id' => ['required', 'integer'],
            'quoteLines.*.quantity' => ['required', 'numeric', 'min:0.001'],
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

    public function convertBestToEntries(int $quoteId, PurchaseQuoteService $service): void
    {
        $this->authorize('supplies.receive');
        $company = app('current.company');

        $quote = PurchaseQuote::query()
            ->where('company_id', $company->id)
            ->findOrFail($quoteId);

        $entries = $service->convertToDraftEntries($quote);
        session()->flash('status', count($entries).' rascunho(s) de entrada gerado(s) a partir dos menores preços.');
    }

    private function resolveBranch(): ?Branch
    {
        $company = app('current.company');
        $locked = auth()->user()?->lockedBranchId($company);
        $id = $locked ?? $this->branchId;

        return $id ? Branch::withoutGlobalScopes()->where('company_id', $company->id)->find($id) : null;
    }

    public function render(PurchaseQuoteService $service)
    {
        $company = app('current.company');
        $branches = Branch::withoutGlobalScopes()->where('company_id', $company->id)->where('active', true)->orderBy('name')->get();
        $branch = $this->resolveBranch();

        $quotes = PurchaseQuote::query()
            ->where('company_id', $company->id)
            ->when($branch, fn ($q) => $q->where('branch_id', $branch->id))
            ->with(['items.stockItem', 'invites.supplier', 'invites.responses'])
            ->latest('id')
            ->limit(20)
            ->get();

        $activeQuote = $this->selectedQuoteId
            ? $quotes->firstWhere('id', $this->selectedQuoteId)
            : $quotes->first();

        $comparison = $activeQuote ? $service->compare($activeQuote) : null;

        return view('livewire.admin.stock.quotes', [
            'branches' => $branches,
            'suppliers' => Supplier::where('company_id', $company->id)->orderBy('name')->get(['id', 'name', 'phone']),
            'stockItems' => StockItem::where('company_id', $company->id)->active()->orderBy('name')->get(['id', 'name', 'unit']),
            'quotes' => $quotes,
            'activeQuote' => $activeQuote,
            'comparison' => $comparison,
            'canReceive' => Gate::allows('supplies.receive'),
        ])->layout('layouts.app', ['title' => 'Cotações de compra']);
    }
}
