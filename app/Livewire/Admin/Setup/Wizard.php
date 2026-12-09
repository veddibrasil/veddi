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
    /** Tela que reúne os passos opcionais, para a lista do guia ficar curta. */
    public const OPTIONAL_HUB = 'opcionais';

    /** Tela final, fora da lista numerada: loja pronta e o que dá para acrescentar. */
    public const DONE = 'pronto';

    /** Passos de módulo contratado: têm o atalho de volta para a tela final. */
    private const MODULE_STEPS = ['fiscal', 'pdv', 'maquininha', 'garcom', 'totem', 'estoque', 'integracoes'];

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
        $done = $requested === self::DONE && $progress->isReady($progress->steps($company));
        if (isset($steps[$requested]) || $requested === self::OPTIONAL_HUB || $done) {
            $this->step = $requested;
        } else {
            // Pendência opcional abre a tela que reúne os opcionais, não o item solto.
            $pending = $progress->firstPending($steps) ?? 'teste';
            $this->step = in_array($pending, $this->optionalKeys($steps), true) ? self::OPTIONAL_HUB : $pending;
        }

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

        if ($this->step === 'teste') {
            $this->redirect($progress->isReady($progress->steps($company))
                ? $this->stepUrl(self::DONE)
                : route('admin.dashboard'));

            return;
        }

        $this->redirect($this->stepUrl(self::OPTIONAL_HUB));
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

        // Lista curta: obrigatórios, um item para os opcionais e o pedido de teste.
        $optional = collect($steps)->only($this->optionalKeys($steps));
        $required = collect($steps)->where('required', true);
        $flow = $required->all() + [
            self::OPTIONAL_HUB => [
                'key' => self::OPTIONAL_HUB,
                'title' => 'Ajustes opcionais',
                'required' => false,
                'done' => $optional->every(fn (array $step) => $step['done'] || $step['skipped']),
                'skipped' => false,
                'missing' => [],
            ],
            'teste' => $steps['teste'],
        ];

        $flowDone = [
            'key' => self::DONE,
            'title' => 'Sua loja está pronta',
            'required' => false,
            'done' => true,
            'skipped' => false,
            'missing' => [],
        ];
        $insideHub = $optional->has($this->step);
        $navKey = $insideHub ? self::OPTIONAL_HUB : $this->step;
        $keys = array_keys($flow);
        $position = (int) array_search($navKey, $keys, true);

        return view('livewire.admin.setup.wizard', [
            'company' => $company,
            'branches' => $branches,
            'branch' => $branch,
            'steps' => $steps,
            'flow' => $flow,
            'optional' => $optional,
            'insideHub' => $insideHub,
            'navKey' => $navKey,
            'current' => $this->step === self::DONE ? $flowDone : ($steps[$this->step] ?? $flow[$this->step]),
            'moduleStep' => in_array($this->step, self::MODULE_STEPS, true),
            'position' => $position + 1,
            'previousStep' => $keys[$position - 1] ?? null,
            'nextStep' => $keys[$position + 1] ?? null,
            // Quem pulou a ordem volta para o primeiro obrigatório em aberto, não para o vizinho já feito.
            'forwardStep' => $required->first(fn (array $step) => ! $step['done'] && $step['key'] !== $navKey)['key']
                ?? $keys[$position + 1] ?? null,
            'requiredDone' => $required->where('done', true)->count(),
            'requiredTotal' => $required->count(),
            'ready' => $progress->isReady($steps),
            // A loja vende se ao menos uma filial estiver completa, mesmo que a selecionada não esteja.
            'storeReady' => $progress->isReady($steps) || $progress->isReady($progress->steps($company)),
            'branchStep' => in_array($this->step, self::BRANCH_STEPS, true),
        ])->layout('layouts.app', ['title' => 'Primeiros passos']);
    }

    /** @return array<int, string> Opcionais reunidos na tela única (o pedido de teste fica à parte). */
    private function optionalKeys(array $steps): array
    {
        return array_keys(array_filter($steps, fn (array $step) => ! $step['required'] && $step['key'] !== 'teste'));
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
