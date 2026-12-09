<?php

namespace App\Livewire\Admin\Pdv\Concerns;

use App\Enums\OrderChannel;
use App\Events\NewOrderPlaced;
use App\Events\OrderStatusUpdated;
use App\Events\TabOrderSentToProduction;
use App\Exceptions\PdvPaymentException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\RestaurantTable;
use App\Services\Kiosk\KioskPaidHandler;
use App\Services\Order\OrderService;
use App\Services\Payment\PaymentOrchestrator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;

trait HasOpenTabs
{
    use HasAutoPrint;
    use HasCheckoutFiscalNote;
    use HasPaymentSettlement;

    public function updatedOrderMode(): void
    {
        if ($this->isWaiter) {
            $this->orderMode = 'mesa';
        }

        // Carrinho não é limpo aqui: trocar de modo é navegação, não deve derrubar
        // itens que o operador já selecionou — só some com remoção explícita ou
        // ao finalizar (adicionar à comanda / concluir pedido).
        $this->selectedTableId = null;
        $this->openTabOrderId = null;
        $this->viewingTabItemsOrderId = null;
        $this->tabCustomerName = '';
        $this->openingNewTabForTable = false;
    }

    public function selectOpenTab(int $orderId): void
    {
        if (! $this->findOpenTab($orderId)) {
            $this->addError('order', 'Comanda não encontrada ou já fechada.');
            unset($this->openTabs);

            return;
        }

        $this->openTabOrderId = $orderId;
    }

    public function toggleTabItems(int $orderId): void
    {
        if ($this->viewingTabItemsOrderId === $orderId) {
            $this->viewingTabItemsOrderId = null;

            return;
        }

        $this->viewingTabItemsOrderId = $this->findOpenTab($orderId)?->id;
    }

    public function deselectOpenTab(): void
    {
        $this->openTabOrderId = null;
        $this->selectedTableId = null;
        $this->tabCustomerName = '';
        $this->openingNewTabForTable = false;
    }

    /** Cadastro rápido de mesa direto do terminal, sem sair pra tela de configurações da filial. */
    public function registerTable(): void
    {
        abort_unless(! $this->isWaiter, 403);

        $this->resetValidation('newTableNumber');

        if (! $this->selectedBranchId) {
            return;
        }

        $number = (int) $this->newTableNumber;

        if ($number <= 0) {
            $this->addError('newTableNumber', 'Informe um número de mesa válido.');

            return;
        }

        $exists = RestaurantTable::where('branch_id', $this->selectedBranchId)
            ->where('number', $number)
            ->exists();

        if ($exists) {
            $this->addError('newTableNumber', "Mesa {$number} já está cadastrada.");

            return;
        }

        $company = app('current.company');

        $table = RestaurantTable::create([
            'company_id' => $company->id,
            'branch_id' => $this->selectedBranchId,
            'number' => $number,
            'active' => true,
        ]);

        $this->newTableNumber = '';
        $this->selectedTableId = $table->id;
        unset($this->availableTables);
    }

