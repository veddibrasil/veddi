<?php

namespace App\Livewire\Admin\Settings;

use App\Exceptions\PdvPaymentException;
use App\Models\PaymentTerminal;
use App\Services\Payment\Terminal\CardTerminalLinkService;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Validate;
use Livewire\Component;

/**
 * Maquininhas integradas da empresa: abrir o vínculo (QR para a Smart POS ler), acompanhar a
 * confirmação e inativar uma máquina. Só company_admin (rota com company.role).
 */
class CardTerminalSettings extends Component
{
    #[Validate('required|string|min:2|max:60')]
    public string $name = '';

    /** QR em aberto (a Smart POS lê e o ConnectTEF confirma por webhook). */
    public ?string $qrCode = null;

    public ?int $pendingTerminalId = null;

    public ?string $flash = null;

    #[Computed]
    public function terminals(): Collection
    {
        return PaymentTerminal::query()
            ->where('mode', PaymentTerminal::MODE_CONNECTTEF)
            ->where('status', '!=', PaymentTerminal::STATUS_INACTIVE)
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function licensesInUse(): int
    {
        return PaymentTerminal::query()->licensed()->count();
    }

    public function startLinking(CardTerminalLinkService $links): void
    {
        $this->authorizeCompanyAdmin();
        $this->validate();
        $company = app('current.company');

        if (! $company->card_terminal_module_enabled) {
            $this->addError('name', 'Ative o módulo Maquininha Integrada em Assinatura antes de vincular.');

            return;
        }

        // QR anterior ainda aberto: libera a licença dele antes de abrir outro.
        if ($this->pendingTerminalId) {
            $this->cancelLinking();
        }

        try {
            $opened = $links->startLinking($company, trim($this->name));
        } catch (PdvPaymentException $e) {
            $this->addError('name', $e->getMessage());

            return;
        }

        $this->qrCode = $opened['qr_code'];
        $this->pendingTerminalId = $opened['terminal']->id;
        $this->name = '';
        $this->flash = null;
    }

    /** Polling enquanto o QR está aberto: sai sozinho quando o ConnectTEF confirma o vínculo. */
    public function checkLinking(): void
    {
        if (! $this->pendingTerminalId) {
            return;
        }

        $terminal = PaymentTerminal::query()->find($this->pendingTerminalId);

        if (! $terminal || $terminal->status === PaymentTerminal::STATUS_ACTIVE) {
            $this->flash = $terminal ? "Maquininha {$terminal->name} vinculada ao PDV." : null;
            $this->qrCode = null;
            $this->pendingTerminalId = null;
            unset($this->terminals, $this->licensesInUse);
        }
    }

    public function cancelLinking(): void
    {
        $this->authorizeCompanyAdmin();

        if ($this->pendingTerminalId) {
            PaymentTerminal::query()
                ->whereKey($this->pendingTerminalId)
                ->where('status', PaymentTerminal::STATUS_PENDING)
                ->update(['status' => PaymentTerminal::STATUS_INACTIVE]);
        }

        $this->qrCode = null;
        $this->pendingTerminalId = null;
        unset($this->terminals, $this->licensesInUse);
    }

    /** Inativa a maquininha: libera a licença e sai do PDV. O vínculo no ConnectTEF não é apagado aqui. */
    public function deactivate(int $terminalId): void
    {
        $this->authorizeCompanyAdmin();

        PaymentTerminal::query()->whereKey($terminalId)->update(['status' => PaymentTerminal::STATUS_INACTIVE]);

        $this->flash = 'Maquininha inativada. A licença ficou livre.';
        unset($this->terminals, $this->licensesInUse);
    }

    public function render()
    {
        return view('livewire.admin.settings.card-terminal-settings')
            ->layout('layouts.app', ['title' => 'Maquininhas integradas']);
    }

    private function authorizeCompanyAdmin(): void
    {
        abort_unless(auth()->user()?->isCompanyAdmin(app('current.company')), 403);
    }
}
