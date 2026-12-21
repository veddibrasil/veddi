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

        $summary = [
            'healthy' => $snapshots->where('risk_level', CompanyHealthSnapshot::RISK_HEALTHY)->count(),
            'attention' => $snapshots->where('risk_level', CompanyHealthSnapshot::RISK_ATTENTION)->count(),
            'at_risk' => $snapshots->where('risk_level', CompanyHealthSnapshot::RISK_AT_RISK)->count(),
            'churning' => $snapshots->where('risk_level', CompanyHealthSnapshot::RISK_CHURNING)->count(),
        ];

        return view('livewire.super-admin.health.index', [
            'snapshots' => $snapshots,
            'summary' => $summary,
        ])->layout('layouts.app', ['title' => 'Saúde das Empresas']);
    }
}