    /**
     * Lança um produto direto na comanda — chamado no clique do catálogo quando o modo é 'mesa'.
     * Sem mesa/comanda aberta ainda, cria a comanda já com esse primeiro item (e mantém selecionada,
     * diferente de openTab(), pra continuar recebendo cliques direto no catálogo).
     */
    public function sendProductToComanda(Product $product, array $optionSelections = []): void
    {
        if (! $this->selectedBranchId) {
            return;
        }

        $this->assertSelectedBranchBelongsToCurrentCompany();

        $availableInBranch = $product->active
            && $product->available_in_pdv
            && $product->branches()
                ->where('branches.id', $this->selectedBranchId)
                ->where('branch_product.available', true)
                ->exists();

        if (! $availableInBranch) {
            $this->addError('order', 'Produto indisponível no PDV desta filial.');

            return;
        }

        try {
            if ($this->openTabOrderId) {
                $order = $this->findOpenTab($this->openTabOrderId);

                if (! $order) {
                    $this->addError('order', 'Comanda não encontrada ou já fechada.');

                    return;
                }

                app(OrderService::class)->addOrIncrementItem($order, $product, $optionSelections);
            } else {
                $table = $this->availableTables->firstWhere('id', $this->selectedTableId);

                if (! $table) {
                    $this->addError('selectedTableId', 'Selecione uma mesa disponível.');

                    return;
                }

                $company = app('current.company');
                $customerId = $this->resolveCustomerId($company);

                // Envolve createOrder + update da mesa numa única transação para o
                // SyncOrderSuppliesJob nunca ler a comanda pela metade (§5.4 do plano).
                $order = DB::transaction(function () use ($customerId, $product, $optionSelections, $table) {
                    $newOrder = app(OrderService::class)->createOrder(
                        customerId: $customerId,
                        branchId: $this->selectedBranchId,
                        cart: [(string) $product->id => ['product_id' => $product->id, 'qty' => 1, 'options' => $optionSelections]],
                        notes: $this->notes,
                        paymentMethod: '',
                        fiscalRecipient: null,
                        orderType: 'pdv',
                        status: 'pending',
                    );

                    $newOrder->update([
                        'pdv_cash_session_id' => $this->cashSessionId,
                        'is_open_tab' => true,
                        'table_label' => $this->buildTabLabel($table, $this->tabCustomerName),
                        'restaurant_table_id' => $table->id,
                    ]);

                    return $newOrder;
                });

                // Preços já sobem sem taxa de serviço/couvert em createOrder() acima — recalcula
                // a partir do item real recém-criado pra aplicar a taxa da filial corretamente.
                app(OrderService::class)->applyManualDiscountToOrder($order, 0.0);

                $this->openTabOrderId = $order->id;

                // Notifica cozinha/bar já na abertura da comanda — mesmo canal usado pro PDV
                // balcão e pro chat.
                NewOrderPlaced::dispatch($order->load('customer'));

                $this->audit('tab_opened', [
                    'order_id' => $order->id,
                    'amount' => (float) $order->total,
                    'reason' => $order->table_label,
                ]);
            }
        } catch (\Throwable $e) {
            $this->addError('stock', $e->getMessage());

            return;
        }

        unset($this->openTabs);
        unset($this->availableTables);
    }

    /**
     * Envia a comanda pra produção — dispara a impressão da comanda (filtrada por
     * categoria do item) só nas estações cozinha/bar que a filial tem ativas e que
     * realmente têm item pertencente àquela estação nesse pedido. Nunca vai pra
     * 'geral' (esse é o cupom de cliente/balcão, com preço e status de pagamento —
     * não faz sentido pra comanda de mesa ainda aberta) nem pra 'entrega' — não
     * faz sentido pra pedido de mesa.
     * Disponível pro garçom: é o passo dele, não do caixa — não fecha nem cobra a
     * comanda, só avisa a produção. Pode ser chamado de novo se entrar item depois
     * (reimprime o pedido inteiro daquela estação; não há rastreio de "já enviado"
     * por item).
     */
    public function finalizeOrder(): void
    {
        if (! $this->openTabOrderId) {
            return;
        }

        $order = $this->findOpenTab($this->openTabOrderId);

        if (! $order) {
            $this->addError('order', 'Comanda não encontrada ou já fechada.');

            return;
        }

        if (! OrderItem::where('order_id', $order->id)->exists()) {
            return;
        }

        // Registra envio à produção para decisão de devolução de insumos em eventual cancelamento (§6.6).
        if ($order->production_sent_at === null) {
            $order->update(['production_sent_at' => now()]);
        }

        $stations = $order->branch->printers()
            ->where('active', true)
            ->whereIn('station', ['cozinha', 'bar'])
            ->get(['station'])
            ->pluck('station')
            ->filter(fn (string $station) => $order->hasItemsForStation($station))
            ->values();

        // Broadcast em vez de dispatch local: quem clica "Finalizar Pedido" pode ser o
        // garçom no celular, sem QZ Tray nenhum. Quem tem que imprimir é a tela de PDV
        // que estiver com a impressora de verdade pareada — não necessariamente esta.
        if ($stations->isNotEmpty()) {
            Log::channel('orders')->info('[auto-print] Finalizar Pedido: disparando TabOrderSentToProduction', [
                'order_id' => $order->id,
                'branch_id' => $order->branch_id,
                'stations' => $stations->all(),
            ]);

            TabOrderSentToProduction::dispatch($order, $stations->all());
        } else {
            Log::channel('orders')->info('[auto-print] Finalizar Pedido: nenhuma impressora ativa na filial, não broadcasta', [
                'order_id' => $order->id,
                'branch_id' => $order->branch_id,
            ]);
        }

        $this->dispatch('pdv-toast', message: "Pedido de {$order->table_label} enviado pra produção.");

        $this->audit('tab_order_finalized', [
            'order_id' => $order->id,
            'reason' => $order->table_label,
        ]);

        // Comanda continua aberta (só foi enviada pra produção, não fechada/paga) — volta
        // pra seleção de mesas/comandas em vez de travar o operador na comanda atual, mesmo
        // comportamento de "voltar pra próxima" já usado em closeTab().
        $this->openTabOrderId = null;
        $this->selectedTableId = null;
        $this->tabCustomerName = '';
        $this->openingNewTabForTable = false;
    }

