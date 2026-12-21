<?php

namespace App\Livewire\Admin\Pdv;

use App\DTOs\CardPaymentDetails;
use App\Exceptions\PdvPaymentException;
use App\Livewire\Admin\Pdv\Concerns\HasBranchContext;
use App\Livewire\Admin\Pdv\Concerns\HasCashSession;
use App\Livewire\Admin\Pdv\Concerns\HasCatalog;
use App\Livewire\Admin\Pdv\Concerns\HasCustomerManagement;
use App\Livewire\Admin\Pdv\Concerns\HasManualDiscount;
use App\Livewire\Admin\Pdv\Concerns\HasOpenTabs;
use App\Livewire\Admin\Pdv\Concerns\HasOrderTotals;
use App\Livewire\Admin\Pdv\Concerns\HasPaymentState;
use App\Livewire\Admin\Pdv\Concerns\HasProductLookup;
use App\Livewire\Admin\Pdv\Concerns\HasSplitPayment;
use App\Livewire\Admin\Pdv\Concerns\HasTableItemPayments;
use App\Livewire\Admin\Pdv\Concerns\HasTabPayments;
use App\Models\Payment;
use App\Models\PdvAuditLog;
use App\Models\Product;
use App\Models\User;
use App\Services\Company\UserCreationService;
use App\Services\Order\OrderService;
use App\Services\Pdv\TableTerminalChargeService;
use App\Services\Pdv\TabPaymentService;
use App\Support\Modules\ModuleAccess;
use App\Support\MoneyInput;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/** Mesa/comanda. Venda direta/balcão fica em {@see Terminal}. */
class TabTerminal extends Component
{
    #[On('table-qr-approved')]
    public function onTableQrApproved(): void
    {
        // Re-renderiza imediatamente o mapa de mesas após aprovação do pedido pelo QR.
    }

    use \App\Livewire\Concerns\AppliesChannelPricing;
    use HasBranchContext;
    use HasCashSession;
    use HasCatalog;
    use HasCustomerManagement;
    use HasManualDiscount;
    use HasOpenTabs;
    use HasOrderTotals;
    use HasPaymentState;
    use HasProductLookup;
    use HasSplitPayment;
    use HasTableItemPayments;
    use HasTabPayments;

    /** Visão das mesas no salão: grade/lista padrão ou mapa posicionado (M-PDV-1). */
    public string $tableViewMode = 'list';

    // ── Estado da interface ──────────────────────────────────────────────────
    public string $step = 'catalog'; // catalog | payment | pix

    public bool $showSessionHistory = false;

    public string $tableTerminalMethod = 'credit';

    public string $tablePaymentMethod = 'credit';

    public string $tablePaymentAmount = '';

    public string $tablePaymentChannel = 'integrated';

    #[Locked]
    public ?int $pendingTableChargeId = null;

    // ── Filial ───────────────────────────────────────────────────────────────
    public ?int $selectedBranchId = null;

    // ── Catálogo ─────────────────────────────────────────────────────────────
    public string $search = '';

    public ?int $activeCategoryId = null;

    // ── Leitor de código de barras ────────────────────────────────────────────
    public string $barcodeInput = '';

    // ── Sempre vazio: comanda não usa carrinho pendente, o clique já lança
    //    direto na order (sendProductToComanda). Propriedade existe só porque
    //    HasProductLookup/HasOrderTotals são compartilhadas com o Terminal. ────
    public array $cart = [];

    // ── Sempre 'balcao': mesa/comanda não tem fluxo de entrega. Propriedade
    //    existe só porque HasCustomerManagement é compartilhada com o Terminal. ─
    #[Locked]
    public string $deliveryType = 'balcao';

    // ── Cliente (opcional) ───────────────────────────────────────────────────
    public string $customerQuery = '';

    public string $customerName = '';

    // Só muda por selectCustomer()/lookupCustomer()/createCustomer(), que filtram pela empresa.
    #[Locked]
    public ?int $customerId = null;

    public bool $customerFound = false;

    public array $customerResults = [];

