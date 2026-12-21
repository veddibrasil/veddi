<?php

namespace App\Livewire\Admin\Products;

use App\Jobs\ExtractMenuWithAiJob;
use App\Models\MenuImportJob;
use App\Services\Catalog\MenuImportApplierService;
use App\Services\ExternalApi\WebhookUrlGuard;
use Livewire\Component;
use Livewire\WithFileUploads;

class Import extends Component
{
    use WithFileUploads;

    public string $sourceType = 'url';

    public string $sourceUrl = '';

    public $file = null;

    public ?int $activeJobId = null;

    public array $reviewRows = [];

    public function mount(): void
    {
        abort_unless(config('ai.menu_import_enabled', true), 404);
        $this->authorizeCreate();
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
        $this->activeJobId = $job->id;
        $this->loadReviewRows($job);
    }

    public function applyImport(MenuImportApplierService $applier): void
    {
        $this->authorizeCreate();
        if (! $this->activeJobId) {
            return;
        }

        $company = app('current.company');
        $job = MenuImportJob::query()->where('company_id', $company->id)->findOrFail($this->activeJobId);
        $stats = $applier->apply($company, $job, $this->reviewRows);

        $this->reviewRows = [];
        $this->activeJobId = null;
        session()->flash('status', "Importação concluída: {$stats['products_created']} produto(s) e {$stats['categories_created']} categoria(s) criados.");
        session()->flash('products_link', true);
    }

    private function loadReviewRows(?MenuImportJob $job): void
    {
        $this->reviewRows = [];
        if (! $job || ! is_array($job->extracted_payload)) {
            return;
        }

        foreach ((array) ($job->extracted_payload['categories'] ?? []) as $cat) {
            foreach ((array) ($cat['products'] ?? []) as $prod) {
                $this->reviewRows[] = [
                    'selected' => (bool) ($prod['selected'] ?? true),
                    'category' => (string) ($cat['name'] ?? 'Geral'),
                    'name' => (string) ($prod['name'] ?? ''),
                    'description' => (string) ($prod['description'] ?? ''),
                    'price' => (float) ($prod['price'] ?? 0),
                ];
            }
        }
    }

    private function authorizeCreate(): void
    {
        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless($user && $company && ($user->isSuperAdmin() || $user->hasPermission('products.create', $company)), 403);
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

        $limit = max(1, (int) config('ai.menu_import_daily_limit', 3));
        $usedToday = MenuImportJob::query()
            ->where('company_id', $company->id)
            ->whereDate('created_at', now()->toDateString())
            ->countsTowardDailyLimit()
            ->count();

        return view('livewire.admin.products.import', [
            'jobs' => $jobs,
            'activeJob' => $activeJob,
            'hasPending' => $jobs->contains(fn ($j) => in_array($j->status, [MenuImportJob::STATUS_QUEUED, MenuImportJob::STATUS_EXTRACTING], true)),
            'dailyLimit' => $limit,
            'usedToday' => $usedToday,
            'aiConfigured' => (string) config('ai.endpoint', '') !== '' && (string) config('ai.key', '') !== '',
        ])->layout('layouts.app', ['title' => 'Importar cardápio']);
    }
}