    /** Remove um item já lançado da comanda ativa. Disponível para garçom e caixa. */
    public function removeTabItem(int $orderItemId): void
    {
        $order = $this->findOpenTab($this->openTabOrderId);

        if (! $order) {
            $this->addError('order', 'Comanda não encontrada ou já fechada.');

            return;
        }

        $item = OrderItem::where('order_id', $order->id)->find($orderItemId);

        if (! $item) {
            return;
        }

        try {
            app(OrderService::class)->removeItemFromOrder($order, $item);
        } catch (\Throwable $e) {
            $this->addError('order', $e->getMessage());

            return;
        }

        $this->audit('tab_item_removed', [
            'order_id' => $order->id,
            'reason' => $item->product_name,
        ]);

        unset($this->openTabs);
    }

    /** Ajusta a quantidade de um item já lançado na comanda ativa. Disponível para garçom e caixa. */
    public function updateTabItemQuantity(int $orderItemId, int $quantity): void
    {
        $order = $this->findOpenTab($this->openTabOrderId);

        if (! $order) {
            $this->addError('order', 'Comanda não encontrada ou já fechada.');

            return;
        }

        $item = OrderItem::where('order_id', $order->id)->find($orderItemId);

        if (! $item) {
            return;
        }

        try {
            app(OrderService::class)->updateOrderItemQuantity($order, $item, $quantity);
        } catch (\Throwable $e) {
            $this->addError('order', $e->getMessage());

            return;
        }

        unset($this->openTabs);
    }

    public function proceedToCloseTab(int $orderId): void
    {
        abort_unless(! $this->isWaiter, 403);

        // Comanda aberta ou pedido do totem aguardando no caixa: os dois fecham pela mesma tela de pagamento.
        if (! $this->findClosableOrder($orderId)) {
            $this->addError('order', 'Comanda ou pedido do totem não encontrado, ou já recebido.');
            unset($this->openTabs, $this->kioskCounterOrders);

            return;
        }

        $this->closingTabOrderId = $orderId;
        $this->step = 'payment';
        $this->resetPaymentState();

        // Cliente do fechamento anterior não pode ir junto: gravaria o cliente (e o CPF da nota) errado.
        $this->customerId = null;
        $this->customerName = '';
        $this->customerQuery = '';
        $this->customerFound = false;
        $this->customerResults = [];

        $this->prefillKioskFiscalDocument($this->findClosableOrder($orderId));
    }

    /** CPF que o cliente informou no totem já vem no campo da nota, pra não ser apagado nem redigitado. */
    private function prefillKioskFiscalDocument(?Order $order): void
    {
        if ($order?->channel !== OrderChannel::Totem->value || ! $this->issueFiscalNote) {
            return;
        }

        $digits = \App\Services\Fiscal\FiscalRecipient::normalizeDocument((string) ($order->fiscal_recipient['document'] ?? ''));

        if (\App\Services\Fiscal\FiscalRecipient::isValidDocument($digits)) {
            $this->fiscalDocument = $digits;
            $this->loadFiscalBuyer($digits);
        }
    }

    /**
     * Pega todas as comandas abertas de uma mesa pra pagar/dividir tudo junto num modal só.
     * Já entra com o split pré-preenchido, uma parte por comanda no valor dos itens dela — a
     * taxa de serviço/couvert (única por mesa, calculada uma vez sobre o subtotal combinado)
     * entra inteira na primeira parte, não em cada comanda. O operador só ajusta o método (ou
     * o valor, se quiser combinar diferente) antes de confirmar.
     */
    public function proceedToCloseTableTabs(int $tableId): void
    {
        abort_unless(! $this->isWaiter, 403);

        $this->closingTableId = $tableId;
        $this->step = 'payment';
        $this->resetPaymentState();

        $tableFees = $this->serviceFeeAmount + $this->couvertFeeAmount;

        if (! $this->canSplitPayment) {
            return;
        }

        $methods = $this->availablePaymentMethods;
        $nonCash = in_array('credit_card', $methods, true) ? 'credit_card' : 'pix';

        $this->isSplitPayment = true;
        $this->splitPayments = $this->closingTableOrders->values()->map(function (Order $order, int $index) use ($tableFees, $methods, $nonCash) {
            $amount = number_format((float) $order->subtotal + ($index === 0 ? $tableFees : 0.0), 2, '.', '');
            $method = $index === 0 && in_array('cash', $methods, true) ? 'cash' : $nonCash;

            return $this->newSplitPart($method, $amount, $method === 'cash' ? $amount : '');
        })->all();
    }

