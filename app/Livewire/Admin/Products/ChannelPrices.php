<?php

namespace App\Livewire\Admin\Products;

use App\Models\Branch;
use App\Models\ChannelPriceRule;
use App\Models\PriceSchedule;
use App\Models\PriceScheduleItem;
use App\Models\Product;
use App\Models\ProductChannelPrice;
use App\Services\Catalog\ProductPriceResolver;
use App\Support\MoneyInput;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Preços por canal e Happy Hour (M-Card-2). Tudo que é gravado aqui é só regra: o preço final
 * sai de ProductPriceResolver no servidor, no chat, PDV, totem, API e cardápio dos marketplaces.
 */
class ChannelPrices extends Component
{
    /** rules | products | schedules */
    #[Url(as: 'aba', except: 'rules')]
    public string $tab = 'rules';

    /** Filial das regras: '' = todas as filiais (regra da empresa). */
    public string $branchScope = '';

    #[Locked]
    public ?int $lockedBranchId = null;

    /** @var array<string, array{markup_pct: string, round_to: string, active: bool}> */
    public array $rules = [];

    // Preço por produto
    public string $productSearch = '';

    public ?int $productId = null;

    public string $overrideChannel = 'ifood';

    public string $overrideMode = 'markup_pct';

    public string $overrideValue = '';

    public string $overrideRound = 'none';

    // Happy Hour
    public ?int $scheduleId = null;

    public bool $showScheduleForm = false;

    public string $scheduleName = '';

    /** @var array<int, string> */
    public array $scheduleDays = [];

    public string $scheduleStart = '17:00';

    public string $scheduleEnd = '19:00';

    /** @var array<int, string> */
    public array $scheduleChannels = [];

    /** @var array<int, array{product_id: string, promo_type: string, promo_value: string}> */
    public array $scheduleItems = [];

    public function mount(): void
    {
        $user = auth()->user();
        $company = app('current.company');

        abort_unless($user->isSuperAdmin() || $user->hasPermission('products.update', $company), 403);
        abort_unless(ProductPriceResolver::enabledForCompany($company), 404);

        $this->lockedBranchId = $user->isSuperAdmin() ? null : $user->lockedBranchId($company);

        if ($this->lockedBranchId) {
            $this->branchScope = (string) $this->lockedBranchId;
        }

        if (! in_array($this->tab, ['rules', 'products', 'schedules'], true)) {
            $this->tab = 'rules';
        }

        $this->loadRules();
    }

    public function updatedBranchScope(): void
    {
        $this->branchScope = (string) ($this->scopeBranchId() ?? '');
        $this->loadRules();
    }

    // ---------------------------------------------------------------- regras por canal

    public function saveRules(): void
    {
        $branchId = $this->scopeBranchId();
        $companyId = $this->companyId();
        $this->resetErrorBag();

        $parsed = [];
        $hasError = false;

        foreach (ProductPriceResolver::CHANNELS as $channel) {
            $row = $this->rules[$channel] ?? ['markup_pct' => '', 'round_to' => 'none', 'active' => false];
            $pct = MoneyInput::parse((string) ($row['markup_pct'] ?? ''));
            $round = in_array($row['round_to'] ?? 'none', ProductPriceResolver::ROUNDINGS, true) ? $row['round_to'] : 'none';

            if ($pct !== null && ($pct < -90 || $pct > 300)) {
                $this->addError("rules.{$channel}.markup_pct", 'Use um percentual entre -90% e 300%.');
                $hasError = true;

                continue;
            }

            $parsed[$channel] = [
                'pct' => $pct,
                'round' => $round,
                'active' => (bool) ($row['active'] ?? true),
            ];
        }

        if ($hasError) {
            return;
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($parsed, $branchId, $companyId) {
            foreach ($parsed as $channel => $entry) {
                $existing = ChannelPriceRule::query()->where('channel', $channel)
                    ->where(fn ($q) => $branchId ? $q->where('branch_id', $branchId) : $q->whereNull('branch_id'))
                    ->first();

                if ($entry['pct'] === null || (float) $entry['pct'] === 0.0) {
                    $existing?->delete();

                    continue;
                }

                ChannelPriceRule::query()->updateOrCreate(
                    ['id' => $existing?->id],
                    [
                        'company_id' => $companyId,
                        'branch_id' => $branchId,
                        'channel' => $channel,
                        'markup_pct' => round($entry['pct'], 2),
                        'round_to' => $entry['round'],
                        'active' => $entry['active'],
                    ],
                );
            }
        });

        $this->loadRules();
        session()->flash('status', 'Regras por canal salvas');
    }

