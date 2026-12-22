<?php

namespace App\Livewire\Admin\Products;

use App\Jobs\ExtractMenuWithAiJob;
use App\Jobs\SuggestImportedRecipesJob;
use App\Models\MenuImportJob;
use App\Models\StockItem;
use App\Services\Catalog\DefaultMenuImportAiProvider;
use App\Services\Catalog\JotaJaMenu;
use App\Services\Catalog\MenuImportApplierService;
use App\Services\Catalog\MenuImportImages;
use App\Services\Catalog\MenuImportReview;
use App\Services\Catalog\MenuRecipeImportApplierService;
use App\Services\Catalog\MenuRecipeReview;
use App\Services\Catalog\PdfTextExtractor;
use App\Services\Catalog\ProductBulkUpdateService;
use App\Services\Company\SetupProgress;
use App\Services\ExternalApi\WebhookUrlGuard;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

class Import extends Component
{
    use \App\Livewire\Admin\Concerns\EmbeddedInSetup;
    use WithFileUploads;

    #[Locked]
    public string $setupBranchName = '';

    public string $sourceType = 'url';

    public string $sourceUrl = '';

    public $file = null;

    #[Locked]
    public ?int $activeJobId = null;

    public array $reviewRows = [];

    #[Locked]
    public ?int $activeRecipeJobId = null;

    public array $recipeRows = [];

    public ?int $expandedRow = null;

    public string $bulkField = 'category';

    public string $bulkMode = 'set';

    public string $bulkValue = '';

    public string $bulkNotice = '';

    public function mount(?int $branchId = null): void
    {
        abort_unless(config('ai.menu_import_enabled', true), 404);
        $this->authorizeCreate();

        $fromSetup = $this->setupStep !== null || request()->query('origem') === 'guia';
        if ($fromSetup) {
            $company = app('current.company');
            $user = auth()->user();
            abort_unless($user->hasPermission('company.settings', $company), 403);
            $targetBranchId = $branchId ?? $this->setupBranchId ?? request()->integer('filial');
            $branch = app(SetupProgress::class)->branches($company)->firstWhere('id', $targetBranchId);
            abort_unless($branch && $user->canAccessBranch($company, $branch->id), 404);
            $this->setupBranchId = $branch->id;
            $this->setupBranchName = $branch->name;
        }
    }

    public function startExtraction(MenuImportApplierService $applier, WebhookUrlGuard $urlGuard): void
    {
        $this->authorizeCreate();
        $company = app('current.company');
        $applier->assertDailyLimit($company);

        if ($this->sourceType === 'url') {
            $this->validate([
                'sourceUrl' => ['required', 'url', 'max:500'],
            ]);
            $refusal = $urlGuard->refusal($this->sourceUrl);
            if ($refusal !== null) {
                $this->addError('sourceUrl', $refusal);

                return;
            }
            $sourceRef = $this->sourceUrl;
        } else {
            $this->validate([
                'file' => ['required', 'file', 'max:10240', 'mimes:jpg,jpeg,png,webp,pdf,txt'],
            ]);
            $sourceRef = $this->file->store('menu-imports', 'local');
            $extension = strtolower($this->file->getClientOriginalExtension());
            $this->sourceType = match (true) {
                $extension === 'pdf' => 'pdf',
                $extension === 'txt' => 'text',
                default => 'image',
            };
        }

        $job = MenuImportJob::create([
            'company_id' => $company->id,
            'user_id' => auth()->id(),
            'source_type' => $this->sourceType,
            'source_ref' => $sourceRef,
            'status' => MenuImportJob::STATUS_QUEUED,
        ]);

        ExtractMenuWithAiJob::dispatch($job->id);
        $this->activeJobId = $job->id;
        $job = $job->fresh();
        $this->loadReviewRows($job);
        if ($job->status !== MenuImportJob::STATUS_FAILED) {
            session()->flash('status', $this->reviewRows !== []
                ? 'Cardápio lido. Revise os itens antes de importar.'
                : 'Extração iniciada. Esta tela atualiza quando terminar.');
        }
    }

    public function setSource(string $type): void
    {
        $this->sourceType = $type === 'url' ? 'url' : 'image';
        $this->file = null;
        $this->resetErrorBag();
    }

