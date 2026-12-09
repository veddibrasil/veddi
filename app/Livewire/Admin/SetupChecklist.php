<?php

namespace App\Livewire\Admin;

use App\Services\Company\SetupProgress;
use Illuminate\View\View;
use Livewire\Component;

/** Cartão do Dashboard: passos obrigatórios, com o estado calculado por SetupProgress. */
class SetupChecklist extends Component
{
    /** @var array<int, array{done: bool, title: string, description: string, actionLabel: string, actionRoute: string}> */
    public array $steps = [];

    public int $doneCount = 0;

    public function mount(SetupProgress $progress): void
    {
        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;

        if (! $company || ! $user || (! $user->isSuperAdmin() && (! $user->isCompanyAdmin($company) || ! $user->hasPermission('company.settings', $company)))) {
            return;
        }

        $branch = $progress->referenceBranch($company);
        $steps = $progress->steps($company, $branch);

        $progress->markCompletion($company, $steps);

        $this->steps = collect($steps)->where('required', true)->values()->map(fn (array $step) => [
            'done' => $step['done'],
            'title' => $step['title'],
            'description' => 'Falta: '.implode(', ', $step['missing']),
            'actionLabel' => 'Configurar',
            'actionRoute' => $step['key'] === 'filial' && ! $branch
                ? route('admin.branches.create')
                : route('admin.setup', ['passo' => $step['key']]),
        ])->all();

        $this->doneCount = count(array_filter($this->steps, fn ($step) => $step['done']));
    }

    public function isComplete(): bool
    {
        return $this->doneCount === count($this->steps);
    }

    public function render(): View
    {
        return view('livewire.admin.setup-checklist');
    }
}