    private function closeTab(): void
    {
        abort_unless(! $this->isWaiter, 403);

        if ($error = $this->paymentAvailabilityError()) {
            $this->addError('order', $error);

            return;
        }

        if ($error = $this->cardPaymentsError()) {
            $this->addError('order', $error);

            return;
        }

        $order = $this->findClosableOrder($this->closingTabOrderId);

        if (! $order) {
            $this->addError('order', 'Comanda ou pedido do totem não encontrado, ou já recebido.');
            $this->closingTabOrderId = null;
            unset($this->kioskCounterOrders);

            return;
        }

        $isKioskOrder = $order->channel === OrderChannel::Totem->value;

        // Totem: preço fixo vindo do servidor, sem desconto manual, taxa de serviço ou "consumo de funcionário".
        if ($isKioskOrder && ($this->paymentMethod === 'staff' || in_array('staff', array_column($this->splitPayments, 'method'), true))) {
            $this->addError('order', 'Pedido do totem não aceita esta forma de pagamento.');

            return;
        }

        if ($this->isSplitPayment) {
            if ($error = $this->validateSplitPayments()) {
                $this->addError('order', $error);

                return;
            }
        }

        // Cupom do totem restrito a uma forma: quem recebe no caixa precisa respeitar a mesma restrição.
        if ($isKioskOrder && $order->coupon) {
            $received = $this->isSplitPayment ? array_column($this->splitPayments, 'method') : [$this->paymentMethod];

            if (array_filter($received, fn (string $method) => ! $order->coupon->allowsReceivedMethod($method)) !== []) {
                $this->addError('order', 'O cupom deste pedido vale só no '.$order->coupon->paymentMethodLabel().'.');

                return;
            }
        }

        if ($isKioskOrder) {
            $this->manualDiscountAmount = 0.0;
        } elseif ($error = $this->manualDiscountError(app('current.company'))) {
            $this->addError('order', $error);

            return;
        }

        $isPaidOnCreate = $this->isSplitPayment || in_array($this->paymentMethod, ['cash', 'credit_card', 'pix']);
        $customerId = $this->companyCustomerId();

        // Fora da transação: erro de CPF/CNPJ na nota volta como erro de campo, não como
        // "não foi possível processar o pedido".
        $fiscalRecipient = $this->checkoutFiscalRecipient();

        try {
            DB::transaction(function () use ($order, $isPaidOnCreate, $customerId, $fiscalRecipient, $isKioskOrder) {
                if ($isKioskOrder) {
                    // O recebimento entra no caixa de quem recebeu: a sessão precisa estar aberta agora.
                    $sessionOpen = $this->cashSessionId && \App\Models\PdvCashSession::withoutGlobalScopes()
                        ->whereKey($this->cashSessionId)
                        ->where('company_id', $order->company_id)
                        ->where('branch_id', $order->branch_id)
                        ->where('user_id', auth()->id())
                        ->whereNull('closed_at')
                        ->exists();

                    if (! $sessionOpen) {
                        throw new PdvPaymentException('Abra o seu caixa no PDV para receber pedidos do totem.');
                    }

                    // Dois caixas (ou o admin em Pedidos) podem receber a mesma senha ao mesmo tempo:
                    // trava a linha e confere de novo dentro da transação antes de lançar o pagamento.
                    $locked = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->first();

                    if (! $locked || $locked->status !== 'awaiting_payment' || ! $locked->needsPdvPaymentConfirmation()) {
                        throw new PdvPaymentException('Este pedido do totem já foi recebido ou cancelado.');
                    }

                    // Outra tela pode ter mudado a linha: o objeto usado nos efeitos depois do commit precisa do estado atual.
                    $order->refresh();
                } else {
                    app(OrderService::class)->applyManualDiscountToOrder(
                        $order,
                        $this->manualDiscountAmount,
                        $this->serviceFeeWaived,
                        $this->couvertFeeWaived,
                    );
                }

                $order->update([
                    'payment_method' => $this->effectivePaymentMethod(),
                    'status' => $isPaidOnCreate ? 'paid' : 'awaiting_payment',
                    'is_open_tab' => false,
                    ...($isKioskOrder ? [] : ['notes' => $this->notes]),
                    // Reatribui à sessão de quem está fechando/recebendo agora — a comanda pode ter
                    // sido aberta sem sessão (garçom) ou por outro operador; sem isso o dinheiro
                    // recebido não entra na conferência de caixa de quem realmente fechou.
                    'pdv_cash_session_id' => $this->cashSessionId,
                    // Comanda geralmente abre sem cliente vinculado (guest); se o mesário identificar
                    // o cliente só agora no fechamento, precisa gravar — senão a busca/seleção feita
                    // na tela de pagamento é descartada e o pedido fica com "Cliente Balcão".
                    ...($customerId ? ['customer_id' => $customerId] : []),
                    ...($fiscalRecipient !== null ? ['fiscal_recipient' => $fiscalRecipient, 'fiscal_document_preference' => $this->checkoutFiscalPreference()] : []),
                    ...$this->checkoutFiscalAutoAttributes($isPaidOnCreate ? 'paid' : 'awaiting_payment'),
                ]);

                if ($isPaidOnCreate) {
                    $this->settleOrderPayment($order);
                }

                $this->audit($isKioskOrder ? 'kiosk_order_received' : 'tab_closed', [
                    'order_id' => $order->id,
                    'amount' => (float) $order->total,
                    'metadata' => ['payment_method' => $this->effectivePaymentMethod()],
                ]);
            });
        } catch (\Throwable $e) {
            $this->reportPaymentFailure($e);

            return;
        }

        // Fora da transação: fechar comanda com status 'paid' não passa por createOrder()
        // nem por nenhuma outra transição — sem isso os listeners de status (WhatsApp, e-mail)
        // nunca disparam pra pedidos pagos aqui (ver OrderService::createOrder()).
        // Efeitos isolados: a comanda já está paga, falha aqui não pode virar "erro" na tela.
        if ($isPaidOnCreate) {
            $this->afterCommit('order_status_updated', $order, fn () => OrderStatusUpdated::dispatch($order));
            // Totem: o recebimento no caixa é o que libera cozinha, impressão e senha (uma vez só).
            if ($isKioskOrder) {
                $this->afterCommit('kiosk_release', $order, fn () => app(KioskPaidHandler::class)->handle($order->fresh()));
            }
            $printFiscalNote = $this->issueFiscalNoteIfRequested($order);
            $this->afterCommit('auto_print', $order, fn () => $this->dispatchAutoPrintPayload($order, includeReceiptStations: false, printFiscalNote: $printFiscalNote));
        }

        unset($this->kioskCounterOrders);
        $this->lastOrderTotal = (float) $order->total;

        $this->lastOrderNumber = $order->order_number;
        $this->lastOrderId = $order->id;
        $this->lastOrderWasKiosk = $isKioskOrder;
        $this->openTabOrderId = null;
        $this->closingTabOrderId = null;
        // Mesmo comportamento do Terminal (caixa livre): não trava numa tela de
        // sucesso — volta direto pra seleção de comandas (mesaNotCommitted volta a
        // true) e o card flutuante do header mostra o resultado por cima, sem
        // bloquear o operador de já abrir a próxima mesa.
        $this->selectedTableId = null;
        $this->step = 'catalog';
    }

