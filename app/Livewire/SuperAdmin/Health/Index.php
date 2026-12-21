<?php

namespace App\Livewire\SuperAdmin\Health;

use App\Livewire\SuperAdmin\Concerns\RequiresSuperAdmin;
use App\Models\CompanyHealthSnapshot;
use App\Services\SuperAdmin\CompanyHealthScorer;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Component;

class Index extends Component
{
    use RequiresSuperAdmin;

    #[Url]
    public string $risk = '';

    #[Url]
    public string $plan = '';

    #[Url]
    public string $search = '';

    public function mount(): void
    {
        abort_unless(config('platform.health_enabled', true), 404);
    }

    public function recalculateAll(CompanyHealthScorer $scorer): void
    {
        $count = $scorer->scoreAll();
        session()->flash('status', "Saúde recalculada para {$count} empresa(s).");
    }

    public function render()
    {
        $latestIds = CompanyHealthSnapshot::query()
            ->select(DB::raw('MAX(id) as id'))
            ->groupBy('company_id');

        $snapshots = CompanyHealthSnapshot::query()
            ->with('company')
            ->whereIn('id', $latestIds)
            ->when($this->risk !== '', fn ($q) => $q->where('risk_level', $this->risk))
            ->when($this->plan !== '', fn ($q) => $q->whereHas('company', fn ($c) => $c->where('plan', $this->plan)))
            ->when(trim($this->search) !== '', fn ($q) => $q->whereHas('company', fn ($c) => $c->where('name', 'like', '%'.trim($this->search).'%')))
            ->orderBy('score')
            ->limit(150)
            ->get();

        // Cards somam todas as empresas, não só o resultado filtrado (senão mudam a cada filtro).
        $counts = CompanyHealthSnapshot::query()
            ->whereIn('id', $latestIds)
            ->selectRaw('risk_level, COUNT(*) as total')
            ->groupBy('risk_level')
            ->pluck('total', 'risk_level');

        $summary = [
            'healthy' => (int) ($counts[CompanyHealthSnapshot::RISK_HEALTHY] ?? 0),
            'attention' => (int) ($counts[CompanyHealthSnapshot::RISK_ATTENTION] ?? 0),
            'at_risk' => (int) ($counts[CompanyHealthSnapshot::RISK_AT_RISK] ?? 0),
            'churning' => (int) ($counts[CompanyHealthSnapshot::RISK_CHURNING] ?? 0),
        ];

        return view('livewire.super-admin.health.index', [
            'snapshots' => $snapshots,
            'summary' => $summary,
        ])->layout('layouts.app', ['title' => 'Saúde das Empresas']);
    }
}
