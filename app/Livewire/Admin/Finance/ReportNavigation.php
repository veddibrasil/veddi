<?php

namespace App\Livewire\Admin\Finance;

use Illuminate\Support\Collection;

trait ReportNavigation
{
    private function reportBranch(Collection $branches, ?int $locked): ?int
    {
        $selected = $branches->first(fn ($branch) => (string) $branch->id === $this->branchFilter);
        $this->branchFilter = $locked ? '' : (string) $selected?->id;

        return $locked ?: $selected?->id;
    }

    protected function reportParams(): array
    {
        $filters = $this->branchFilter === '' ? [] : ['filial' => $this->branchFilter];
        $period = ['de' => $this->from, 'ate' => $this->to];
        $reports = [];
        foreach (['dre', 'cash-flow', 'channel-results'] as $key) {
            $limit = $key === 'cash-flow' ? 366 : null;
            $reports[$key] = $this->periodError($this->from, $this->to, maxDays: $limit) ? $filters : $filters + $period;
        }

        return $reports;
    }
}
