<?php

namespace App\Livewire\Admin\Concerns;

use Livewire\Attributes\Locked;

/**
 * Tela reaproveitada dentro do guia de configuração (Admin\Setup\Wizard): ao salvar,
 * volta para o passo em vez de seguir o fluxo normal da tela.
 */
trait EmbeddedInSetup
{
    #[Locked]
    public ?string $setupStep = null;

    #[Locked]
    public ?int $setupBranchId = null;

    #[Locked]
    public ?string $setupTab = null;

    protected function returnToSetup(?int $branchId = null, ?string $tab = null): bool
    {
        if ($this->setupStep === null) {
            return false;
        }

        $this->redirect(route('admin.setup', array_filter([
            'passo' => $this->setupStep,
            'filial' => $branchId ?? $this->setupBranchId,
            'sub' => $tab ?? $this->setupTab,
        ])));

        return true;
    }
}