    /**
     * Fecha e paga TODAS as comandas abertas de uma mesa de uma vez, num único pagamento
     * (dividido ou não). Cada comanda continua sendo um Order separado — o que muda é só
     * o momento da cobrança. As partes do pagamento (a soma bate com o total combinado)
     * são consumidas em sequência, uma comanda de cada vez, até cobrir o total de cada uma
     * (como um caixa contando dinheiro): evita fragmentar toda comanda em pedacinho de cada
     * método. Taxa de serviço/couvert é única por mesa (calculada uma vez sobre o subtotal
     * combinado, não somada comanda por comanda) e entra inteira na primeira comanda do grupo;
     * as demais ficam só com o próprio subtotal. Isenção de taxa (mesmos toggles do fechamento
     * individual) se aplica à mesa toda. Não mexe em desconto manual — isso continua sendo
     * feito comanda por comanda, antes de agrupar.
     */
    private function closeTableTabs(): void
    {
        abort_unless(! $this->isWaiter, 403);

        if ($error = $this->paymentAvailabilityError()) {
            $this->addError('order', $error);

            return;
        }

        if ($error = $this->cardPaymentsError()) {
            $this->addError('order', $error);

            return;
        }

        $orders = $this->closingTableOrders;

        if ($orders->isEmpty()) {
            $this->addError('order', 'Nenhuma comanda aberta encontrada para esta mesa.');
            $this->closingTableId = null;

            return;
        }

        if ($this->isSplitPayment) {
            if ($error = $this->validateSplitPayments()) {
                $this->addError('order', $error);

                return;
            }
        }

        // Dinheiro único (sem split) não pode ser menor que o total combinado da mesa — mesma regra
        // do fechamento individual, validada antes de abrir a transação.
        $cashReceivedTotal = 0.0;

        if (! $this->isSplitPayment && $this->paymentMethod === 'cash') {
            try {
                $cashReceivedTotal = $this->resolveCashReceived($this->cartTotalAfterDiscount);
            } catch (\App\Exceptions\PdvPaymentException $e) {
                $this->addError('order', $e->getMessage());

                return;
            }
        }

        // Pool de partes em centavos — evita erro de arredondamento de float ao fatiar
        // o pagamento combinado entre N comandas. Pagamento único vira um "split" de 1
        // parte só, reaproveitando o mesmo mecanismo de distribuição.
        $pool = $this->isSplitPayment
            ? array_map(fn ($part) => [
                'method' => $part['method'],
                'cents' => (int) round($part['amount'] * 100),
                'cash_received_cents' => array_key_exists('cash_received', $part) ? (int) round($part['cash_received'] * 100) : null,
                'card' => $part['card'] ?? null,
            ], $this->buildSplitPartsForOrchestrator())
            : [[
                'method' => $this->paymentMethod,
                'cents' => (int) round($this->cartTotalAfterDiscount * 100),
                'cash_received_cents' => $this->paymentMethod === 'cash'
                    ? (int) round($cashReceivedTotal * 100)
                    : null,
                'card' => $this->cardPartPayload($this->paymentMethod, $this->cardDetails),
            ]];

        // Capturado antes do loop: taxa única da mesa (subtotal combinado, taxa calculada uma
        // vez), pra não recalcular em cima de totais já mutados comanda a comanda no meio dele.
        $tableServiceFee = $this->serviceFeeAmount;
        $tableCouvertFee = $this->couvertFeeAmount;

        $closedOrders = [];
        $totalChangeCents = 0;
        $customerId = $this->companyCustomerId();
        $fiscalRecipient = $this->checkoutFiscalRecipient();

        try {
            DB::transaction(function () use (&$closedOrders, &$totalChangeCents, &$pool, $orders, $tableServiceFee, $tableCouvertFee, $customerId, $fiscalRecipient) {
                $lastMethod = $pool[0]['method'];

                foreach ($orders as $orderIndex => $order) {
                    $order = app(OrderService::class)->applyGroupFeesToOrder(
                        $order,
                        $orderIndex === 0 ? $tableServiceFee : 0.0,
                        $orderIndex === 0 ? $tableCouvertFee : 0.0,
                    );

                    $orderCents = (int) round((float) $order->total * 100);
                    $orderParts = [];

                    while ($orderCents > 0) {
                        if ($pool === []) {
                            // Defesa contra resíduo de 1 centavo por arredondamento de float —
                            // não deveria acontecer (validateSplitPayments já garante soma bater),
                            // mas evita RuntimeException no processSplit por diferença ínfima.
                            $orderParts[] = ['method' => $lastMethod, 'amount' => $orderCents / 100];
                            $orderCents = 0;

                            break;
                        }

                        $take = min($pool[0]['cents'], $orderCents);
                        $piece = ['method' => $pool[0]['method'], 'amount' => $take / 100];
                        $lastMethod = $pool[0]['method'];

                        if ($pool[0]['card'] !== null) {
                            // Cada fatia de um cartão vira um Payment com os mesmos dados (mesmo NSU).
                            $piece['card'] = $pool[0]['card'];
                        }

                        if ($pool[0]['method'] === 'cash') {
                            // Só a fatia que esgota a parte cash do pool carrega o "recebido" de
                            // verdade — troco só existe uma vez, no fim do dinheiro do pool.
                            $isLastCashSlice = $take === $pool[0]['cents'];
                            $piece['cash_received'] = $isLastCashSlice
                                ? ($pool[0]['cash_received_cents'] ?? $pool[0]['cents']) / 100
                                : $take / 100;
                        }

                        $orderParts[] = $piece;

                        $pool[0]['cents'] -= $take;
                        if ($pool[0]['cash_received_cents'] !== null) {
                            $pool[0]['cash_received_cents'] -= $take;
                        }
                        $orderCents -= $take;

                        if ($pool[0]['cents'] <= 0) {
                            array_shift($pool);
                        }
                    }

                    if ($this->fillSplitCash($order, $orderParts)) {
                        $totalChangeCents += (int) round($order->cash_change * 100);
                    }

                    $order->update([
                        'payment_method' => $this->effectivePaymentMethod(),
                        'status' => 'paid',
                        'is_open_tab' => false,
                        'pdv_cash_session_id' => $this->cashSessionId,
                        ...($customerId ? ['customer_id' => $customerId] : []),
                        ...($fiscalRecipient !== null ? ['fiscal_recipient' => $fiscalRecipient, 'fiscal_document_preference' => $this->checkoutFiscalPreference()] : []),
                        ...$this->checkoutFiscalAutoAttributes('paid'),
                    ]);

                    app(PaymentOrchestrator::class)->processSplit($order, $orderParts);

                    $closedOrders[] = $order;
                }

                foreach ($closedOrders as $order) {
                    $this->audit('tab_closed', [
                        'order_id' => $order->id,
                        'amount' => (float) $order->total,
                        'metadata' => ['payment_method' => $this->effectivePaymentMethod(), 'table_group' => true],
                    ]);
                }
            });
        } catch (\Throwable $e) {
            $this->reportPaymentFailure($e);

            return;
        }

        foreach ($closedOrders as $order) {
            $this->afterCommit('order_status_updated', $order, fn () => OrderStatusUpdated::dispatch($order));
            $printFiscalNote = $this->issueFiscalNoteIfRequested($order);
            $this->afterCommit('auto_print', $order, fn () => $this->dispatchAutoPrintPayload($order, includeReceiptStations: false, printFiscalNote: $printFiscalNote));
        }

        $this->changeAmount = $totalChangeCents / 100;
        $this->lastOrderTotal = (float) collect($closedOrders)->sum('total');
        $this->lastOrderNumber = $closedOrders[0]->order_number;
        $this->lastOrderId = $closedOrders[0]->id;

        $this->dispatch('pdv-toast', message: count($closedOrders).' comanda(s) da mesa fechada(s) e pagas.');

        $this->openTabOrderId = null;
        $this->closingTableId = null;
        $this->selectedTableId = null;
        $this->step = 'catalog';
    }