    // ── Pagamento (fechamento de comanda) ────────────────────────────────────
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

    // ── Observação ────────────────────────────────────────────────────────────
    public string $notes = '';

    // ── Resultado ─────────────────────────────────────────────────────────────
    public float $changeAmount = 0.0;

    public ?string $lastOrderNumber = null;

    public ?float $lastOrderTotal = null;

    public ?int $lastOrderId = null;

    public bool $lastOrderWasKiosk = false;

    public function supportsIntegratedCharge(): bool
    {
        $order = $this->findOpenTab($this->closingTabOrderId);

        return $order && app(TabPaymentService::class)->enabledFor($order);
    }

    /** O divisor legado não envia uma cobrança única para comandas diferentes. */
    public function splitChargeAvailable(): bool
    {
        return false;
    }

    public function isIntegratedCardCharge(): bool
    {
        return $this->paymentMethod === 'credit_card'
            && $this->cardChannel === 'integrated'
            && ! $this->isSplitPayment;
    }

    public function isIntegratedSingleCharge(): bool
    {
        return $this->isIntegratedCardCharge()
            || ($this->paymentMethod === 'pix'
                && $this->pixChannel === 'integrated'
                && ! $this->isSplitPayment);
    }

    // ── Cliente novo (criação inline) ─────────────────────────────────────────
    public bool $showCreateCustomer = false;

    public string $newCustomerName = '';

    public string $newCustomerPhone = '';

    public ?string $createCustomerError = null;

    // ── Caixa (sessão PDV) ────────────────────────────────────────────────────
    #[Locked]
    public ?int $cashSessionId = null;

    public string $terminalName = '';

    // ── Mesa / Comanda ───────────────────────────────────────────────────────
    public ?int $selectedTableId = null;

    public string $newTableNumber = '';

    public string $tableSearch = '';

    public string $tableStatusFilter = 'all'; // all | occupied | free | bill_requested

    public bool $showTransferMergeModal = false;

    public ?int $transferTargetTableId = null;

    public ?int $mergeTargetOrderId = null;

    public ?int $editingItemNotesId = null;

    public string $editingItemNotesInput = '';

    // Nome opcional informado ao abrir comanda — só usado quando a mesa ainda não tem
    // comanda vinculada nesta seleção (ver HasOpenTabs::buildTabLabel).
    public string $tabCustomerName = '';

    // Marca que o operador escolheu explicitamente abrir uma comanda nova numa mesa
    // que já tem outra(s) aberta(s) — sem isso, mesa ocupada sempre cai na tela de
    // escolha em vez de ir direto pro catálogo.
    public bool $openingNewTabForTable = false;

    // Ids de comanda/mesa abertas: só mudam pelos métodos de HasOpenTabs, que validam empresa e
    // filial (findOpenTab). Abertos, o payload apontava pra comanda de qualquer empresa.
    #[Locked]
    public ?int $openTabOrderId = null;

    #[Locked]
    public ?int $closingTabOrderId = null;

    // Fechamento em grupo: paga todas as comandas abertas de uma mesa de uma vez, num
    // único modal — mutuamente exclusivo com $closingTabOrderId (só um dos dois setado).
    #[Locked]
    public ?int $closingTableId = null;

    #[Locked]
    public ?int $viewingTabItemsOrderId = null;

    // ── Permissões ────────────────────────────────────────────────────────────
    #[Locked]
    public bool $canOperate = false;

    // Garçom: só abre mesa/comanda e lança itens — sem caixa, pagamento, desconto ou cancelamento.
    #[Locked]
    public bool $isWaiter = false;

    // ── Atalho: adicionar garçom (só pra quem gerencia usuários, com o módulo Garçom ativo) ──
    #[Locked]
    public bool $canManageUsers = false;

    #[Locked]
    public bool $waiterModuleEnabled = false;

    public bool $showQuickWaiterForm = false;

    public string $quickWaiterName = '';

    public string $quickWaiterEmail = '';

    public int $quickWaiterBranchId = 0;

    public ?string $waiterCreatedMessage = null;