    // ---------------------------------------------------------------- preço por produto

    public function selectProduct(int $productId): void
    {
        $this->productId = Product::query()->whereKey($productId)->value('id');
        $this->resetErrorBag();
    }

    public function saveOverride(): void
    {
        $this->validate([
            'productId' => ['required', 'integer'],
            'overrideChannel' => ['required', Rule::in(ProductPriceResolver::CHANNELS)],
            'overrideMode' => ['required', Rule::in(ProductChannelPrice::MODES)],
            'overrideRound' => ['required', Rule::in(ProductPriceResolver::ROUNDINGS)],
            'overrideValue' => ['required', 'string'],
        ], [], ['overrideValue' => 'valor']);

        $product = Product::query()->findOrFail($this->productId);
        $value = MoneyInput::parse($this->overrideValue);

        if ($value === null || ($this->overrideMode === 'fixed' && $value <= 0) || ($this->overrideMode === 'markup_pct' && ($value < -90 || $value > 300)) || abs($value) > 99999) {
            $this->addError('overrideValue', $this->overrideMode === 'markup_pct' ? 'Use um percentual entre -90% e 300%.' : 'Informe um valor maior que zero.');

            return;
        }

        $branchId = $this->scopeBranchId();
        $existing = ProductChannelPrice::query()->where('product_id', $product->id)->where('channel', $this->overrideChannel)
            ->where(fn ($q) => $branchId ? $q->where('branch_id', $branchId) : $q->whereNull('branch_id'))
            ->first();

        ProductChannelPrice::query()->updateOrCreate(
            ['id' => $existing?->id],
            [
                'company_id' => $this->companyId(), 'branch_id' => $branchId, 'product_id' => $product->id,
                'channel' => $this->overrideChannel, 'mode' => $this->overrideMode, 'value' => round($value, 2),
                'round_to' => $this->overrideMode === 'fixed' ? 'none' : $this->overrideRound,
            ],
        );

        $this->overrideValue = '';
        session()->flash('status', 'Preço do canal salvo');
    }

    public function deleteOverride(int $overrideId): void
    {
        $override = ProductChannelPrice::query()->findOrFail($overrideId);
        $this->assertBranchAllowed($override->branch_id);
        $override->delete();
        session()->flash('status', 'Preço do canal removido');
    }

    // ---------------------------------------------------------------- Happy Hour

    public function newSchedule(): void
    {
        $this->resetScheduleForm();
        $this->showScheduleForm = true;
    }

    public function editSchedule(int $scheduleId): void
    {
        $schedule = PriceSchedule::query()->with('items')->findOrFail($scheduleId);
        $this->assertBranchAllowed($schedule->branch_id);

        $this->scheduleId = $schedule->id;
        $this->scheduleName = $schedule->name;
        $this->scheduleDays = array_map('strval', (array) $schedule->days_of_week);
        $this->scheduleStart = substr((string) $schedule->starts_at, 0, 5);
        $this->scheduleEnd = substr((string) $schedule->ends_at, 0, 5);
        $this->scheduleChannels = array_values((array) $schedule->channels);
        $this->branchScope = (string) ($schedule->branch_id ?? '');
        $this->loadRules();
        $this->scheduleItems = $schedule->items->map(fn (PriceScheduleItem $item) => [
            'product_id' => (string) $item->product_id,
            'promo_type' => $item->promo_type,
            'promo_value' => number_format((float) $item->promo_value, 2, ',', ''),
        ])->all();
        $this->showScheduleForm = true;
    }

    public function addScheduleItem(): void
    {
        $this->scheduleItems[] = ['product_id' => '', 'promo_type' => 'percent_off', 'promo_value' => ''];
    }

