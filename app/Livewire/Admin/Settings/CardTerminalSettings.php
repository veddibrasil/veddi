<?php

namespace App\Livewire\Admin\Settings;

use App\Contracts\CardTerminalGatewayInterface;
use App\Exceptions\ConnectTefException;
use App\Exceptions\PdvPaymentException;
use App\Exceptions\SubscriptionBillingException;
use App\Jobs\ProvisionCardTerminalCustomer;
use App\Models\Branch;
use App\Models\CardTerminalCustomer;
use App\Models\Kiosk;
use App\Models\Payment;
use App\Models\PaymentTerminal;
use App\Services\Company\ActivationPaymentService;
use App\Services\Company\AddonModulePricing;
use App\Services\Company\SubscriptionBillingService;
use App\Services\Fiscal\FiscalRecipient;
use App\Services\Kiosk\KioskOrderService;
use App\Services\Kiosk\KioskTicketImage;
use App\Services\Payment\Terminal\CardTerminalLinkService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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
    use \App\Livewire\Admin\Concerns\EmbeddedInSetup;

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

    /**
     * Valor que o administrador confirma antes de a maquininha entrar na fatura.
     *
     * @var array{charge_now: float, monthly_total: float, next_due_date: string}|null
     */
    #[Locked]
    public ?array $linkQuote = null;

    /** Aceite do valor; privado para só valer na requisição de confirmLinking(). */
    private bool $linkAccepted = false;

    /** CPF ou CNPJ digitado quando a empresa não tem documento. */
    public string $branchDocument = '';

    #[Locked]
    public bool $editingDocument = false;

    /** ID da maquininha sendo movida para outra filial; null = painel fechado. */
    #[Locked]
    public ?int $terminalToMove = null;

    /** Filial de destino selecionada no painel de mover. */
    public ?int $targetBranchId = null;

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
        abort_unless($this->branch->hasModule('pdv') && $links->companyDocument($company) === null, 403);
        $this->resetErrorBag('branchDocument');

        try {
            $links->saveBranchDocument($company, $this->branch, $this->branchDocument);
        } catch (PdvPaymentException $e) {
            $this->addError('branchDocument', $e->getMessage());

            return;
        }

        // QR aberto foi pedido com o documento anterior.
        if ($this->pendingTerminalId) {
            $this->closeQr();
        }

        $this->reset('branchDocument', 'editingDocument');
        unset($this->needsBranchDocument, $this->branchDocumentInUse, $this->customer);
        $this->provisionInBackground();
        $this->flash = 'CPF/CNPJ da filial salvo. Agora você pode gerar o QR de vínculo.';
    }

    private function provisionInBackground(): void
    {
        $company = app('current.company');

        if ($this->branch->hasModule('pdv') && ! $this->needsBranchDocument && ! $this->customer) {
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

        if (! $this->branch->hasModule('pdv')) {
            $this->addError('name', 'Ative o módulo PDV antes de vincular uma maquininha.');

            return;
        }

        if (! $this->linkAccepted && ! $this->quoteLinking($company)) {
            return;
        }

        // QR anterior ainda aberto: encerra a tentativa antes de abrir outra.
        if ($this->pendingTerminalId) {
            $this->closeQr();
        }

        try {
            $opened = $links->startLinking($company, $this->name, $this->branch->id);
        } catch (PdvPaymentException $e) {
            $this->linkQuote = null;
            $this->addError('name', $e->getMessage());

            return;
        }

        $this->showQr($opened);
        $this->name = '';
    }

    public function confirmLinking(CardTerminalLinkService $links): void
    {
        abort_unless($this->linkQuote !== null, 403);

        $this->linkAccepted = true;
        $this->startLinking($links);
    }

    public function cancelQuote(): void
    {
        $this->linkQuote = null;
    }

    /** Em conta com assinatura mostra o valor e espera o aceite; true quando já pode vincular. */
    private function quoteLinking(\App\Models\Company $company): bool
    {
        $billing = app(SubscriptionBillingService::class);

        try {
            $billing->assertCanLinkCardTerminal($company);

            if (! $billing->billsCardTerminals($company)) {
                return true;
            }

            $quote = $billing->quoteCardTerminal($company);
        } catch (SubscriptionBillingException $e) {
            $this->addError('name', $e->getMessage());

            return false;
        } catch (\Throwable $e) {
            report($e);
            $this->addError('name', 'Não foi possível consultar sua assinatura agora. Tente novamente em alguns minutos.');

            return false;
        }

        $this->linkQuote = [
            'charge_now' => $quote['charge_now'],
            'monthly_total' => $quote['monthly_total'],
            'next_due_date' => $quote['next_due_date']->format('d/m/Y'),
        ];

        return false;
    }

    /** @param  array{terminal: PaymentTerminal, qr_code: string, expires_at: ?int}  $opened */
    private function showQr(array $opened): void
    {
        $this->qrCode = $opened['qr_code'];
        $this->pendingTerminalId = $opened['terminal']->id;
        $this->qrExpiresAt = $opened['expires_at'];
        $this->linkQuote = null;
        $this->flash = null;
        unset($this->terminals, $this->linkedTerminalsCount, $this->billedCount);
    }

    private function closeQr(): void
    {
        // Maquininha já na fatura fica reservada para um novo QR; sem cobrança, a tentativa morre.
        if (! app(SubscriptionBillingService::class)->billsCardTerminals(app('current.company'))) {
            $this->terminalQuery()
                ->whereKey($this->pendingTerminalId)
                ->where('status', PaymentTerminal::STATUS_PENDING)
                ->update(['status' => PaymentTerminal::STATUS_INACTIVE]);
        }

        $this->qrCode = null;
        $this->pendingTerminalId = null;
        $this->qrExpiresAt = null;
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
            $activated = $terminal?->status === PaymentTerminal::STATUS_ACTIVE;
            $this->flash = $activated
                ? "Maquininha {$terminal->name} vinculada ao PDV desta filial."
                : 'Este vínculo foi encerrado. Gere um novo QR para tentar novamente.';
            $this->qrCode = null;
            $this->pendingTerminalId = null;
            $this->qrExpiresAt = null;
            unset($this->terminals, $this->linkedTerminalsCount);

            if ($activated && $this->setupStep !== null) {
                session()->flash('status', $this->flash);
                $this->returnToSetup($this->branch->id);
            }

            return;
        }

        if ($this->qrExpiresAt && now()->timestamp >= $this->qrExpiresAt) {
            $this->closeQr();
            $this->flash = 'O QR de vínculo expirou. Gere um novo QR para continuar.';
        }
    }

    public function cancelLinking(): void
    {
        $this->authorizeCompanyAdmin();

        $terminal = $this->pendingTerminalId
            ? $this->terminalQuery()->where('status', PaymentTerminal::STATUS_PENDING)->find($this->pendingTerminalId)
            : null;

        if ($terminal && ! $this->release($terminal)) {
            return;
        }

        $this->qrCode = null;
        $this->pendingTerminalId = null;
        $this->qrExpiresAt = null;
        $this->resetErrorBag();
        unset($this->terminals, $this->linkedTerminalsCount, $this->billedCount);
    }

    /** Um QR novo substitui o vínculo pendente que ficou aberto em outra visita à tela. */
    public function restartLinking(int $terminalId, CardTerminalLinkService $links): void
    {
        $this->authorizeCompanyAdmin();
        $terminal = $this->terminalQuery()->where('status', PaymentTerminal::STATUS_PENDING)->findOrFail($terminalId);
        $company = app('current.company');

        if (! app(SubscriptionBillingService::class)->billsCardTerminals($company)) {
            $this->pendingTerminalId = $terminal->id;
            $this->name = $terminal->name;
            $this->startLinking($links);

            return;
        }

        abort_unless($this->branch->hasModule('pdv'), 403);

        try {
            $this->showQr($links->renewLinking($company, $terminal));
        } catch (PdvPaymentException $e) {
            $this->addError('name', $e->getMessage());
        }
    }

    /** Todas as filiais ativas da empresa, para o seletor de destino ao mover. */
    #[Computed]
    public function allBranches(): Collection
    {
        return Branch::query()
            ->where('company_id', $this->branch->company_id)
            ->where('active', true)
            ->orderBy('name')
            ->get();
    }

    /** Mapeia terminal_id → nome do totem que o está usando, apenas para terminais desta filial. */
    #[Computed]
    public function terminalKioskUsage(): array
    {
        $terminalIds = $this->terminals->pluck('id')->all();

        if ($terminalIds === []) {
            return [];
        }

        return Kiosk::withoutGlobalScopes()
            ->where('company_id', $this->branch->company_id)
            ->whereIn('payment_terminal_id', $terminalIds)
            ->pluck('name', 'payment_terminal_id')
            ->map(fn ($name) => (string) $name)
            ->all();
    }

    /** Remove a maquininha do totem sem inativar (a maquininha segue disponível no PDV da filial). */
    public function releaseFromKiosk(int $terminalId): void
    {
        $this->authorizeCompanyAdmin();

        $terminal = $this->terminalQuery()->findOrFail($terminalId);

        $released = Kiosk::withoutGlobalScopes()
            ->where('company_id', $terminal->company_id)
            ->where('payment_terminal_id', $terminal->id)
            ->update(['payment_terminal_id' => null]);

        if ($released === 0) {
            $this->flash = 'Esta maquininha já não estava vinculada a nenhum totem.';
        } else {
            $this->flash = "Maquininha {$terminal->name} liberada do totem e disponível para o PDV.";
        }

        unset($this->terminalKioskUsage);
    }

    /** Abre o painel inline de mover-para-filial. */
    public function openMove(int $terminalId): void
    {
        $this->authorizeCompanyAdmin();
        $this->terminalQuery()->findOrFail($terminalId);

        $this->terminalToMove = $terminalId;
        $this->targetBranchId = null;
        $this->resetErrorBag('targetBranchId');
    }

    public function cancelMove(): void
    {
        $this->terminalToMove = null;
        $this->targetBranchId = null;
        $this->resetErrorBag('targetBranchId');
    }

    /**
     * Move a maquininha para outra filial: libera do totem atual (se houver) e atualiza branch_id.
     * Bloqueia com cobrança aberta (evita pagamento órfão) ou quando a filial de destino usa outro CPF/CNPJ.
     */
    public function moveToBranch(): void
    {
        $this->authorizeCompanyAdmin();

        $terminal = $this->terminalQuery()->findOrFail($this->terminalToMove);

        $targetBranch = Branch::query()
            ->where('company_id', $this->branch->company_id)
            ->where('active', true)
            ->find($this->targetBranchId);

        if (! $targetBranch) {
            $this->addError('targetBranchId', 'Escolha uma filial válida.');

            return;
        }

        if ((int) $targetBranch->id === (int) $this->branch->id) {
            $this->addError('targetBranchId', 'A maquininha já pertence a esta filial.');

            return;
        }

        if (! $targetBranch->hasModule('pdv')) {
            $this->addError('targetBranchId', "Ative o módulo PDV em {$targetBranch->name} antes de mover a maquininha.");

            return;
        }

        $hasOpenCharge = Payment::query()
            ->withoutGlobalScopes()
            ->where('payment_terminal_id', $terminal->id)
            ->where('status', 'pending')
            ->whereIn('terminal_status', KioskOrderService::OPEN_CHARGE_STATES)
            ->exists();

        if ($hasOpenCharge) {
            $this->addError('targetBranchId', 'Há uma cobrança em andamento nesta maquininha. Aguarde a confirmação antes de mover.');

            return;
        }

        // Mover só troca a filial: o documento do vínculo no ConnectTEF continua o mesmo.
        if (! $this->branchAcceptsTerminalDocument($terminal, $targetBranch)) {
            $this->addError('targetBranchId', "A filial {$targetBranch->name} não usa o mesmo CPF/CNPJ desta maquininha. Vincule a máquina de novo na filial de destino.");

            return;
        }

        // Libera de qualquer totem que esteja usando esta maquininha.
        Kiosk::withoutGlobalScopes()
            ->where('company_id', $terminal->company_id)
            ->where('payment_terminal_id', $terminal->id)
            ->update(['payment_terminal_id' => null]);

        $terminal->update(['branch_id' => $targetBranch->id]);

        Log::channel('payments')->info('Maquininha movida para outra filial', [
            'company_id' => $terminal->company_id,
            'terminal_id' => $terminal->id,
            'from_branch_id' => $this->branch->id,
            'to_branch_id' => $targetBranch->id,
        ]);

        $this->flash = "Maquininha {$terminal->name} movida para {$targetBranch->name}.";
        $this->terminalToMove = null;
        $this->targetBranchId = null;
        unset($this->terminals, $this->terminalKioskUsage, $this->linkedTerminalsCount);
    }

    private function branchAcceptsTerminalDocument(PaymentTerminal $terminal, Branch $target): bool
    {
        try {
            $document = app(CardTerminalLinkService::class)->documentFor(app('current.company'), $target);
        } catch (PdvPaymentException) {
            return false;
        }

        return $document === $terminal->customer?->document;
    }

    /** Falhas de envio nas últimas 24h por maquininha da filial (indicador de saúde). */
    #[Computed]
    public function recentSendFailures(): array
    {
        $terminalIds = $this->terminals->pluck('id')->all();

        if ($terminalIds === []) {
            return [];
        }

        return Payment::query()
            ->where('payment_gateway', 'connecttef')
            ->whereIn('payment_terminal_id', $terminalIds)
            ->where('terminal_status', 'send_failed')
            ->where('created_at', '>=', now()->subDay())
            ->selectRaw('payment_terminal_id, COUNT(*) as total')
            ->groupBy('payment_terminal_id')
            ->pluck('total', 'payment_terminal_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /** Envia um cupom de teste de conexão para a Smart POS ativa (sem valor financeiro). */
    public function testPrint(int $terminalId, CardTerminalGatewayInterface $gateway, KioskTicketImage $image): void
    {
        $this->authorizeCompanyAdmin();
        $this->resetErrorBag('testPrint');

        $terminal = $this->terminalQuery()
            ->with('customer')
            ->where('status', PaymentTerminal::STATUS_ACTIVE)
            ->whereNotNull('external_terminal_id')
            ->findOrFail($terminalId);

        $lines = implode("\n", [
            'TESTE DE CONEXAO',
            str_repeat('-', 24),
            $terminal->name,
            $this->branch->name,
            now()->format('d/m/Y H:i:s'),
            str_repeat('-', 24),
            'Maquininha conectada.',
        ]);

        try {
            $gateway->requestPrint([
                'referencia' => 'tp-'.$terminal->id.'-'.Str::uuid(),
                'documentoCliente' => $terminal->customer?->document,
                'smartposId' => $terminal->external_terminal_id,
                'conteudo' => ['tipo' => 'base64', 'base64' => base64_encode($image->render($lines))],
            ]);
        } catch (ConnectTefException $e) {
            Log::channel('payments')->warning('Falha ao enviar impressão de teste para a maquininha', [
                'company_id' => $this->branch->company_id,
                'terminal_id' => $terminal->id,
                'code' => $e->codigo,
            ]);
            $this->addError('testPrint', 'Não foi possível falar com a maquininha ('.$e->codigo.'). Verifique se ela está ligada e conectada.');

            return;
        }

        $this->flash = "Teste enviado para {$terminal->name}. Confira se o papel saiu na maquininha.";
    }

    /** Inativa a maquininha e a remove do PDV. O vínculo no ConnectTEF não é apagado aqui. */
    public function deactivate(int $terminalId): void
    {
        $this->authorizeCompanyAdmin();

        if (! $this->release($this->terminalQuery()->findOrFail($terminalId))) {
            return;
        }

        if ($this->pendingTerminalId === $terminalId) {
            $this->cancelLinking();
        }

        $this->flash = 'Maquininha inativada e removida do PDV.';
        unset($this->terminals, $this->linkedTerminalsCount, $this->billedCount);
    }

    public function togglePixNfc(int $terminalId): void
    {
        $this->authorizeCompanyAdmin();
        abort_unless(config('pdv.pix_nfc_enabled', true), 404);

        $terminal = $this->terminalQuery()->findOrFail($terminalId);
        $terminal->update(['pix_nfc_enabled' => ! $terminal->pix_nfc_enabled]);
        unset($this->terminals);
        $this->flash = $terminal->pix_nfc_enabled
            ? "Pix por aproximação (NFC) habilitado em {$terminal->name}."
            : "Pix por aproximação (NFC) desabilitado em {$terminal->name}.";
    }

    /** Inativa e tira da fatura; se a assinatura não puder ser atualizada, nada muda. */
    private function release(PaymentTerminal $terminal): bool
    {
        try {
            app(SubscriptionBillingService::class)->removeCardTerminal(
                app('current.company'),
                $terminal,
                fn () => $terminal->update(['status' => PaymentTerminal::STATUS_INACTIVE]),
            );
        } catch (\Throwable $e) {
            if (! $e instanceof SubscriptionBillingException) {
                report($e);
            }

            $this->addError('testPrint', $e instanceof SubscriptionBillingException
                ? $e->getMessage()
                : 'Não foi possível atualizar sua assinatura agora. A maquininha não foi inativada.');

            return false;
        }

        return true;
    }

    /** Maquininhas desta filial que entram na fatura. */
    #[Computed]
    public function billedCount(): int
    {
        return AddonModulePricing::billableTerminalCount(app('current.company'), $this->branch->id);
    }

    #[Computed]
    public function awaitingActivation(): bool
    {
        return ActivationPaymentService::isAwaitingActivation(app('current.company'));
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
