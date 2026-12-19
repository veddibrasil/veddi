<?php

namespace App\Livewire\Admin\Pdv;

use App\Livewire\Admin\Pdv\Concerns\HasBranchContext;
use App\Livewire\Admin\Pdv\Concerns\HasCartManagement;
use App\Livewire\Admin\Pdv\Concerns\HasCashSession;
use App\Livewire\Admin\Pdv\Concerns\HasCatalog;
use App\Livewire\Admin\Pdv\Concerns\HasClosingReports;
use App\Livewire\Admin\Pdv\Concerns\HasCustomerManagement;
use App\Livewire\Admin\Pdv\Concerns\HasDeliveryFee;
use App\Livewire\Admin\Pdv\Concerns\HasManualDiscount;
use App\Livewire\Admin\Pdv\Concerns\HasOrderCancellation;
use App\Livewire\Admin\Pdv\Concerns\HasOrderTotals;
use App\Livewire\Admin\Pdv\Concerns\HasPaymentFlow;
use App\Livewire\Admin\Pdv\Concerns\HasPaymentState;
use App\Livewire\Admin\Pdv\Concerns\HasProductLookup;
use App\Livewire\Admin\Pdv\Concerns\HasScheduling;
use App\Livewire\Admin\Pdv\Concerns\HasSplitPayment;
use App\Models\Order;
use App\Models\PdvAuditLog;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

/** Venda direta / balcão. Fluxo de mesa/comanda fica em {@see TabTerminal}. */
class Terminal extends Component
{
    use \App\Livewire\Concerns\AppliesChannelPricing;
    use HasBranchContext;
    use HasCartManagement;
    use HasCashSession;
    use HasCatalog;
    use HasClosingReports;
    use HasCustomerManagement;
    use HasDeliveryFee;
    use HasManualDiscount;
    use HasOrderCancellation;
    use HasOrderTotals;
    use HasPaymentFlow;
    use HasPaymentState;
    use HasProductLookup;
    use HasScheduling;
    use HasSplitPayment;
    use WithPagination;

    // ── Estado da interface ──────────────────────────────────────────────────
    public string $step = 'catalog'; // open_cash | catalog | payment | pix | success | close_cash

    public bool $showSessionHistory = false;

    // ── Filial ───────────────────────────────────────────────────────────────
    public ?int $selectedBranchId = null;

    // ── Catálogo ─────────────────────────────────────────────────────────────
    public string $search = '';

    public ?int $activeCategoryId = null;

    // ── Leitor de código de barras ────────────────────────────────────────────
    public string $barcodeInput = '';

    // ── Carrinho: [cartKey => [product_id, name, price, qty, options?]] ──────
    public array $cart = [];

    /** Linha do carrinho que recebeu o último lançamento: alvo do +/− do teclado (adjustLastCartItem). */
    #[Locked]
    public ?string $lastCartKey = null;

    // ── Cliente (opcional) ───────────────────────────────────────────────────
    public string $customerQuery = '';

    public string $customerName = '';

    // Só muda por selectCustomer()/lookupCustomer()/createCustomer(), que filtram pela empresa.
    #[Locked]
    public ?int $customerId = null;

    public bool $customerFound = false;

    public array $customerResults = [];

    // ── Pagamento ─────────────────────────────────────────────────────────────
    public string $paymentMethod = 'cash';

    public string $cashReceivedInput = '';

    // ── Desconto manual ───────────────────────────────────────────────────────
    public string $manualDiscountType = 'fixed'; // 'fixed' | 'percent'

    public string $manualDiscountInput = '';

    #[Locked]
    public float $manualDiscountAmount = 0.0;

    #[Locked]
    public bool $manualDiscountAllowed = false;

    public bool $serviceFeeWaived = false;

    public bool $couvertFeeWaived = false;

    // Só aparece se company.canUseFiscalNotes() — desmarcado por padrão. Marcado, emite a nota
    // e imprime quando autorizar; desmarcado, o pedido vai pro Controle de notas fiscais.
    public bool $issueFiscalNote = false;

    #[Locked]
    public bool $canUseFiscalNotes = false;

    // ── Entrega ───────────────────────────────────────────────────────────────
    public string $deliveryType = 'balcao'; // 'balcao' | 'entrega' | 'retirar'

    public string $deliveryAddress = '';

    public string $deliveryNumber = '';

    public string $deliveryComplement = '';

