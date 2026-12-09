<?php

namespace App\Livewire\Admin\Pdv;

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
use App\Models\PdvAuditLog;
use App\Models\Product;
use App\Models\User;
use App\Services\Company\UserCreationService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Mesa/comanda. Venda direta/balcão fica em {@see Terminal}. */
class TabTerminal extends Component
{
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

    // ── Estado da interface ──────────────────────────────────────────────────
    public string $step = 'catalog'; // catalog | payment | pix

    public bool $showSessionHistory = false;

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
        $this->canUseFiscalNotes = $company->canUseFiscalNotes();

        $this->selectedBranchId = $this->resolveInitialBranch($company, $user)?->id;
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
        $this->openTabOrderId = null;
        $this->selectedTableId = null;
        $this->tabCustomerName = '';
        $this->openingNewTabForTable = false;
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
    public function addProduct(int $productId): void
    {
        if (! $this->selectedBranchId) {
            return;
        }

        $product = Product::withoutGlobalScopes()
            ->whereHas('branches', fn ($q) => $q
                ->where('branches.id', $this->selectedBranchId)
                ->where('branch_product.available', true)
            )
            ->where('active', true)
            ->where('available_in_pdv', true)
            ->find($productId);

        if (! $product || ! $this->checkStockBeforeAdd($productId, $product->name)) {
            return;
        }

        $this->sendProductToComanda($product);

        if ($this->getErrorBag()->isEmpty()) {
            $this->dispatch('product-added-to-cart', name: $product->name);
        }
    }

    public function addProductWithOptions(int $productId, array $optionSelections): void
    {
        if (! $this->selectedBranchId) {
            return;
        }

        $product = Product::withoutGlobalScopes()
            ->with('optionGroups')
            ->whereHas('branches', fn ($q) => $q
                ->where('branches.id', $this->selectedBranchId)
                ->where('branch_product.available', true)
            )
            ->where('active', true)
            ->where('available_in_pdv', true)
            ->find($productId);

        if (! $product || ! $this->checkStockBeforeAdd($productId, $product->name)) {
            return;
        }

        $this->sendProductToComanda($product, $optionSelections);

        if ($this->getErrorBag()->isEmpty()) {
            $this->dispatch('product-added-to-cart', name: $product->name);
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
            : [0, ...\App\Models\Branch::where('company_id', $company->id)->pluck('id')->all()];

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
        $this->closingTabOrderId = null;
        $this->closingTableId = null;
        $this->step = 'catalog';
        $this->resetPaymentState();
    }

    /** Confirma o fechamento da comanda em pagamento — wrapper público pro closeTab() privado de HasOpenTabs. */
    public function confirmCloseTab(?string $cashReceived = null): void
    {
        $this->syncCashReceivedFromClient($cashReceived);
        $this->closeTab();
    }

    /** Confirma o pagamento combinado de todas as comandas da mesa — wrapper público pro closeTableTabs() privado de HasOpenTabs. */
    public function confirmCloseTableTabs(?string $cashReceived = null): void
    {
        $this->syncCashReceivedFromClient($cashReceived);
        $this->closeTableTabs();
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

        return view('livewire.admin.pdv.tab-terminal')
            ->layout('layouts.app.pdv', ['title' => 'Mesas e comandas']);
    }
}
