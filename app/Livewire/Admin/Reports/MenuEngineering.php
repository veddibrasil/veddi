<?php

namespace App\Livewire\Admin\Reports;

use App\Models\Branch;
use App\Models\Company;
use App\Models\ProductCategory;
use App\Services\Sales\MenuEngineeringService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Engenharia de cardápio (M-Card-1): classifica os produtos vendidos de uma filial em Estrela,
 * Cavalo de batalha, Quebra-cabeça e Abacaxi. Permissão orders.report (403) antes do recurso
 * ligado (404). O custo depende do Estoque Geral; sem ele a tela explica o que falta.
 */
class MenuEngineering extends Component
{
    public const PERIODS = ['30' => 'Últimos 30 dias', '60' => 'Últimos 60 dias', '90' => 'Últimos 90 dias'];

    // Filtros da URL: revalidados contra o tenant a cada render.
    #[Url(as: 'filial', except: '')]
    public string $branchFilter = '';

    #[Url(as: 'periodo', except: '30')]
    public string $period = '30';

    #[Url(as: 'categoria', except: '')]
    public string $categoryFilter = '';

    #[Url(as: 'quadrante', except: '')]
    public string $classFilter = '';

    public function mount(): void
    {
        $company = $this->authorizeView();

        if ($this->branchFilter === '' || ! $this->branches($company)->contains('id', (int) $this->branchFilter)) {
            $this->branchFilter = (string) ($this->branches($company)->first()?->id ?? '');
        }
    }

    #[Computed]
    public function analysis(): ?array
    {
        $company = $this->authorizeView();
        $branchId = (int) $this->branchFilter;

        if (! $this->branches($company)->contains('id', $branchId)) {
            return null;
        }

        $days = array_key_exists($this->period, self::PERIODS) ? (int) $this->period : 30;
        $categoryId = $this->categoryFilter !== '' && $this->categories($company)->has((int) $this->categoryFilter)
            ? (int) $this->categoryFilter
            : null;

        return app(MenuEngineeringService::class)->analyze(
            $company->id,
            $branchId,
            CarbonImmutable::today()->subDays($days - 1)->startOfDay(),
            CarbonImmutable::tomorrow()->startOfDay(),
            $categoryId,
        );
    }

    public function render()
    {
        $company = $this->authorizeView();
        $analysis = $this->analysis;
        $items = collect($analysis['items'] ?? [])
            ->when(array_key_exists($this->classFilter, MenuEngineeringService::CLASSES), fn (Collection $rows) => $rows->where('class', $this->classFilter))
            ->values();

        return view('livewire.admin.reports.menu-engineering', [
            'analysis' => $analysis,
            'items' => $items,
            'branches' => $this->branches($company),
            'categories' => $this->categories($company),
            'classes' => MenuEngineeringService::CLASSES,
            'stockActive' => $company->canUseSupplyStock() && $company->stock_module_enabled,
            'canEditProducts' => auth()->user()->isSuperAdmin() || auth()->user()->hasPermission('products.update', $company),
            'canManageSupplies' => auth()->user()->isSuperAdmin() || auth()->user()->hasPermission('supplies.manage', $company),
        ])->layout('layouts.app', ['title' => 'Engenharia de cardápio']);
    }

    private function authorizeView(): Company
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $user = auth()->user();

        abort_unless($company && $user && ($user->isSuperAdmin() || $user->hasPermission('orders.report', $company)), 403);
        abort_unless(MenuEngineeringService::enabledFor($company), 404);

        return $company;
    }

    private function branches(Company $company): Collection
    {
        $lockedBranchId = auth()->user()->lockedBranchId($company);

        return Branch::query()->where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn (Builder $query) => $query->whereKey($lockedBranchId))
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    private function categories(Company $company): Collection
    {
        return ProductCategory::query()->where('company_id', $company->id)->orderBy('name')->pluck('name', 'id');
    }
}