    public string $deliveryNeighborhood = '';

    public string $deliveryCity = '';

    public string $deliveryState = '';

    public string $deliveryCep = '';

    #[Locked]
    public float $deliveryFeeAmount = 0.0;

    public ?string $deliveryFeeError = null;

    public string $deliveryPaymentStatus = 'paid'; // 'paid' | 'on_delivery' — só relevante quando deliveryType === 'entrega'

    public string $pickupPaymentStatus = 'paid'; // 'paid' | 'on_pickup' — só relevante quando deliveryType === 'retirar'

    // ── Agendamento ───────────────────────────────────────────────────────────
    public bool $isScheduled = false;

    public string $scheduleDate = '';

    public string $scheduleTime = '';

    // ── Observação ────────────────────────────────────────────────────────────
    public string $notes = '';

    // ── Resultado ─────────────────────────────────────────────────────────────
    public float $changeAmount = 0.0;

    public ?string $lastOrderNumber = null;

    public ?float $lastOrderTotal = null;

    public ?int $lastOrderId = null;

    // ── Cancelar pedido (modal próprio — não fecha sozinho, só por ação do
    //    operador: confirmar ou clicar em "Voltar". Guarda seu próprio id/número
    //    pra não depender de $lastOrderId, que o card de sucesso pode zerar
    //    sozinho via timeout enquanto o modal ainda está aberto) ──────────────

    public ?int $cancelModalOrderId = null;

    public string $cancelModalOrderNumber = '';

    public string $cancelReasonCode = '';

    /** Descrição livre do cancelamento — obrigatória quando o motivo é "Outro". */
    public string $cancelReasonDescription = '';

    public bool $cancelAsksProduction = false;

    public bool $cancelProductionKept = true;

    // ── Cliente novo (criação inline) ─────────────────────────────────────────
    public bool $showCreateCustomer = false;

    public string $newCustomerName = '';

    public string $newCustomerPhone = '';

    public ?string $createCustomerError = null;

    // ── Caixa (sessão PDV) ────────────────────────────────────────────────────
    #[Locked]
    public ?int $cashSessionId = null;

    public string $openingAmountInput = '';

    public string $terminalName = '';

    public string $closingAmountInput = '';

    public string $reconciliationNotes = '';

    // ── Movimentação manual do caixa ─────────────────────────────────────────
    public string $cashMovementType = 'supply'; // supply | withdrawal

    public string $cashMovementAmountInput = '';

    public string $cashMovementReason = '';

    public bool $showCashMovementForm = false;

    // ── Fechamento de comanda (sempre null aqui — Terminal não abre mesa/comanda,
    //    só TabTerminal. Fica declarado porque HasOrderTotals bifurca nele pra
    //    reaproveitar os mesmos cálculos de total/taxa do wizard de pagamento) ──
    #[Locked]
    public ?int $closingTabOrderId = null;

    // ── Relatórios de fechamento ──────────────────────────────────────────────
    // Travados: caixa não abre a lista nem o fechamento de outro operador setando direto
    // (openClosingReports()/viewClosedSession() barram o caixa).
    #[Locked]
    public bool $showClosingReports = false;

    #[Locked]
    public ?int $viewingClosedSessionId = null;

    // ── Permissões ────────────────────────────────────────────────────────────
    #[Locked]
    public bool $canOperate = false;

    /** Caixa não vê o botão de imprimir fechamento (relatório é só visualização pra ele). */
    #[Locked]
    public bool $isCaixa = false;

    /** Só venda direta (pdv.sell sem pdv.operate) não abre Mesas/Comandas: o botão levaria a 403. */
    #[Locked]
    public bool $canOpenTabs = false;

    // Sempre false no Terminal: garçom (pdv.waiter_operate sem pdv.operate) é redirecionado pro
    // TabTerminal (mesa/comanda) já no Selector, antes de chegar aqui. Propriedade continua
    // existindo porque traits compartilhadas com TabTerminal (HasCashSession, HasManualDiscount,
    // HasOrderCancellation, HasClosingReports) checam `$this->isWaiter` internamente.
    #[Locked]
    public bool $isWaiter = false;