    public function mount(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $user = auth()->user();

        abort_unless($company, 403);
        abort_unless($company->pdv_module_enabled, 403, 'Módulo PDV não está habilitado para esta empresa.');

        $canFullyOperate = (bool) $user?->hasPermission('pdv.operate', $company);
        $canWaiterOperate = (bool) $user?->hasPermission('pdv.waiter_operate', $company)
            && $company->waiter_module_enabled;

        abort_unless($canFullyOperate || $canWaiterOperate, 403, 'Módulo Garçom não está habilitado para esta empresa.');

        $this->canOperate = true;
        $this->isWaiter = ! $canFullyOperate && $canWaiterOperate;
        $this->manualDiscountAllowed = (bool) $company->pdv_manual_discount_enabled;
        $this->canManageUsers = ! $this->isWaiter && (bool) $user?->hasPermission('users.manage', $company);
        $this->waiterModuleEnabled = (bool) $company->waiter_module_enabled;

        $this->selectedBranchId = $this->resolveInitialBranch($company, $user)?->id;
        abort_unless($this->selectedBranchId, 403, $this->isWaiter ? 'O módulo Garçom não está ativo nesta filial.' : 'O módulo PDV não está ativo nesta filial.');
        $this->syncFiscalAutoIssueDefault();

        if ($this->isWaiter) {
            $this->step = 'catalog';

            return;
        }

        // Não-garçom precisa de caixa aberto pra fechar comanda (a cobrança entra na conferência
        // dele) — mas quem abre/fecha caixa é só o Terminal (venda direta). Sem sessão, manda
        // abrir lá primeiro em vez de duplicar a UI de abertura de caixa aqui.
        $this->syncCashSession();

        if (! $this->cashSessionId) {
            $this->redirect(route('admin.pdv.checkout'));

            return;
        }

        $this->step = 'catalog';
    }

    // ── Filial ───────────────────────────────────────────────────────────────

    public function updatedSelectedBranchId(): void
    {
        $this->assertSelectedBranchBelongsToCurrentCompany();
        $this->syncAvailablePaymentMethod();

        $this->activeCategoryId = null;
        $this->search = '';
        $this->tableSearch = '';
        $this->tableStatusFilter = 'all';
        $this->openTabOrderId = null;
        $this->selectedTableId = null;
        $this->tabCustomerName = '';
        $this->openingNewTabForTable = false;
        $this->notes = '';
        $this->showTransferMergeModal = false;
        $this->editingItemNotesId = null;
        $this->editingItemNotesInput = '';
        unset($this->branchServiceCharge);

        $company = app()->bound('current.company') ? app('current.company') : null;
        if ($company) {
            $this->rememberSelectedBranch($company->id);
        }

        $this->syncFiscalAutoIssueDefault();

        if ($this->isWaiter) {
            $this->step = 'catalog';

            return;
        }

        $this->syncCashSession();

        if (! $this->cashSessionId) {
            $this->redirect(route('admin.pdv.checkout'));
        }
    }

    /** Lançamento direto na comanda — sem carrinho pendente, ao contrário do Terminal. */
    public function addProduct(int $productId, int $quantity = 1, ?string $itemNotes = null): void
    {
        if (! $this->selectedBranchId) {
            return;
        }

        $quantity = max(1, min(99, $quantity));

        $product = Product::withoutGlobalScopes()
            ->whereHas('branches', fn ($q) => $q
                ->where('branches.id', $this->selectedBranchId)
                ->where('branch_product.available', true)
                ->whereNull('branch_product.system_paused_at')
            )
            ->where('active', true)
            ->where('available_in_pdv', true)
            ->find($productId);

        if (! $product || ! $this->checkStockBeforeAdd($productId, $product->name, $quantity)) {
            return;
        }

        $this->sendProductToComanda($product, [], $quantity, $itemNotes);

        if ($this->getErrorBag()->isEmpty()) {
            $this->dispatch('product-added-to-cart', name: $product->name, quantity: $quantity, isTab: true);
        }
    }

