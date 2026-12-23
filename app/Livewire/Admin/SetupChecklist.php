<?php

namespace App\Livewire\Admin;

use App\Services\Company\SetupProgress;
use Illuminate\View\View;
use Livewire\Component;

/** Cartão do Dashboard: passos obrigatórios e módulos adquiridos pendentes (SetupProgress). */
class SetupChecklist extends Component
{
    /** @var array<int, array{done: bool, title: string, description: string, actionLabel: string, actionRoute: string}> */
    public array $steps = [];

    /** @var array<int, array{title: string, description: string, actionLabel: string, actionRoute: string}> */
    public array $moduleSteps = [];

    /** @var array<int, array{name: string, pendingCount: int, description: string, actionLabel: string, actionRoute: string}> */
    public array $incompleteBranches = [];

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
            'actionRoute' => route('admin.setup', ['passo' => $step['key']]),
        ])->all();

        $this->moduleSteps = collect($progress->pendingModuleSteps($company, $branch))->values()->map(fn (array $step) => [
            'title' => $step['title'],
            'description' => 'Falta: '.implode(', ', $step['missing']),
            'actionLabel' => 'Configurar e aprender',
            'actionRoute' => route('admin.setup', ['passo' => $step['key']]),
        ])->all();

        $this->doneCount = count(array_filter($this->steps, fn ($step) => $step['done']));

        if ($this->doneCount === count($this->steps)) {
            $this->incompleteBranches = collect($progress->incompleteBranches($company))->map(fn (array $item) => [
                'name' => $item['name'],
                'pendingCount' => $item['pendingCount'],
                'description' => 'Falta: '.implode(', ', array_slice($item['missing'], 0, 3)),
                'actionLabel' => 'Configurar',
                'actionRoute' => route('admin.setup', array_filter([
                    'passo' => $item['firstPendingStep'] ?? 'filial',
                    'filial' => $item['id'],
                ])),
            ])->all();
        }
    }

    public function isComplete(): bool
    {
        return $this->doneCount === count($this->steps)
            && $this->moduleSteps === []
            && $this->incompleteBranches === [];
    }

    public function render(): View
    {
        return view('livewire.admin.setup-checklist');
    }
}