    /**
     * Rótulo da comanda: com nome informado, "Mesa N · Nome"; sem nome, mesa livre vira só
     * "Mesa N" e mesa que já tem comanda(s) aberta(s) ganha sufixo sequencial "Mesa N (2)" —
     * evita dois cards idênticos quando mais de uma comanda abre na mesma mesa.
     */
    private function buildTabLabel(RestaurantTable $table, string $customerName): string
    {
        $name = trim($customerName);

        if ($name !== '') {
            return "Mesa {$table->number} · {$name}";
        }

        $openCount = Order::withoutGlobalScopes()
            ->where('restaurant_table_id', $table->id)
            ->where('is_open_tab', true)
            ->count();

        return $openCount > 0 ? "Mesa {$table->number} (".($openCount + 1).')' : "Mesa {$table->number}";
    }

    /**
     * Comandas abertas da empresa atual na filial selecionada. Ids de comanda/mesa chegam do
     * cliente (wire:click) e Order aqui é lido sem global scope, então toda busca passa por
     * esta query: só por id, um id forjado alcançava comanda de outra empresa ou filial.
     */
    private function openTabsQuery(): Builder
    {
        $company = app()->bound('current.company') ? app('current.company') : null;

        return Order::withoutGlobalScopes()
            ->where('company_id', $company?->id)
            ->where('branch_id', $this->selectedBranchId)
            ->where('is_open_tab', true);
    }