    public function addProductWithOptions(int $productId, array $optionSelections, int $quantity = 1, ?string $itemNotes = null): void
    {
        if (! $this->selectedBranchId) {
            return;
        }

        $quantity = max(1, min(99, $quantity));

        $product = Product::withoutGlobalScopes()
            ->with('optionGroups')
            ->whereHas('branches', fn ($q) => $q
                ->where('branches.id', $this->selectedBranchId)
                ->where('branch_product.available', true)
                ->whereNull('branch_product.system_paused_at')
            )
            ->where('active', true)
            ->where('available_in_pdv', true)
            ->find($productId);

        if (! $product || ! $this->checkStockBeforeAdd($productId, $product->name, $quantity)) {
            return;
        }

        $this->sendProductToComanda($product, $optionSelections, $quantity, $itemNotes);

        if ($this->getErrorBag()->isEmpty()) {
            $this->dispatch('product-added-to-cart', name: $product->name, quantity: $quantity, isTab: true);
        }
    }

    public function quickCreateWaiter(): void
    {
        $company = app('current.company')->fresh();
        $user = auth()->user();

        abort_unless($company, 403);
        abort_unless($company->waiter_module_enabled, 403, 'Módulo Garçom não está habilitado para esta empresa.');
        abort_unless($user?->hasPermission('users.manage', $company), 403);

        $lockedBranchId = $user->lockedBranchId($company);
        $allowedBranchIds = $lockedBranchId !== null
            ? [$lockedBranchId]
            : [0, ...app(ModuleAccess::class)->branchesWith($company, 'waiter')->pluck('id')->all()];

        $this->validate([
            'quickWaiterName' => 'required|string|max:255',
            'quickWaiterEmail' => 'required|email|unique:users,email',
            'quickWaiterBranchId' => ['integer', \Illuminate\Validation\Rule::in($allowedBranchIds)],
        ], [
            'quickWaiterName.required' => 'Informe o nome.',
            'quickWaiterEmail.required' => 'Informe o e-mail.',
            'quickWaiterEmail.unique' => 'Este e-mail já está em uso.',
        ]);

        $targetBranchId = $lockedBranchId ?? ($this->quickWaiterBranchId ?: null);
        $waiter = UserCreationService::create($company, $this->quickWaiterName, $this->quickWaiterEmail, 'garcom', $targetBranchId);

        $this->reset(['quickWaiterName', 'quickWaiterEmail', 'quickWaiterBranchId', 'showQuickWaiterForm']);
        $this->waiterCreatedMessage = "Garçom {$waiter->name} criado e e-mail de boas-vindas enviado.";
        unset($this->waiters);
    }

    #[Computed]
    public function waiters(): \Illuminate\Support\Collection
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $user = auth()->user();

        if (! $company || ! $this->canManageUsers || ! $this->waiterModuleEnabled || ! $user?->hasPermission('users.manage', $company)) {
            return collect();
        }

        $lockedBranchId = $user->lockedBranchId($company);