    public function removeScheduleItem(int $index): void
    {
        unset($this->scheduleItems[$index]);
        $this->scheduleItems = array_values($this->scheduleItems);
    }

    public function saveSchedule(): void
    {
        $this->validate([
            'scheduleName' => ['required', 'string', 'max:80'],
            'scheduleDays' => ['required', 'array', 'min:1'],
            'scheduleDays.*' => ['integer', 'between:0,6'],
            'scheduleStart' => ['required', 'date_format:H:i'],
            'scheduleEnd' => ['required', 'date_format:H:i'],
            'scheduleChannels' => ['array'],
            'scheduleChannels.*' => [Rule::in(ProductPriceResolver::DIRECT_CHANNELS)],
            'scheduleItems' => ['required', 'array', 'min:1'],
            'scheduleItems.*.product_id' => ['required', 'integer'],
            'scheduleItems.*.promo_type' => ['required', Rule::in(['fixed', 'percent_off'])],
            'scheduleItems.*.promo_value' => ['required', 'string'],
        ], [
            'scheduleDays.required' => 'Escolha pelo menos um dia.',
            'scheduleItems.required' => 'Inclua pelo menos um produto.',
        ], ['scheduleName' => 'nome', 'scheduleStart' => 'início', 'scheduleEnd' => 'fim']);

        $items = [];
        $validProductIds = Product::query()->whereIn('id', array_column($this->scheduleItems, 'product_id'))->pluck('id')->all();

        foreach ($this->scheduleItems as $index => $item) {
            $value = MoneyInput::parse((string) $item['promo_value']);

            if (! in_array((int) $item['product_id'], $validProductIds, true)) {
                $this->addError("scheduleItems.{$index}.product_id", 'Produto inválido.');

                return;
            }

            if ($value === null || $value <= 0 || ($item['promo_type'] === 'percent_off' && $value >= 100)) {
                $this->addError("scheduleItems.{$index}.promo_value", $item['promo_type'] === 'percent_off' ? 'Desconto entre 1% e 99%.' : 'Informe o preço do Happy Hour.');

                return;
            }

            $items[(int) $item['product_id']] = ['promo_type' => $item['promo_type'], 'promo_value' => round($value, 2)];
        }

        $branchId = $this->scopeBranchId();

        DB::transaction(function () use ($items, $branchId) {
            $schedule = $this->scheduleId
                ? PriceSchedule::query()->findOrFail($this->scheduleId)
                : new PriceSchedule(['company_id' => $this->companyId(), 'active' => true]);

            if ($schedule->exists) {
                $this->assertBranchAllowed($schedule->branch_id);
            }

            $schedule->fill([
                'branch_id' => $branchId,
                'name' => trim($this->scheduleName),
                'days_of_week' => array_values(array_unique(array_map('intval', $this->scheduleDays))),
                'starts_at' => $this->scheduleStart.':00',
                'ends_at' => $this->scheduleEnd.':00',
                'channels' => array_values($this->scheduleChannels) ?: null,
            ])->save();

            $schedule->items()->whereNotIn('product_id', array_keys($items))->delete();

            foreach ($items as $productId => $data) {
                PriceScheduleItem::query()->updateOrCreate(
                    ['price_schedule_id' => $schedule->id, 'product_id' => $productId],
                    $data,
                );
            }
        });

        $this->showScheduleForm = false;
        $this->resetScheduleForm();
        session()->flash('status', 'Happy Hour salvo');
    }

    public function toggleSchedule(int $scheduleId): void
    {
        $schedule = PriceSchedule::query()->findOrFail($scheduleId);
        $this->assertBranchAllowed($schedule->branch_id);
        $schedule->update(['active' => ! $schedule->active]);
    }

    public function deleteSchedule(int $scheduleId): void
    {
        $schedule = PriceSchedule::query()->findOrFail($scheduleId);
        $this->assertBranchAllowed($schedule->branch_id);
        $schedule->delete();
        session()->flash('status', 'Happy Hour excluído');
    }

    public function cancelSchedule(): void
    {
        $this->showScheduleForm = false;
        $this->resetScheduleForm();
    }