    private function findOpenTab(?int $orderId): ?Order
    {
        if (! $orderId || ! $this->selectedBranchId) {
            return null;
        }

        return $this->openTabsQuery()->find($orderId);
    }

    /**
     * Pedidos do totem da filial que o cliente escolheu pagar no caixa e ainda não foram recebidos.
     * Mesmo recorte de empresa/filial das comandas (o id chega do cliente via wire:click).
     */
    private function kioskCounterOrdersQuery(): Builder
    {
        $company = app()->bound('current.company') ? app('current.company') : null;

        return Order::withoutGlobalScopes()
            ->where('company_id', $company?->id)
            ->where('branch_id', $this->selectedBranchId)
            ->where('channel', OrderChannel::Totem->value)
            ->where('status', 'awaiting_payment')
            ->where('payment_on_delivery', true)
            ->whereNull('kiosk_released_at')
            ->whereDoesntHave('payments', fn ($q) => $q->where('status', '!=', 'failed'));
    }

    /** Alvo do fechamento: comanda aberta ou pedido do totem aguardando no caixa. Garçom nunca recebe. */
    private function findClosableOrder(?int $orderId): ?Order
    {
        if (! $orderId || ! $this->selectedBranchId) {
            return null;
        }

        return $this->findOpenTab($orderId)
            ?? ($this->isWaiter ? null : $this->kioskCounterOrdersQuery()->find($orderId));
    }