        return User::whereHas('companies', fn ($q) => $q
            ->where('companies.id', $company->id)
            ->where('company_user.role', 'garcom')
            ->when($lockedBranchId !== null, fn ($bq) => $bq->where('company_user.branch_id', $lockedBranchId))
        )
            ->with(['companies' => fn ($q) => $q->where('companies.id', $company->id)])
            ->orderBy('name')
            ->get()
            ->map(fn (User $waiter) => [
                'id' => $waiter->id,
                'name' => $waiter->name,
                'email' => $waiter->email,
                'branch_id' => $waiter->companies->first()?->pivot->branch_id,
            ]);
    }

    public function backToCatalog(): void
    {
        if ($this->pendingTableChargeId) {
            $this->addError('order', 'Conclua ou concilie a cobrança da mesa antes de sair.');

            return;
        }
        if ($this->tabCloseAfterTerminal && $this->pendingTabPayment?->status === 'pending') {
            $this->addError('order', 'Conclua ou cancele a cobrança antes de sair do fechamento.');

            return;
        }
        $this->showTabPaymentModal = false;
        $this->closingTabOrderId = null;
        $this->closingTableId = null;
        $this->step = 'catalog';
        $this->resetPaymentState();
    }

    /** Confirma o fechamento da comanda em pagamento — wrapper público pro closeTab() privado de HasOpenTabs. */
    public function confirmCloseTab(?string $cashReceived = null): void
    {
        $this->syncCashReceivedFromClient($cashReceived);
        $order = $this->findOpenTab($this->closingTabOrderId);
        if ($this->isSplitPayment && $order && app(TabPaymentService::class)->enabledFor($order)) {
            if ($this->tabPendingPaymentId) {
                $this->addError('order', 'Aguarde a confirmação da maquininha.');

                return;
            }
            if ($order->tabBalance() > 0) {
                $this->receiveCheckoutTabSplit();

                return;
            }
            $this->isSplitPayment = false;
            $this->splitPayments = [];
            $this->paymentMethod = 'cash';
        }
        if ($this->isIntegratedSingleCharge() && $this->startIntegratedTabClose()) {
            return;
        }
        $this->closeTab();
    }

    private function receiveCheckoutTabSplit(): void
    {
        $order = $this->findOpenTab($this->closingTabOrderId);
        if (! $order) {
            $this->addError('order', 'Comanda não encontrada.');

            return;
        }

        try {
            if (! $order->hasTabPayments()) {
                if ($error = $this->manualDiscountError(app('current.company'))) {
                    throw new PdvPaymentException($error);
                }
                app(OrderService::class)->applyManualDiscountToOrder(
                    $order, $this->manualDiscountAmount, $this->serviceFeeWaived, $this->couvertFeeWaived,
                );
            }
            $this->tabPaymentOrderId = $order->id;
            $this->receiveTabPayment();
            unset($this->closingTabOrder, $this->cartTotalAfterDiscount, $this->openTabs);
        } catch (\Throwable $e) {
            $this->addError('order', $e instanceof PdvPaymentException ? $e->getMessage() : 'Não foi possível receber esta parte.');
        }
    }

    /** Confirma o pagamento combinado de todas as comandas da mesa — wrapper público pro closeTableTabs() privado de HasOpenTabs. */
    public function confirmCloseTableTabs(?string $cashReceived = null): void
    {
        if ($this->pendingTableChargeId) {
            $this->addError('order', 'Aguarde a cobrança da mesa ou resolva a pendência na conciliação.');

            return;
        }
        $this->syncCashReceivedFromClient($cashReceived);
        if ($this->isIntegratedSingleCharge()) {
            $this->addError('order', 'Na fase atual, feche cada comanda separadamente para usar a maquininha integrada.');

            return;
        }
        $this->closeTableTabs();
    }

    public function startCombinedTableCharge(): void
    {
        abort_unless(! $this->isWaiter, 403);
        if ($this->pendingTableChargeId) {
            return;
        }
        $company = app('current.company');
        $session = $this->currentTabCashSession();
        $terminal = $this->selectedIntegratedTerminal();
        if (! $this->closingTableId || ! $session || ! $terminal || ! $this->selectedBranchId) {
            $this->addError('order', 'Mesa, caixa ou maquininha não disponível.');

            return;
        }
        if (! in_array($this->tablePaymentMethod, ['credit', 'debit', 'pix'], true)) {
            $this->addError('order', 'Escolha crédito, débito ou Pix.');

            return;
        }
        $paymentMethod = $this->tablePaymentMethod === 'pix' ? 'pix' : 'credit_card';
        if (! in_array($paymentMethod, $this->availablePaymentMethods, true)) {
            $this->addError('order', 'Forma de pagamento indisponível nesta filial.');

            return;
        }

        try {
            $selections = $this->prepareTableItemReceipt();
            $amount = MoneyInput::toFloat($this->tablePaymentAmount);
            $details = $this->tablePaymentMethod === 'pix'
                ? CardPaymentDetails::pix()
                : new CardPaymentDetails($this->tablePaymentMethod);
            $charge = app(TableTerminalChargeService::class)->start(
                $this->closingTableId, $company->id, $this->selectedBranchId,
                $terminal, $details, $session, auth()->user(),
                $this->serviceFeeAmount, $this->couvertFeeAmount,
                $this->companyCustomerId(), $this->checkoutFiscalRecipient(), $this->checkoutFiscalPreference(),
                $this->issueFiscalNote && $this->canUseFiscalNotes, $this->fiscalDecision?->model, $amount,
                $selections, $this->tablePayerName, $this->tableReceiptToken,
            );
            $this->pendingTableChargeId = $charge->id;
            unset($this->closingTableOrders, $this->openTabs);
        } catch (\Throwable $e) {
            $this->addError('order', $e instanceof PdvPaymentException ? $e->getMessage() : 'Não foi possível iniciar a cobrança da mesa.');
        }
    }

    public function receiveCombinedTablePayment(): void
    {
        abort_unless(! $this->isWaiter, 403);
        $this->resetErrorBag('order');
        if ($this->pendingTableChargeId) {
            return;
        }
        if (! in_array($this->tablePaymentChannel, ['integrated', 'manual'], true)) {
            $this->addError('order', 'Escolha maquininha integrada ou registro manual.');

            return;
        }
        try {
            $selections = $this->prepareTableItemReceipt();
        } catch (PdvPaymentException $exception) {
            $this->addError('order', $exception->getMessage());

            return;
        }
        $amount = MoneyInput::toFloat($this->tablePaymentAmount);
        if ($amount <= 0 || $amount > $this->cartTotalAfterDiscount + 0.001) {
            $this->addError('order', 'Informe um valor maior que zero e até o saldo da mesa.');

            return;
        }
        if ($this->tablePaymentMethod !== 'cash' && $this->tablePaymentChannel === 'integrated') {
            $this->startCombinedTableCharge();

            return;
        }
        $method = match ($this->tablePaymentMethod) {
            'cash' => 'cash',
            'pix' => 'pix_manual',
            'credit', 'debit' => 'card_machine',
            default => null,
        };
        $availableMethod = $method === 'card_machine' ? 'credit_card' : ($method === 'pix_manual' ? 'pix' : 'cash');
        if (! $method || ! in_array($availableMethod, $this->availablePaymentMethods, true)) {
            $this->addError('order', 'Forma de pagamento indisponível nesta filial.');

            return;
        }
        $session = $this->currentTabCashSession();
        if (! $this->closingTableId || ! $session || ! $this->selectedBranchId) {
            $this->addError('order', 'Mesa ou caixa não disponível.');

            return;
        }
        try {
            $card = null;
            if ($method === 'card_machine') {
                $input = array_replace($this->cardDetails, ['type' => $this->tablePaymentMethod]);
                if ($error = CardPaymentDetails::validationError($input, $this->cardDetailsMode)) {
                    throw new PdvPaymentException($error);
                }
                $card = CardPaymentDetails::fromInput($input);
            }
            app(TableTerminalChargeService::class)->receiveManual(
                $this->closingTableId, app('current.company')->id, $this->selectedBranchId,
                $amount, $session, auth()->user(), $this->serviceFeeAmount, $this->couvertFeeAmount,
                $method, $card,
                $selections, $this->tablePayerName, $this->tableReceiptToken,
            );
            unset($this->closingTableOrders, $this->openTabs, $this->cartTotalAfterDiscount);
            $this->afterCombinedTablePayment('Pagamento recebido. Saldo restante atualizado.');
        } catch (\Throwable $e) {
            $this->addError('order', $e instanceof PdvPaymentException ? $e->getMessage() : 'Não foi possível receber o pagamento da mesa.');
        }
    }

    private function afterCombinedTablePayment(string $message): void
    {
        $this->resetTableItemReceipt();
        $remaining = \App\Models\Order::withoutGlobalScopes()
            ->where('company_id', app('current.company')->id)
            ->where('branch_id', $this->selectedBranchId)
            ->where('restaurant_table_id', $this->closingTableId)
            ->where('is_open_tab', true)->exists();
        if (! $remaining) {
            $this->closingTableId = null;
            $this->selectedTableId = null;
            $this->step = 'catalog';
            $message = 'Mesa paga e fechada.';
        } else {
            $this->tablePaymentAmount = $this->tablePaymentMode === 'items' ? '0.00' : number_format($this->cartTotalAfterDiscount, 2, '.', '');
        }
        $this->dispatch('pdv-toast', message: $message);
    }

    public function pollCombinedTableCharge(): void
    {
        $company = app('current.company');
        $charge = Payment::query()->whereKey($this->pendingTableChargeId)->where('origin', 'pdv_table')
            ->whereHas('order', fn ($query) => $query->withoutGlobalScopes()->where('company_id', $company->id)
                ->where('branch_id', $this->selectedBranchId))->first();
        if (! $charge || $charge->status === 'pending') {
            return;
        }

        if ($charge->status === 'allocated') {
            $orderIds = \Illuminate\Support\Facades\DB::table('pdv_table_charge_allocations')
                ->where('charge_payment_id', $charge->id)->pluck('order_id');
            foreach (\App\Models\Order::withoutGlobalScopes()->whereIn('id', $orderIds)->get() as $order) {
                $printFiscalNote = (bool) \Illuminate\Support\Facades\DB::table('pdv_table_charge_allocations')
                    ->where('charge_payment_id', $charge->id)->where('order_id', $order->id)->value('issue_fiscal_note');
                $this->dispatchAutoPrintPayload($order, includeReceiptStations: false, printFiscalNote: $printFiscalNote);
            }
            $this->pendingTableChargeId = null;
            unset($this->closingTableOrders, $this->openTabs, $this->cartTotalAfterDiscount);
            $this->afterCombinedTablePayment('Pagamento aprovado na maquininha. Saldo restante atualizado.');
        } elseif ($charge->status === 'failed') {
            $this->pendingTableChargeId = null;
            $this->tableReceiptToken = (string) \Illuminate\Support\Str::uuid();
            $this->addError('order', 'Cobrança recusada. Confira a maquininha antes de tentar novamente.');
        } else {
            $this->addError('order', 'Cobrança exige conciliação. Confira o valor na maquininha.');
        }
        unset($this->closingTableOrders, $this->openTabs);
    }

    /**
     * Some só o cartão "Comanda N fechada" (timer de 6s ou botão fechar). Não mexe em mesa/comanda
     * selecionada nem no pagamento em andamento: o caixa pode já ter aberto outra comanda enquanto
     * o cartão estava na tela, e resetTerminal() derrubava essa comanda de volta pra seleção de mesas.
     * $orderId evita que o timer de um cartão antigo feche o cartão de uma comanda fechada depois.
     */
    public function dismissClosedTabResult(?int $orderId = null): void
    {
        if ($orderId !== null && $orderId !== $this->lastOrderId) {
            return;
        }

        $this->lastOrderNumber = null;
        $this->lastOrderTotal = null;
        $this->lastOrderId = null;
        $this->changeAmount = 0.0;
    }

    public function resetTerminal(): void
    {
        $this->customerQuery = '';
        $this->customerName = '';
        $this->customerId = null;
        $this->customerFound = false;
        $this->customerResults = [];
        $this->lastOrderNumber = null;
        $this->lastOrderTotal = null;
        $this->lastOrderId = null;
        $this->lastOrderWasKiosk = false;
        $this->changeAmount = 0.0;
        $this->notes = '';
        $this->step = 'catalog';
        $this->showSessionHistory = false;
        $this->selectedTableId = null;
        $this->openTabOrderId = null;
        $this->closingTabOrderId = null;
        $this->closingTableId = null;
        $this->tabCustomerName = '';
        $this->openingNewTabForTable = false;
        $this->resetPaymentState();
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
        $this->refreshTabItemQuote();

        return view('livewire.admin.pdv.tab-terminal')
            ->layout('layouts.app.pdv', ['title' => 'Mesas e comandas']);
    }

    /** Canal do preço (M-Card-2): ver App\Livewire\Concerns\AppliesChannelPricing. */
    protected function priceChannel(): string
    {
        return 'pdv';
    }
}