    public function render()
    {
        $resolver = app(ProductPriceResolver::class);
        $product = $this->productId ? Product::query()->find($this->productId) : null;

        return view('livewire.admin.products.channel-prices', [
            'channels' => collect(ProductPriceResolver::CHANNELS)->mapWithKeys(fn ($c) => [$c => ProductPriceResolver::channelLabel($c)])->all(),
            'directChannels' => ProductPriceResolver::DIRECT_CHANNELS,
            'roundings' => ['none' => 'Sem arredondar', '0.10' => 'Para cima, ,10', '0.50' => 'Para cima, ,50', '0.90' => 'Termina em ,90', '1.00' => 'Real inteiro'],
            'branches' => $this->branches(),
            'searchResults' => $this->searchProducts(),
            'product' => $product,
            'preview' => $product ? $resolver->previewAllChannels($product, $this->scopeBranchId()) : [],
            'overrides' => $product ? ProductChannelPrice::query()->with('branch')->where('product_id', $product->id)
                ->when($this->lockedBranchId, fn ($q) => $q->where('branch_id', $this->lockedBranchId))
                ->orderBy('channel')->get() : collect(),
            'overrideCount' => ProductChannelPrice::query()->when($this->lockedBranchId, fn ($q) => $q->where('branch_id', $this->lockedBranchId))->count(),
            'schedules' => PriceSchedule::query()->with(['branch', 'items.product'])
                ->when($this->lockedBranchId, fn ($q) => $q->where('branch_id', $this->lockedBranchId))
                ->orderBy('name')->get(),
            'productOptions' => Product::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'price']),
            'weekDays' => ['0' => 'Dom', '1' => 'Seg', '2' => 'Ter', '3' => 'Qua', '4' => 'Qui', '5' => 'Sex', '6' => 'Sáb'],
        ]);
    }

    private function loadRules(): void
    {
        $branchId = $this->scopeBranchId();
        $existing = ChannelPriceRule::query()
            ->where(fn ($q) => $branchId ? $q->where('branch_id', $branchId) : $q->whereNull('branch_id'))
            ->get()->keyBy('channel');

        $this->rules = collect(ProductPriceResolver::CHANNELS)->mapWithKeys(function (string $channel) use ($existing) {
            $rule = $existing->get($channel);

            return [$channel => [
                'markup_pct' => $rule ? number_format((float) $rule->markup_pct, 2, ',', '') : '',
                'round_to' => $rule?->round_to ?? '0.90',
                'active' => $rule ? (bool) $rule->active : true,
            ]];
        })->all();
    }

    private function searchProducts(): Collection
    {
        $term = trim($this->productSearch);

        if (mb_strlen($term) < 2) {
            return collect();
        }

        return Product::query()->where('name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%')
            ->orderBy('name')->limit(8)->get(['id', 'name', 'price']);
    }

    private function branches(): Collection
    {
        return Branch::query()->where('active', true)
            ->when($this->lockedBranchId, fn ($q) => $q->whereKey($this->lockedBranchId))
            ->orderBy('name')->get(['id', 'name']);
    }

    /** Filial válida desta empresa (papel preso a uma filial nunca escolhe outra). */
    private function scopeBranchId(): ?int
    {
        if ($this->lockedBranchId) {
            return $this->lockedBranchId;
        }

        if ($this->branchScope === '') {
            return null;
        }

        return Branch::query()->whereKey((int) $this->branchScope)->value('id');
    }

    private function assertBranchAllowed(?int $branchId): void
    {
        abort_if($this->lockedBranchId && (int) $branchId !== $this->lockedBranchId, 403);
    }

    private function resetScheduleForm(): void
    {
        $this->scheduleId = null;
        $this->scheduleName = '';
        $this->scheduleDays = [];
        $this->scheduleStart = '17:00';
        $this->scheduleEnd = '19:00';
        $this->scheduleChannels = [];
        $this->scheduleItems = [['product_id' => '', 'promo_type' => 'percent_off', 'promo_value' => '']];
        $this->resetErrorBag();
    }

    private function companyId(): int
    {
        return (int) app('current.company')->id;
    }
}