    public function selectJob(int $jobId): void
    {
        $this->authorizeCreate();
        $job = MenuImportJob::query()->where('company_id', app('current.company')->id)->findOrFail($jobId);
        $this->activeRecipeJobId = null;
        $this->recipeRows = [];
        $this->activeJobId = $job->id;
        $this->loadReviewRows($job);
    }

    public function rereadFile(DefaultMenuImportAiProvider $reader, PdfTextExtractor $pdf): void
    {
        $this->authorizeCreate();
        $job = MenuImportJob::query()->where('company_id', app('current.company')->id)
            ->where('status', MenuImportJob::STATUS_READY_FOR_REVIEW)
            ->whereIn('source_type', ['pdf', 'text', 'url'])->findOrFail($this->activeJobId);
        if ($job->source_type === 'url') {
            $this->resetValidation();
            if (! $this->refreshLink($job)) {
                $this->addError('rows', 'Não foi possível atualizar o link. Mantivemos a revisão anterior.');

                return;
            }
            $this->loadReviewRows($job);
            session()->flash('status', 'Link atualizado. Confira os detalhes antes de importar.');

            return;
        }
        $this->resetValidation();
        $file = $job->source_ref ? Storage::disk('local')->get($job->source_ref) : null;
        if (! $file) {
            $this->addError('rows', 'O arquivo original não está mais disponível. Envie o cardápio novamente.');

            return;
        }

        $text = $job->source_type === 'pdf' ? $pdf->extract($file) : $file;
        $payload = $reader->readText(mb_substr($text, 0, 200000));
        if (! $payload['categories']) {
            $this->addError('rows', 'Não encontramos produtos no texto. Mantivemos a revisão anterior.');

            return;
        }

        // Apenas a prévia muda. O resultado original continua disponível em Importações recentes.
        $job->extracted_payload = $payload;
        $this->loadReviewRows($job);
        session()->flash('status', 'Arquivo relido sem usar a cota diária. Confira os dados antes de importar.');
    }

    public function applyImport(MenuImportApplierService $applier): void
    {
        $this->authorizeCreate();
        if (! $this->activeJobId) {
            return;
        }

        $company = app('current.company');
        $job = MenuImportJob::query()->where('company_id', $company->id)->findOrFail($this->activeJobId);
        $stats = $applier->apply($company, $job, $this->reviewRows, $this->setupBranchId);

        $this->resetValidation();
        $this->reviewRows = [];
        $this->activeJobId = null;
        session()->flash('status', "Importação concluída: {$stats['products_created']} produto(s) e {$stats['categories_created']} categoria(s) criados.");
        if ($this->setupBranchId) {
            $this->redirect(route('admin.setup', ['passo' => 'produtos', 'filial' => $this->setupBranchId]));

            return;
        }

        if ($this->canManageRecipes && $stats['products_created'] > 0) {
            $this->activeRecipeJobId = $job->id;
            $this->recipeRows = [];
        }

        session()->flash('products_link', true);
    }

    #[Computed]
    public function canManageRecipes(): bool
    {
        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;

        return (bool) ($user && $company
            && $company->canUseSupplyStock()
            && $company->stock_module_enabled
            && ($user->isSuperAdmin() || $user->hasPermission('supplies.manage', $company)));
    }

