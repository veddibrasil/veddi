<?php

namespace App\Livewire\Admin\Setup;

use App\Models\Branch;
use App\Models\Company;
use App\Services\Company\SetupProgress;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Guia de configuração inicial: um passo por vez, reaproveitando as telas do painel.
 * A troca de passo é um link com carga completa (os mapas das telas dependem disso).
 */
class Wizard extends Component
{
    /** Passos cujos dados são de uma filial. */
    private const BRANCH_STEPS = ['filial', 'entrega', 'pagamentos', 'produtos', 'operacao', 'impressora', 'fiscal'];

    #[Locked]
    public string $step = 'empresa';

    #[Locked]
    public ?int $branchId = null;

    public function mount(SetupProgress $progress): void
    {
        $company = $this->company();

        // Filial vinda da URL só vale se for ativa e desta empresa.
        $branches = $progress->branches($company);
        $this->branchId = $branches->firstWhere('id', (int) request()->query('filial'))?->id
            ?? $progress->referenceBranch($company)?->id;

        $steps = $progress->steps($company, $branches->firstWhere('id', $this->branchId));
        $requested = (string) request()->query('passo');
        $this->step = isset($steps[$requested]) ? $requested : ($progress->firstPending($steps) ?? 'teste');

        // A conclusão considera a filial mais completa, não a que está sendo editada.
        $progress->markCompletion($company, $progress->steps($company));
        $progress->forgetNotice($company);
    }

    /** "Fazer depois": só para opcionais. */
    public function skip(SetupProgress $progress): void
    {
        $company = $this->company();
        $steps = $progress->steps($company, $this->branch($progress));

        abort_unless(isset($steps[$this->step]) && ! $steps[$this->step]['required'], 403);

        $progress->skip($company, $this->step);

        $keys = array_keys($steps);
        $next = $keys[array_search($this->step, $keys, true) + 1] ?? null;

        $this->redirect($next ? $this->stepUrl($next) : route('admin.dashboard'));
    }

    public function stepUrl(string $step): string
    {
        return route('admin.setup', array_filter(['passo' => $step, 'filial' => $this->branchId]));
    }

    public function render(SetupProgress $progress): View
    {
        $company = $this->company();
        $branches = $progress->branches($company);
        $branch = $branches->firstWhere('id', $this->branchId);
        $steps = $progress->steps($company, $branch);

        $keys = array_keys($steps);
        $position = (int) array_search($this->step, $keys, true);
        $required = collect($steps)->where('required', true);

        return view('livewire.admin.setup.wizard', [
            'company' => $company,
            'branches' => $branches,
            'branch' => $branch,
            'steps' => $steps,
            'current' => $steps[$this->step],
            'position' => $position + 1,
            'previousStep' => $keys[$position - 1] ?? null,
            'nextStep' => $keys[$position + 1] ?? null,
            'requiredDone' => $required->where('done', true)->count(),
            'requiredTotal' => $required->count(),
            'ready' => $progress->isReady($steps),
            // A loja vende se ao menos uma filial estiver completa, mesmo que a selecionada não esteja.
            'storeReady' => $progress->isReady($steps) || $progress->isReady($progress->steps($company)),
            'branchStep' => in_array($this->step, self::BRANCH_STEPS, true),
        ])->layout('layouts.app', ['title' => 'Primeiros passos']);
    }

    private function branch(SetupProgress $progress): ?Branch
    {
        return $progress->branches($this->company())->firstWhere('id', $this->branchId);
    }

    private function company(): Company
    {
        $company = app()->bound('current.company') ? app('current.company') : null;

        abort_unless($company && auth()->user()?->hasPermission('company.settings', $company), 403);

        return $company;
    }
}
