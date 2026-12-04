<?php

namespace App\Livewire\Admin\Settings;

use App\Exceptions\PdvPaymentException;
use App\Jobs\ProvisionCardTerminalCustomer;
use App\Models\Branch;
use App\Models\CardTerminalCustomer;
use App\Models\PaymentTerminal;
use App\Services\Fiscal\FiscalRecipient;
use App\Services\Payment\Terminal\CardTerminalLinkService;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Validate;
use Livewire\Component;

/**
 * Maquininhas integradas da filial: abrir o vínculo (QR para a Smart POS ler), acompanhar a
 * confirmação e inativar uma máquina. Só company_admin (rota com company.role).
 */
class CardTerminalSettings extends Component
{
    #[Locked]
    public Branch $branch;

    #[Validate('required|string|min:2|max:60')]
    public string $name = '';

    /** QR em aberto (a Smart POS lê e o ConnectTEF confirma por webhook). */
    #[Locked]
    public ?string $qrCode = null;

    #[Locked]
    public ?int $pendingTerminalId = null;

    #[Locked]
    public ?int $qrExpiresAt = null;

    #[Locked]
    public ?string $flash = null;

    /** CPF ou CNPJ digitado quando a empresa não tem documento. */
    public string $branchDocument = '';

    #[Locked]
    public bool $editingDocument = false;

    public function mount(Branch $branch): void
    {
        $this->branch = $branch;
        $this->authorizeCompanyAdmin();
        $this->provisionInBackground();
    }

    #[Computed]
    public function needsBranchDocument(): bool
    {
        $links = app(CardTerminalLinkService::class);
        $company = app('current.company');

        return $links->companyDocument($company) === null && $links->branchDocument($company, $this->branch) === null;
    }

    /** Documento da filial em uso, formatado; null quando vale o da empresa ou ainda não há nenhum. */
    #[Computed]
    public function branchDocumentInUse(): ?string
    {
        $links = app(CardTerminalLinkService::class);
        $company = app('current.company');

        if ($links->companyDocument($company) !== null) {
            return null;
        }

        $document = $links->branchDocument($company, $this->branch);

        return $document === null ? null : FiscalRecipient::formatDocument($document);
    }

    public function editDocument(): void
    {
        $this->authorizeCompanyAdmin();
        $this->branchDocument = (string) $this->branchDocumentInUse;
        $this->editingDocument = true;
    }

    public function cancelDocumentEdit(): void
    {
        $this->authorizeCompanyAdmin();
        $this->reset('branchDocument', 'editingDocument');
        $this->resetErrorBag('branchDocument');
    }

    public function saveDocument(CardTerminalLinkService $links): void
    {
        $this->authorizeCompanyAdmin();
        $company = app('current.company');
        // Com documento da empresa a filial não escolhe outro.
        abort_unless($company->pdv_module_enabled && $links->companyDocument($company) === null, 403);
        $this->resetErrorBag('branchDocument');

        try {
            $links->saveBranchDocument($company, $this->branch, $this->branchDocument);
        } catch (PdvPaymentException $e) {
            $this->addError('branchDocument', $e->getMessage());

            return;
        }

        // QR aberto foi pedido com o documento anterior.
        if ($this->pendingTerminalId) {
            $this->cancelLinking();
        }

        $this->reset('branchDocument', 'editingDocument');
        unset($this->needsBranchDocument, $this->branchDocumentInUse, $this->customer);
        $this->provisionInBackground();
        $this->flash = 'CPF/CNPJ da filial salvo. Agora você pode gerar o QR de vínculo.';
    }

    private function provisionInBackground(): void
    {
        $company = app('current.company');

        if ($company->pdv_module_enabled && ! $this->needsBranchDocument && ! $this->customer) {
            ProvisionCardTerminalCustomer::dispatch($company->id, $this->branch->id);
        }
    }