    #[Computed]
    public function stockItems(): array
    {
        if (! $this->canManageRecipes || $this->recipeRows === []) {
            return [];
        }

        return StockItem::withoutGlobalScopes()
            ->where('company_id', app('current.company')->id)
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'unit', 'kind'])
            ->mapWithKeys(static fn (StockItem $item) => [
                $item->id => ['id' => $item->id, 'name' => $item->name, 'unit' => $item->unit, 'kind' => $item->kind],
            ])
            ->all();
    }

    public function selectRecipeJob(int $jobId): void
    {
        $this->authorizeManageRecipes();
        $job = MenuImportJob::query()
            ->where('company_id', app('current.company')->id)
            ->where('status', MenuImportJob::STATUS_APPLIED)
            ->findOrFail($jobId);

        $this->activeJobId = null;
        $this->reviewRows = [];
        $this->resetValidation();
        $this->activeRecipeJobId = $job->id;
        $this->loadRecipeRows($job);
    }

    public function startRecipeSuggestion(?int $jobId = null): void
    {
        $this->authorizeManageRecipes();
        $targetId = $jobId ?? $this->activeRecipeJobId;
        if (! $targetId) {
            return;
        }

        $company = app('current.company');
        $job = MenuImportJob::query()
            ->where('company_id', $company->id)
            ->where('status', MenuImportJob::STATUS_APPLIED)
            ->findOrFail($targetId);

        if (in_array($job->recipe_status, [
            MenuImportJob::RECIPE_STATUS_QUEUED,
            MenuImportJob::RECIPE_STATUS_GENERATING,
            MenuImportJob::RECIPE_STATUS_APPLIED,
        ], true)) {
            return;
        }

        if (empty($job->imported_product_ids)) {
            $this->addError('recipeRows', 'Esta importação não possui produtos vinculados para sugerir fichas técnicas.');

            return;
        }

        $claimed = MenuImportJob::query()
            ->where('company_id', $company->id)
            ->whereKey($job->id)
            ->where('status', MenuImportJob::STATUS_APPLIED)
            ->where(fn ($q) => $q->whereNull('recipe_status')->orWhereIn('recipe_status', [
                MenuImportJob::RECIPE_STATUS_FAILED,
                MenuImportJob::RECIPE_STATUS_READY_FOR_REVIEW,
            ]))
            ->update([
                'recipe_status' => MenuImportJob::RECIPE_STATUS_QUEUED,
                'recipe_error_message' => null,
            ]);

        if ($claimed === 0) {
            return;
        }

        $this->activeJobId = null;
        $this->reviewRows = [];
        $this->recipeRows = [];
        $this->resetValidation();
        $this->activeRecipeJobId = $job->id;

        SuggestImportedRecipesJob::dispatch($job->id);

        $job = $job->fresh();
        $this->loadRecipeRows($job);
        if ($job && $job->recipe_status !== MenuImportJob::RECIPE_STATUS_FAILED) {
            session()->flash('status', $this->recipeRows !== []
                ? 'Sugestões de ficha técnica prontas. Revise insumos e quantidades antes de salvar.'
                : 'Gerando sugestões de ficha técnica com IA. Esta tela atualiza sozinha quando terminar.');
        }
    }

    public function dismissRecipeStep(): void
    {
        $this->activeRecipeJobId = null;
        $this->recipeRows = [];
        $this->resetValidation('recipeRows');
    }

    public function markAllRecipes(bool $selected): void
    {
        foreach ($this->recipeRows as &$row) {
            $row['selected'] = $selected;
        }
    }

    public function addRecipeLine(int $productIndex): void
    {
        $this->authorizeManageRecipes();
        if (! isset($this->recipeRows[$productIndex])) {
            return;
        }

        $this->recipeRows[$productIndex]['lines'][] = [
            'stock_item_id' => '',
            'name' => '',
            'kind' => 'ingredient',
            'unit' => 'g',
            'quantity' => '',
            'context' => 'always',
            'archived_match' => false,
        ];
        $this->recipeRows[$productIndex]['selected'] = true;
    }

    public function removeRecipeLine(int $productIndex, int $lineIndex): void
    {
        $this->authorizeManageRecipes();
        if (! isset($this->recipeRows[$productIndex]['lines'][$lineIndex])) {
            return;
        }

        array_splice($this->recipeRows[$productIndex]['lines'], $lineIndex, 1);
        if ($this->recipeRows[$productIndex]['lines'] === []) {
            $this->recipeRows[$productIndex]['selected'] = false;
        }
    }

    public function updatedRecipeRows(mixed $value, string $key): void
    {
        if (! preg_match('/^(\d+)\.lines\.(\d+)\.stock_item_id$/', $key, $matches)) {
            return;
        }

        $pIdx = (int) $matches[1];
        $lIdx = (int) $matches[2];
        if (! isset($this->recipeRows[$pIdx]['lines'][$lIdx])) {
            return;
        }

        $stockItemId = is_numeric($value) ? (int) $value : 0;
        if ($stockItemId > 0 && isset($this->stockItems[$stockItemId])) {
            $item = $this->stockItems[$stockItemId];
            $this->recipeRows[$pIdx]['lines'][$lIdx]['name'] = $item['name'];
            $this->recipeRows[$pIdx]['lines'][$lIdx]['kind'] = $item['kind'];
            $this->recipeRows[$pIdx]['lines'][$lIdx]['unit'] = $item['unit'];
            $this->recipeRows[$pIdx]['lines'][$lIdx]['archived_match'] = false;
        }
    }

    public function applyRecipeImport(MenuRecipeImportApplierService $applier): void
    {
        $this->authorizeManageRecipes();
        if (! $this->activeRecipeJobId) {
            return;
        }

        $company = app('current.company');
        $job = MenuImportJob::query()
            ->where('company_id', $company->id)
            ->where('status', MenuImportJob::STATUS_APPLIED)
            ->findOrFail($this->activeRecipeJobId);

        $stats = $applier->apply($company, $job, $this->recipeRows);

        $this->resetValidation();
        $this->recipeRows = [];
        $this->activeRecipeJobId = null;

        $summary = "Fichas técnicas salvas: {$stats['products_updated']} produto(s) e {$stats['lines_created']} linha(s) adicionada(s)";
        if ($stats['stock_items_created'] > 0) {
            $summary .= ", com {$stats['stock_items_created']} novo(s) insumo(s) criado(s)";
        }
        session()->flash('status', $summary.'.');
        session()->flash('products_link', true);
    }

    #[Computed]
    public function availability(): array
    {
        return MenuImportReview::availability(app('current.company'));
    }

    #[Computed]
    public function priceChannels(): array
    {
        return MenuImportReview::priceChannels(app('current.company'), $this->availability);
    }

    public function markAll(bool $selected): void
    {
        foreach ($this->reviewRows as &$row) {
            $row['selected'] = $selected;
        }
    }

    public function applyBulk(): void
    {
        $this->authorizeCreate();
        $this->resetValidation();
        $this->bulkNotice = '';
        $field = $this->bulkField;
        $channelPrice = str_starts_with($field, 'channel_prices.');
        $boolean = $field === 'active' || str_starts_with($field, 'availability.');
        $allowed = ['category', 'active', 'price', 'promo_price',
            ...array_map(fn ($key) => "availability.$key", array_keys($this->availability)),
            ...array_map(fn ($key) => "channel_prices.$key", array_keys($this->priceChannels)),
        ];
        abort_unless(in_array($field, $allowed, true), 422);
        $modes = ['set'];
        if ($field === 'price' || $channelPrice) {
            array_push($modes, 'percent_up', 'percent_down', 'fixed_up', 'fixed_down');
        }
        if ($field === 'promo_price') {
            $modes[] = 'percentage';
        }
        if ($channelPrice || $field === 'promo_price') {
            $modes[] = 'clear';
        }
        $this->validate([
            'bulkMode' => ['required', Rule::in($modes)],
            'bulkValue' => match (true) {
                $this->bulkMode === 'clear' => 'nullable',
                $boolean => 'required|boolean',
                $field === 'category' => 'required|string|max:80',
                $this->bulkMode === 'percentage', $this->bulkMode === 'percent_down' => 'required|numeric|decimal:0,2|between:0.01,99.99',
                default => 'required|numeric|decimal:0,2|between:0.01,999999.99',
            },
        ], ['bulkValue.*' => 'Informe um valor válido para a alteração.']);
        $rows = $this->reviewRows;
        $count = 0;
        foreach ($rows as $index => &$row) {
            if (! $row['selected']) {
                continue;
            }
            if ($row['is_variant'] && ! $boolean && $field !== 'category' && $this->bulkMode !== 'clear') {
                $this->addError('bulkValue', 'Desmarque os produtos com variações para alterar preços em massa.');

                return;
            }
            $value = $boolean ? (bool) $this->bulkValue : $this->bulkValue;
            if ($this->bulkMode === 'clear') {
                $value = null;
            } elseif ($this->bulkMode !== 'set' && $field !== 'promo_price') {
                $current = data_get($row, $field);
                $base = filled($current) ? $current : $row['price'];
                if (! is_numeric($base) || $base <= 0) {
                    $this->addError('bulkValue', 'Preencha o preço do item '.($index + 1).' antes de reajustar.');

                    return;
                }
                $value = ProductBulkUpdateService::adjustPrice((float) $base, $this->bulkMode, (float) $value);
            }
            if ($field === 'promo_price') {
                $row['promo_type'] = $this->bulkMode === 'percentage' ? 'percentage' : 'fixed';
            }
            data_set($row, $field, $value);
            $count++;
        }
        $this->reviewRows = $rows;
        $this->bulkNotice = $count === 1 ? '1 item alterado na revisão.' : "{$count} itens alterados na revisão.";
    }

    public function updatedBulkField(): void
    {
        $this->reset('bulkValue', 'bulkMode', 'bulkNotice');
        $this->resetValidation();
    }

    public function editOptions(int $index, ?int $group = null, ?int $option = null, bool $remove = false): void
    {
        if (! isset($this->reviewRows[$index])) {
            return;
        }
        $groups = &$this->reviewRows[$index]['option_groups'];
        $blank = ['name' => '', 'description' => '', 'price' => 0, 'active' => true];
        if ($group === null) {
            $groups[] = ['name' => '', 'min' => 0, 'max' => 1, 'options' => [$blank]];
        } elseif (isset($groups[$group])) {
            if (! $remove) {
                $groups[$group]['options'][] = $blank;
            } elseif ($option === null) {
                array_splice($groups, $group, 1);
            } elseif (isset($groups[$group]['options'][$option])) {
                array_splice($groups[$group]['options'], $option, 1);
            }
        }
    }

    private function refreshLink(MenuImportJob $job): bool
    {
        $payload = rescue(fn () => (new ExtractMenuWithAiJob($job->id))->rereadJotaJa($job));
        if (empty($payload['categories'])) {
            return false;
        }
        // A foto na confirmação precisa corresponder ao resultado revisado, inclusive em links antigos.
        $job->extracted_payload = $payload;
        MenuImportJob::query()->where('company_id', $job->company_id)->whereKey($job->id)
            ->where('status', MenuImportJob::STATUS_READY_FOR_REVIEW)
            ->update(['extracted_payload' => $job->getAttributes()['extracted_payload']]);

        return true;
    }

    #[Computed]
    public function pdfPhotos(): array
    {
        $this->authorizeCreate();
        $job = MenuImportJob::query()->where('company_id', app('current.company')->id)
            ->where('status', MenuImportJob::STATUS_READY_FOR_REVIEW)->where('source_type', 'pdf')
            ->find($this->activeJobId);

        return $job ? app(MenuImportImages::class)->previews($job) : [];
    }

    private function loadReviewRows(?MenuImportJob $job): void
    {
        $this->reviewRows = [];
        $this->reset('bulkField', 'expandedRow');
        $this->updatedBulkField();
        if (! $job || $job->status !== MenuImportJob::STATUS_READY_FOR_REVIEW || ! is_array($job->extracted_payload)) {
            return;
        }

        // Prévia de workers antigos, que gravavam apenas nome e preço.
        $first = $job->extracted_payload['categories'][0]['products'][0] ?? [];
        if ($first && ! array_key_exists('option_groups', $first)) {
            if ($job->source_type === 'url' && JotaJaMenu::supports($job->source_ref)) {
                if (! $this->refreshLink($job)) {
                    $this->addError('rows', 'Não conseguimos atualizar o link. Esta prévia antiga pode estar incompleta.');
                }
            } elseif (in_array($job->source_type, ['pdf', 'text'], true) && $job->source_ref) {
                $bytes = Storage::disk('local')->get($job->source_ref);
                if ($bytes) {
                    $text = $job->source_type === 'pdf' ? app(PdfTextExtractor::class)->extract($bytes) : $bytes;
                    $payload = app(DefaultMenuImportAiProvider::class)->readText(mb_substr($text, 0, 200000));
                    if (! empty($payload['categories'])) {
                        $job->extracted_payload = $payload;
                    }
                }
            }
        }
        $defaults = array_fill_keys(array_keys($this->availability), false);
        foreach (['delivery', 'pdv'] as $key) {
            if (isset($defaults[$key])) {
                $defaults[$key] = true;
            }
        }
        $prices = array_fill_keys(array_keys($this->priceChannels), null);
        foreach ((array) ($job->extracted_payload['categories'] ?? []) as $cat) {
            foreach ((array) ($cat['products'] ?? []) as $prod) {
                $row = MenuImportReview::product($prod);
                $row['selected'] = (bool) ($prod['selected'] ?? true);
                $row['category'] = MenuImportReview::clean($cat['name'] ?? '', 80) ?: 'Geral';
                $row['availability'] = $defaults;
                $row['import_photo'] = filled($row['photo_url']);
                $row['pdf_photo'] = '';
                $row['unavailable_prices'] = array_filter(array_diff_key($row['channel_prices'], $prices), 'is_numeric');
                $row['channel_prices'] = array_intersect_key($row['channel_prices'], $prices) + $prices;
                $this->reviewRows[] = $row;
            }
        }
    }

    private function loadRecipeRows(?MenuImportJob $job): void
    {
        $this->recipeRows = [];
        if (! $this->canManageRecipes
            || ! $job
            || $job->status !== MenuImportJob::STATUS_APPLIED
            || $job->recipe_status !== MenuImportJob::RECIPE_STATUS_READY_FOR_REVIEW
            || ! is_array($job->recipe_payload)) {
            return;
        }

        $company = app('current.company');
        $productsById = app(MenuRecipeImportApplierService::class)
            ->accessibleProducts($company, $job, auth()->user()?->lockedBranchId($company))
            ->keyBy('id');

        $stockItems = StockItem::withoutGlobalScopes()
            ->withTrashed()
            ->where('company_id', $company->id)
            ->get();

        $this->recipeRows = MenuRecipeReview::buildReviewRows($job->recipe_payload, $productsById, $stockItems);
    }

    private function authorizeCreate(): void
    {
        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless($user && $company && ($user->isSuperAdmin() || $user->hasPermission('products.create', $company)), 403);
    }

    private function authorizeManageRecipes(): void
    {
        $this->authorizeCreate();
        abort_unless($this->canManageRecipes, 403);
    }

    public function render()
    {
        $company = app('current.company');
        $jobs = MenuImportJob::query()
            ->where('company_id', $company->id)
            ->latest('id')
            ->limit(10)
            ->get();

        $activeJob = $this->activeJobId ? $jobs->firstWhere('id', $this->activeJobId) : null;

        // Fila assíncrona: quando a extração termina enquanto a tela está aberta, carrega a revisão sozinha.
        if ($activeJob && $activeJob->status === MenuImportJob::STATUS_READY_FOR_REVIEW && $this->reviewRows === []) {
            $this->loadReviewRows($activeJob);
        }

        $activeRecipeJob = $this->activeRecipeJobId
            ? ($jobs->firstWhere('id', $this->activeRecipeJobId)
                ?? MenuImportJob::query()->where('company_id', $company->id)->find($this->activeRecipeJobId))
            : null;

        if ($activeRecipeJob && $activeRecipeJob->recipe_status === MenuImportJob::RECIPE_STATUS_READY_FOR_REVIEW && $this->recipeRows === []) {
            $this->loadRecipeRows($activeRecipeJob);
        }

        $limit = max(1, (int) config('ai.menu_import_daily_limit', 3));
        $usedToday = MenuImportJob::query()
            ->where('company_id', $company->id)
            ->whereDate('created_at', now()->toDateString())
            ->countsTowardDailyLimit()
            ->count();

        return view('livewire.admin.products.import', [
            'jobs' => $jobs,
            'availability' => $this->reviewRows ? $this->availability : [],
            'priceChannels' => $this->reviewRows ? $this->priceChannels : [],
            'activeJob' => $activeJob,
            'activeRecipeJob' => $activeRecipeJob,
            'canManageRecipes' => $this->canManageRecipes,
            'stockItems' => $this->recipeRows ? $this->stockItems : [],
            'hasPending' => $jobs->contains(fn ($j) => in_array($j->status, [MenuImportJob::STATUS_QUEUED, MenuImportJob::STATUS_EXTRACTING], true)
                || in_array($j->recipe_status, [MenuImportJob::RECIPE_STATUS_QUEUED, MenuImportJob::RECIPE_STATUS_GENERATING], true)),
            'dailyLimit' => $limit,
            'usedToday' => $usedToday,
            'aiConfigured' => (string) config('ai.endpoint', '') !== '' && (string) config('ai.key', '') !== '',
        ])->layout('layouts.app', ['title' => 'Importar cardápio']);
    }
}
