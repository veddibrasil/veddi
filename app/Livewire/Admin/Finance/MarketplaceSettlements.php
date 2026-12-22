<?php

namespace App\Livewire\Admin\Finance;

use App\Enums\OrderChannel;
use App\Exceptions\Finance\FinanceException;
use App\Models\FinanceMarketplaceSettlement;
use App\Services\Finance\FinanceSetupService;
use App\Services\Finance\Marketplace\MarketplaceSettlementCsvParser;
use App\Services\Finance\Marketplace\MarketplaceSettlementService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Repasse real dos marketplaces (docs/plano-modulo-financeiro.md F7). O lojista sobe o relatório de repasse do
 * portal (CSV) e o sistema compara a comissão cobrada com a prevista no recebível; a diferença vira ajuste com motivo.
 */
class MarketplaceSettlements extends Component
{
    use WithFileUploads;
    use WithPagination;

    #[Url(as: 'canal')]
    public string $channel = 'ifood';

    #[Url(as: 'status')]
    public string $statusFilter = '';

    public $upload = null;

    #[Locked]
    public bool $needsMap = false;

    /** @var list<string> */
    #[Locked]
    public array $header = [];

    #[Locked]
    public array $csvSample = [];

    /** @var array<string, string> */
    public array $map = ['order' => '', 'gross' => '', 'commission' => '', 'net' => '', 'ref' => '', 'has_header' => '1'];

    /** @var array<string, int>|null */
    #[Locked]
    public ?array $result = null;

    #[Computed]
    public function previewRows(): array
    {
        return app(MarketplaceSettlementCsvParser::class)->mappedSample($this->csvSample, $this->settlementMap());
    }

    public function mount(): void
    {
        $company = app('current.company');
        $user = auth()->user();

        abort_unless($user->hasPermission('finance.view', $company) && $user->hasPermission('finance.reconcile', $company), 403);
        abort_if($user->lockedBranchId($company), 403);

        app(FinanceSetupService::class)->ensure($company);
        $this->channel = $this->validChannel($this->channel)->value;
    }

    private function validChannel(string $value): OrderChannel
    {
        $channel = OrderChannel::tryFrom($value);

        return $channel?->isMarketplace() ? $channel : OrderChannel::Ifood;
    }

    public function updatedChannel(): void
    {
        $this->reset('upload');
        $this->updatedUpload();
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedUpload(): void
    {
        $this->reset('needsMap', 'header', 'csvSample', 'result', 'map');
        $this->resetValidation();
    }

    public function import(MarketplaceSettlementCsvParser $parser, MarketplaceSettlementService $service): void
    {
        $company = app('current.company');
        abort_unless(auth()->user()->hasPermission('finance.reconcile', $company), 403);

        $this->validate(['upload' => ['required', 'file', 'max:5120', 'extensions:csv,txt']], [], ['upload' => 'arquivo']);

        try {
            $content = (string) file_get_contents($this->upload->getRealPath());

            if (! $this->needsMap) {
                $preview = $parser->preview($content);
                $this->csvSample = [$preview['header'], ...$preview['sample']];
                $this->map = $parser->suggest($preview['header']) + $this->map;
                $this->header = array_map(fn ($h, $i) => ($i + 1).' · '.mb_substr((string) $h, 0, 30), $preview['header'], array_keys($preview['header']));
                $this->needsMap = true;

                return;
            }

            $map = $this->settlementMap();

            $selected = array_filter($map, 'is_int');
            $ambiguous = $map['has_header'] ? $parser->ambiguous($this->csvSample[0]) : [];
            if (array_diff($ambiguous, array_keys($selected)) || count($selected) !== count(array_unique($selected))) {
                $this->addError('map', 'Escolha manualmente as colunas repetidas. Use uma coluna diferente para cada informação.');

                return;
            }

            if ($map['order'] === null || ($map['commission'] === null && ($map['gross'] === null || $map['net'] === null))) {
                $this->addError('map', 'Indique a coluna do pedido e a da comissão (ou as de valor bruto e líquido).');

                return;
            }

            $rows = $parser->parseSettlements($content, $map);
            if ($rows === []) {
                $this->addError('upload', 'Nenhuma linha válida no arquivo. Confira as colunas escolhidas.');

                return;
            }

            $this->result = $service->reconcile($company, $this->validChannel($this->channel), $rows, 'csv', auth()->id());
            $this->reset('upload', 'needsMap', 'header', 'csvSample', 'map');
            $this->resetPage();
        } catch (FinanceException $e) {
            $this->addError('upload', $e->getMessage());
        }
    }

    private function settlementMap(): array
    {
        $col = fn (string $key) => $this->map[$key] === '' ? null : ((int) $this->map[$key] - 1);

        return ['order' => $col('order'), 'gross' => $col('gross'), 'commission' => $col('commission'), 'net' => $col('net'), 'ref' => $col('ref'), 'has_header' => $this->map['has_header'] === '1'];
    }

    public function render()
    {
        $rows = FinanceMarketplaceSettlement::query()
            ->where('channel', $this->validChannel($this->channel)->value)
            ->when(in_array($this->statusFilter, ['matched', 'adjusted', 'unmatched'], true), fn ($q) => $q->where('status', $this->statusFilter))
            ->latest('id')->paginate(25);

        return view('livewire.admin.finance.marketplace-settlements', [
            'rows' => $rows,
            'channels' => collect(OrderChannel::cases())->filter(fn (OrderChannel $c) => $c->isMarketplace()),
        ])->layout('layouts.app', ['title' => 'Repasse dos marketplaces']);
    }
}