    #[Computed]
    public function terminals(): Collection
    {
        return PaymentTerminal::query()
            ->where('company_id', $this->branch->company_id)
            ->where('branch_id', $this->branch->id)
            ->where('mode', PaymentTerminal::MODE_CONNECTTEF)
            ->where('status', '!=', PaymentTerminal::STATUS_INACTIVE)
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function linkedTerminalsCount(): int
    {
        // "Vinculada" é a que a máquina já confirmou; a pendente de QR não conta.
        return PaymentTerminal::query()->where('company_id', $this->branch->company_id)
            ->licensed()->where('status', PaymentTerminal::STATUS_ACTIVE)->count();
    }

    #[Computed]
    public function unassignedTerminals(): Collection
    {
        return PaymentTerminal::query()
            ->where('company_id', $this->branch->company_id)
            ->whereNull('branch_id')
            ->licensed()
            ->orderBy('name')
            ->get();
    }

    public function assignToBranch(int $terminalId): void
    {
        $this->authorizeCompanyAdmin();
        $terminal = PaymentTerminal::query()
            ->where('company_id', $this->branch->company_id)
            ->whereNull('branch_id')
            ->licensed()
            ->findOrFail($terminalId);

        // Duas filiais tentando adotar a mesma máquina: apenas a primeira pode concluir.
        $updated = PaymentTerminal::query()->whereKey($terminal->id)->whereNull('branch_id')
            ->update(['branch_id' => $this->branch->id]);
        abort_unless($updated, 409);

        $this->flash = "Maquininha {$terminal->name} associada a {$this->branch->name}.";
        unset($this->terminals, $this->unassignedTerminals);
    }

    #[Computed]
    public function customer(): ?CardTerminalCustomer
    {
        try {
            $document = app(CardTerminalLinkService::class)->documentFor(app('current.company'), $this->branch);
        } catch (PdvPaymentException) {
            return null;
        }

        return CardTerminalCustomer::query()
            ->where('company_id', $this->branch->company_id)
            ->where('provider', 'connecttef')
            ->where('document', $document)
            ->first();
    }

    public function startLinking(CardTerminalLinkService $links): void
    {
        $this->authorizeCompanyAdmin();
        $this->name = trim($this->name);
        $this->validate();
        $company = app('current.company');

        if (! $company->pdv_module_enabled) {
            $this->addError('name', 'Ative o módulo PDV antes de vincular uma maquininha.');

            return;
        }

        // QR anterior ainda aberto: encerra a tentativa antes de abrir outra.
        if ($this->pendingTerminalId) {
            $this->cancelLinking();
        }

        try {
            $opened = $links->startLinking($company, $this->name, $this->branch->id);
        } catch (PdvPaymentException $e) {
            $this->addError('name', $e->getMessage());

            return;
        }

        $this->qrCode = $opened['qr_code'];
        $this->pendingTerminalId = $opened['terminal']->id;
        $this->qrExpiresAt = $opened['expires_at'];
        $this->name = '';
        $this->flash = null;
        unset($this->terminals, $this->linkedTerminalsCount);
    }

    /** Polling enquanto o QR está aberto: sai sozinho quando o ConnectTEF confirma o vínculo. */
    public function checkLinking(): void
    {
        $this->authorizeCompanyAdmin();

        if (! $this->pendingTerminalId) {
            return;
        }

        $terminal = $this->terminalQuery()->find($this->pendingTerminalId);

        if (! $terminal || $terminal->status !== PaymentTerminal::STATUS_PENDING) {
            $this->flash = $terminal?->status === PaymentTerminal::STATUS_ACTIVE
                ? "Maquininha {$terminal->name} vinculada ao PDV desta filial."
                : 'Este vínculo foi encerrado. Gere um novo QR para tentar novamente.';
            $this->qrCode = null;
            $this->pendingTerminalId = null;
            $this->qrExpiresAt = null;
            unset($this->terminals, $this->linkedTerminalsCount);

            return;
        }

        if ($this->qrExpiresAt && now()->timestamp >= $this->qrExpiresAt) {
            $this->cancelLinking();
            $this->flash = 'O QR de vínculo expirou. Gere um novo QR para continuar.';
        }
    }

    public function cancelLinking(): void
    {
        $this->authorizeCompanyAdmin();

        if ($this->pendingTerminalId) {
            $this->terminalQuery()
                ->whereKey($this->pendingTerminalId)
                ->where('status', PaymentTerminal::STATUS_PENDING)
                ->update(['status' => PaymentTerminal::STATUS_INACTIVE]);
        }

        $this->qrCode = null;
        $this->pendingTerminalId = null;
        $this->qrExpiresAt = null;
        $this->resetErrorBag();
        unset($this->terminals, $this->linkedTerminalsCount);
    }

    /** Um QR novo substitui o vínculo pendente que ficou aberto em outra visita à tela. */
    public function restartLinking(int $terminalId, CardTerminalLinkService $links): void
    {
        $this->authorizeCompanyAdmin();
        $terminal = $this->terminalQuery()->where('status', PaymentTerminal::STATUS_PENDING)->findOrFail($terminalId);
        $this->pendingTerminalId = $terminal->id;
        $this->name = $terminal->name;
        $this->startLinking($links);
    }

    /** Inativa a maquininha e a remove do PDV. O vínculo no ConnectTEF não é apagado aqui. */
    public function deactivate(int $terminalId): void
    {
        $this->authorizeCompanyAdmin();

        $this->terminalQuery()->findOrFail($terminalId)->update(['status' => PaymentTerminal::STATUS_INACTIVE]);

        if ($this->pendingTerminalId === $terminalId) {
            $this->cancelLinking();
        }

        $this->flash = 'Maquininha inativada e removida do PDV.';
        unset($this->terminals, $this->linkedTerminalsCount);
    }

    public function render()
    {
        $this->authorizeCompanyAdmin();

        return view('livewire.admin.settings.card-terminal-settings')
            ->layout('layouts.app', ['title' => 'Maquininhas — '.$this->branch->name]);
    }

    private function terminalQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return PaymentTerminal::query()
            ->where('company_id', $this->branch->company_id)
            ->where('branch_id', $this->branch->id)
            ->where('mode', PaymentTerminal::MODE_CONNECTTEF);
    }

    private function authorizeCompanyAdmin(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless($company
            && (int) $this->branch->company_id === (int) $company->id
            && auth()->user()?->isCompanyAdmin($company), 403);
    }
}