    // ── Computed ──────────────────────────────────────────────────────────────

    /** Memoiza a comanda em fechamento — evita 3 finds() repetidos (cartTotal, service fee, couvert). */
    #[Computed]
    public function closingTabOrder(): ?Order
    {
        return $this->findClosableOrder($this->closingTabOrderId);
    }

    /**
     * Fila do totem no caixa: pedidos com a senha em destaque, mais antigos primeiro. Aparece junto das
     * comandas, na mesma tela, e fecha pelo mesmo pagamento. Garçom não vê (não recebe).
     */
    #[Computed]
    public function kioskCounterOrders(): Collection
    {
        if (! $this->selectedBranchId || $this->isWaiter) {
            return collect();
        }

        return $this->kioskCounterOrdersQuery()
            ->oldest()
            ->limit(50)
            ->get(['id', 'order_number', 'pickup_code', 'consumption', 'total', 'channel', 'created_at']);
    }

    /** Todas as comandas abertas da mesa em fechamento em grupo — memoizado (usado nos totais e no closeTableTabs()). */
    #[Computed]
    public function closingTableOrders(): Collection
    {
        if (! $this->closingTableId || ! $this->selectedBranchId) {
            return collect();
        }

        return $this->openTabsQuery()
            ->with('items')
            ->where('restaurant_table_id', $this->closingTableId)
            ->orderBy('id')
            ->get();
    }

    #[Computed]
    public function openTabs(): Collection
    {
        if (! $this->selectedBranchId) {
            return collect();
        }

        // Escopo por filial (não por sessão de caixa): comandas abertas precisam ficar visíveis
        // pra qualquer operador da filial — garçom sem sessão abre, caixa de outra sessão fecha.
        return $this->openTabsQuery()
            ->latest()
            ->get(['id', 'order_number', 'table_label', 'subtotal', 'service_fee', 'couvert_fee', 'manual_discount', 'total', 'restaurant_table_id']);
    }

    #[Computed]
    public function viewingTabItems(): Collection
    {
        $order = $this->findOpenTab($this->viewingTabItemsOrderId);

        return $order ? OrderItem::where('order_id', $order->id)->get() : collect();
    }

    /** Itens da comanda atualmente selecionada — exibidos sem precisar de clique extra. */
    #[Computed]
    public function activeTabItems(): Collection
    {
        $order = $this->findOpenTab($this->openTabOrderId);

        return $order ? OrderItem::where('order_id', $order->id)->get() : collect();
    }

    /** product_id => quantidade total já lançada na comanda ativa, pra marcar no grid do catálogo. */
    #[Computed]
    public function activeTabProductQuantities(): array
    {
        return $this->activeTabItems
            ->groupBy('product_id')
            ->map(fn ($items) => $items->sum('quantity'))
            ->toArray();
    }

    #[Computed]
    public function closingTabItems(): Collection
    {
        $order = $this->closingTabOrder;

        return $order ? OrderItem::where('order_id', $order->id)->get() : collect();
    }

    /**
     * Mesas pré-cadastradas da filial que a empresa optou por usar. Inclui mesa já ocupada por
     * comanda aberta — clicar nela abre uma comanda adicional, independente das existentes (ver
     * {@see buildTabLabel} pra como cada uma fica identificada).
     */
    #[Computed]
    public function availableTables(): Collection
    {
        if (! $this->selectedBranchId) {
            return collect();
        }

        return RestaurantTable::where('branch_id', $this->selectedBranchId)
            ->where('active', true)
            ->orderBy('number')
            ->get();
    }

    /** Filial já tem ao menos uma mesa cadastrada — abrir mesa/comanda exige mesa pré-cadastrada. */
    #[Computed]
    public function branchUsesRegisteredTables(): bool
    {
        if (! $this->selectedBranchId) {
            return false;
        }

        return RestaurantTable::where('branch_id', $this->selectedBranchId)->exists();
    }
}