    public function mount(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $user = auth()->user();

        abort_unless($company, 403);
        abort_unless($company->pdv_module_enabled, 403, 'Módulo PDV não está habilitado para esta empresa.');

        $canFullyOperate = (bool) $user?->hasPermission('pdv.operate', $company);
        // pdv.sell: só a venda direta (ex.: cozinha anotando pedido por telefone/WhatsApp). Sem
        // pdv.operate, cai no mesmo recorte do caixa: sem relatórios nem valores de caixa.
        $canSell = (bool) $user?->hasPermission('pdv.sell', $company);

        abort_unless($canFullyOperate || $canSell, 403);

        $this->canOperate = true;
        $this->isCaixa = ! $canFullyOperate || $user->roleForCompany($company) === 'caixa';
        $this->canOpenTabs = $canFullyOperate;
        $this->manualDiscountAllowed = (bool) $company->pdv_manual_discount_enabled;

        $this->selectedBranchId = $this->resolveInitialBranch($company, $user)?->id;
        abort_unless($this->selectedBranchId, 403, 'O módulo PDV não está ativo nesta filial.');
        $this->syncFiscalAutoIssueDefault();

        $this->syncCashSession();
        $this->discardOrphanTerminalOrder();
    }

    // ── Filial ───────────────────────────────────────────────────────────────

    public function updatedSelectedBranchId(): void
    {
        $this->assertSelectedBranchBelongsToCurrentCompany();

        // Venda dividida com parte aprovada: volta à filial do pedido.
        if ($this->blockedByPartialSplit()) {
            $this->selectedBranchId = Order::query()->whereKey($this->terminalOrderId)->value('branch_id');

            return;
        }

        $this->syncAvailablePaymentMethod();
        $this->discardTerminalOrder();

        $this->cart = [];
        $this->activeCategoryId = null;
        $this->search = '';
        unset($this->branchServiceCharge);

        $company = app()->bound('current.company') ? app('current.company') : null;
        if ($company) {
            $this->rememberSelectedBranch($company->id);
        }

        $this->resetClosedSessionsPage();

        $this->syncFiscalAutoIssueDefault();
        $this->syncCashSession();
    }

    public function resetTerminal(): void
    {
        if (! $this->discardTerminalOrder()) {
            return;
        }

        $this->resetCartForNextOrder();
        $this->dismissOrderSuccess();
    }

    /**
     * Só limpa o card flutuante de sucesso (número, total, troco) — nunca mexe no
     * carrinho, porque o operador pode já ter começado a montar o próximo pedido
     * enquanto o card do anterior ainda estava na tela. Também não mexe no modal
     * de cancelamento: ele guarda seu próprio id/número e só fecha por ação
     * explícita do operador (ver `HasOrderCancellation`), mesmo que esse card
     * suma sozinho pelo timeout enquanto o modal está aberto.
     */
    public function dismissOrderSuccess(): void
    {
        $this->lastOrderNumber = null;
        $this->lastOrderTotal = null;
        $this->lastOrderId = null;
        $this->changeAmount = 0.0;
    }

    /** Venda direta cobra na maquininha integrada quando houver uma vinculada (ver HasCardDetails). */
    public function supportsIntegratedCharge(): bool
    {
        return true;
    }

    private function resetCartForNextOrder(): void
    {
        $this->cart = [];
        $this->customerQuery = '';
        $this->customerName = '';
        $this->customerId = null;
        $this->customerFound = false;
        $this->customerResults = [];
        $this->notes = '';
        $this->step = 'catalog';
        $this->showSessionHistory = false;
        $this->resetPaymentState();
        $this->resetDeliveryState();
        $this->resetScheduleState();
    }

    private function audit(string $action, array $data = []): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;

        if (! $company) {
            return;
        }

        PdvAuditLog::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $this->selectedBranchId,
            'pdv_cash_session_id' => $this->cashSessionId,
            'order_id' => $data['order_id'] ?? null,
            'user_id' => auth()->id(),
            'action' => $action,
            'amount' => $data['amount'] ?? null,
            'reason' => $data['reason'] ?? null,
            'metadata' => $data['metadata'] ?? null,
        ]);
    }

    public function render()
    {
        // Total mudou (desconto, taxa, entrega): as partes automáticas acompanham.
        $this->balanceAutoSplitParts();

        return view('livewire.admin.pdv.terminal')
            ->layout('layouts.app.pdv', ['title' => 'PDV']);
    }

    /** Canal do preço (M-Card-2): ver App\Livewire\Concerns\AppliesChannelPricing. */
    protected function priceChannel(): string
    {
        return 'pdv';
    }
}
