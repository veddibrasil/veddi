<?php

namespace App\Livewire\Chat;

use App\Livewire\Chat\Concerns\HasCartManagement;
use App\Livewire\Chat\Concerns\HasCustomerProfile;
use App\Livewire\Chat\Concerns\HasOrderFlow;
use App\Livewire\Chat\Concerns\HasOrderRecovery;
use App\Livewire\Chat\Concerns\HasPaymentFlow;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\Messaging\WhatsAppService;
use App\Services\Order\MenuCache;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

class OrderChat extends Component
{
    use \App\Livewire\Chat\Concerns\HasCartUpsell;
    use \App\Livewire\Concerns\AppliesChannelPricing;
    use \App\Livewire\Concerns\HasFiscalRecipient;
    use HasCartManagement;
    use HasCustomerProfile;
    use HasOrderFlow;
    use HasOrderRecovery;
    use HasPaymentFlow;

    // --- State machine ---
    public string $step = 'IDENTIFY_PHONE';

    #[Locked]
    public bool $checkoutReady = false;

    #[Locked]
    public bool $useSavedProfile = false;

    #[Locked]
    public bool $orderTypeChosen = false;

    #[Locked]
    public ?string $checkoutKey = null;

    #[Locked]
    public ?string $challengeId = null;

    public string $verificationCode = '';

    public bool $rememberDevice = true;

    public bool $rememberDeviceData = true;

    #[Locked]
    public bool $hasDeviceData = false;

    #[Locked]
    public string $deviceDataName = '';

    #[Locked]
    public ?string $trackingLink = null;

    #[Locked]
    public bool $trackingOnly = false;

    #[Locked]
    public ?array $trackingSummary = null;

    // --- Customer data ---
    // Ids que decidem dono e empresa: só o servidor atribui (o client não pode trocar de cliente,
    // pedido ou empresa via payload). Ver HasPaymentFlow::findOwnOrder().
    #[Locked]
    public ?int $customerId = null;

    public string $phone = '';

    public string $name = '';

    public string $email = '';

    public string $address = '';

    public string $number = '';

    public string $complement = '';

    public string $neighborhood = '';

    public string $city = '';

    public string $cep = '';

    // Consentimento (LGPD/Meta) para avisos do pedido por WhatsApp. Nasce desmarcado; só é gravado
    // no cliente desta empresa (customers.whatsapp_opt_in_at) quando o cliente é identificado/criado.
    public bool $whatsappOptIn = false;

    // --- Customer location (for delivery range validation) ---
    public string $customer_latitude = '';

    public string $customer_longitude = '';

    // --- Branch ---
    // Só o servidor escolhe (selectBranch/initialize/retomada de pedido); o placeOrder ainda
    // reconfere empresa, horário e pausa da filial na hora do pedido.
    #[Locked]
    public ?int $selectedBranchId = null;

    // --- Cart: [product_id => ['qty', 'name', 'price']] ---
    public array $cart = [];

    // --- Order ---
    public string $notes = '';

    public string $taxId = '';

    #[Locked]
    public ?int $orderId = null;

    // Gravado só por submitScheduleTime() depois de validar grade/pausa da filial; pedido agendado
    // pula a checagem de "aberta agora" no placeOrder, então o client não pode escrevê-lo.
    #[Locked]
    public ?string $scheduledAt = null;

    public string $scheduleInput = '';

    public string $scheduleDate = '';

    public string $scheduleTime = '';

    public bool $showScheduleForm = false;

    public string $paymentMethod = 'PIX';

    // Cliente paga ao receber: $paymentMethod diz como, e a loja confirma o recebimento, como no PDV.
    #[Locked]
    public bool $paymentOnDelivery = false;

    // Troco do pagamento em dinheiro: vira uma linha nas observações do pedido (placeOrder).
    public bool $needsChange = false;

    public string $cashChange = '';

    public string $orderType = 'delivery'; // 'delivery' | 'pickup'

    #[Locked]
    public float $deliveryFee = 0.0;

    public bool $freeDelivery = false;

    // --- Company ---
    // boot() rebinda current.company a partir dele: adulterado, abriria o chat de outra empresa.
    #[Locked]
    public ?int $companyId = null;

    // --- Session recovery ---
    public ?array $pendingOrderSummary = null;

    // --- Order history ---
    public array $orderHistory = [];

    public ?string $orderHistoryPreviousStep = null;

    // --- Edit profile ---
    public ?string $previousStep = null;

    // --- Payment ---
    public ?string $pixQrCode = null;

    public ?string $pixCopyPaste = null;

    public ?string $paymentId = null;

    public ?string $expiresAt = null;

    // --- Card payment ---
    public string $cardNumber = '';

    public string $cardExpiry = '';

    public string $cardCvv = '';

    public string $cardHolderName = '';

    public string $cardPostalCode = '';

    public string $cardAddressNumber = '';

    #[Locked]
    public array $cardFeeBreakdown = [];

    public ?string $cardError = null;

    public array $customerCards = [];

    public ?int $selectedCardId = null;

    public bool $useNewCard = false;

    // --- Coupon ---
    public string $couponInput = '';

    #[Locked]
    public ?array $appliedCoupon = null; // ['code', 'type', 'discount', 'label']

    #[Locked]
    public float $couponDiscount = 0.0;

    public ?string $couponError = null;

    // --- UI ---
    public array $messages = [];

    public bool $isLoading = false;

    public ?string $lastNotifiedStatus = null;

    public bool $submitting = false;

    public ?string $cartError = null;

    public bool $showEndConfirm = false;

    public bool $showCancelConfirm = false;

    // -------------------------------------------------------------------------
    // Lifecycle
    // -------------------------------------------------------------------------

    public function boot(): void
    {
        if (! $this->companyId) {
            return;
        }

        $bound = $this->currentCompany();

        if (! $bound || $bound->id !== $this->companyId) {
            $company = \App\Models\Company::find($this->companyId);
            if ($company) {
                app()->instance('current.company', $company);
            }
        }
    }

    public function mount(): void
    {
        $this->trackingOnly = request()->routeIs('chat.tracking');
        $slug = request()->route('company');

        if (! $slug) {
            abort(404);
        }

        $company = \App\Models\Company::where('slug', $slug)->first();

        if (! $company) {
            abort(404);
        }

        app()->instance('current.company', $company);
        view()->share('currentCompany', $company);

        $currentCompanyId = $company->id;

        if ($this->trackingOnly) {
            $this->companyId = $currentCompanyId;
            $this->step = 'TRACKING_LINK';
            $orderId = session("chat_tracking.{$currentCompanyId}");
            $order = $orderId ? \App\Models\Order::withoutGlobalScopes()->where('company_id', $currentCompanyId)->find($orderId) : null;
            if ($order && app(\App\Services\Chat\ChatAccess::class)->canAccessOrder($order)) {
                $this->orderId = $order->id;
                $this->selectedBranchId = $order->branch_id;
                $this->step = 'ORDER_TRACKING';
                $this->checkPaymentStatus();
            }

            return;
        }

        if (! $this->companyAcceptsOrders($company)) {
            $this->companyId = $currentCompanyId;
            $this->step = 'UNAVAILABLE';

            return;
        }

        app(\App\Services\Chat\RememberedDevice::class)->restore($currentCompanyId);
        $funnelSessionKey = "chat_funnel_hash.{$currentCompanyId}";
        $this->funnelHash = session($funnelSessionKey) ?: bin2hex(random_bytes(32));
        session([$funnelSessionKey => $this->funnelHash]);
        $savedState = session('chat_state');
        if ($savedState && ($savedState['securityVersion'] ?? null) !== 2) {
            $savedState = array_intersect_key($savedState, array_flip(['companyId', 'cart', 'selectedBranchId']));
            session()->forget('chat_state');
        }
        if ($savedState && ($savedState['companyId'] ?? null) === $currentCompanyId) {
            foreach ($savedState as $key => $value) {
                if ($key !== 'securityVersion' && property_exists($this, $key)) {
                    $this->$key = $value;
                }
            }

            if (! isset($savedState['securityVersion'])) {
                $this->initialize();
            }
            $this->enforceChatAuthorization();
            if ($this->orderId) {
                $this->checkPaymentStatus();
            }
            if ($this->paymentMethod === 'CARD' && ! $this->paysOnDelivery()) {
                $this->recalculateCardFee();
            }
            if (! $this->checkoutReady && in_array($this->step, ['MENU_BROWSE', 'BRANCH_SELECT'], true)) {
                $this->restoreCheckoutProfile();
                $this->saveToSession();
            }

            // UNAVAILABLE também é reavaliado: a loja pode ter voltado a aceitar pedidos.
            if (in_array($this->step, ['CLOSED', 'UNAVAILABLE'], true)) {
                $this->initialize();
            }

            return;
        }
        session()->forget('chat_state');

        $this->companyId = $currentCompanyId;
        $this->checkoutKey = \Illuminate\Support\Str::random(64);
        $this->initialize();
    }

    #[Locked]
    public ?string $funnelHash = null;

    #[Locked]
    public array $repeatWarnings = [];

    #[\Livewire\Attributes\Computed]
    public function repeatableOrder(): ?\App\Models\Order
    {
        if ($this->cart || $this->step !== 'MENU_BROWSE' || ! $this->selectedBranchId) {
            return null;
        }

        return app(\App\Services\Chat\RepeatOrderService::class)->latest($this->companyId, $this->selectedBranchId);
    }

    public function repeatOrder(): void
    {
        if (! $this->repeatableOrder) {
            return;
        }
        $result = app(\App\Services\Chat\RepeatOrderService::class)->cart($this->companyId, $this->selectedBranchId);
        $this->cart = $result['cart'];
        $this->repeatWarnings = $result['warnings'];
        if ($this->cart !== []) {
            $this->step = 'CART_REVIEW';
        }
        $this->saveToSession();
    }

    public function dehydrate(): void
    {
        if (! $this->funnelHash || ! $this->companyId || $this->trackingOnly) {
            return;
        }
        $snapshot = [$this->funnelHash, $this->companyId, $this->selectedBranchId, $this->customerId,
            (int) collect($this->cart)->sum('qty'), (int) round($this->cartTotal * 100),
            str_starts_with($this->step, 'CHECKOUT_') || $this->step === 'CART_REVIEW' || (bool) $this->orderId, $this->orderId];
        $key = 'chat_funnel.'.$this->companyId;
        if (session($key) !== $snapshot) {
            session([$key => $snapshot]);
            \Illuminate\Support\defer(fn () => rescue(fn () => app(\App\Services\Chat\ChatFunnelTracker::class)->record(...$snapshot)));
        }
    }

    public function hydrate(): void
    {
        $this->enforceChatAuthorization();
        if ($this->paymentMethod === 'CARD' && ! $this->paysOnDelivery()) {
            $this->recalculateCardFee();
        }
    }

    private function verifiedCustomer(bool $recent = false): ?\App\Models\Customer
    {
        return $this->companyId ? app(\App\Services\Chat\ChatAccess::class)->customer($this->companyId, $recent) : null;
    }

    private function enforceChatAuthorization(): void
    {
        if ($this->customerId && $this->verifiedCustomer()?->id !== $this->customerId) {
            $accessible = $this->findOwnOrder();
            $this->clearCheckoutIdentity();
            $this->messages = [];
            if ($accessible) {
                $this->step = match (true) {
                    in_array($accessible->status, ['cancelled', 'refunded'], true) => 'ORDER_CANCELLED',
                    ! $accessible->payment_on_delivery && in_array($accessible->status, ['pending', 'awaiting_payment'], true) => strtoupper($accessible->payment_method) === 'CARD' ? 'PAYMENT_CARD_FORM' : 'PAYMENT_PIX',
                    default => 'ORDER_CONFIRMED',
                };
                $this->lastNotifiedStatus = null;
            } else {
                $this->funnelHash = bin2hex(random_bytes(32));
                $this->orderId = null;
                $this->checkoutKey = \Illuminate\Support\Str::random(64);
                $this->reset('trackingLink', 'trackingSummary', 'pixQrCode', 'pixCopyPaste', 'paymentId', 'expiresAt');
                $this->step = 'MENU_BROWSE';
            }
        }
        if (! $this->verifiedCustomer(true)) {
            $this->customerCards = [];
            $this->selectedCardId = null;
        }
        if ($this->orderId && ! $this->findOwnOrder()) {
            $this->funnelHash = bin2hex(random_bytes(32));
            $this->orderId = null;
            // Chave nova: com a antiga, confirmOrder() reencontraria o pedido sem acesso.
            $this->checkoutKey = \Illuminate\Support\Str::random(64);
            $this->reset('pixQrCode', 'pixCopyPaste', 'paymentId', 'expiresAt', 'trackingLink', 'trackingSummary', 'messages');
            $this->step = 'MENU_BROWSE';
        }
    }

    public function redeemTrackingLink(#[\SensitiveParameter] string $token): void
    {
        $order = app(\App\Services\Chat\ChatAccess::class)->redeemOrderLink($this->companyId, $token);
        if (! $order) {
            $this->addError('trackingLink', 'Link inválido ou expirado.');

            return;
        }
        session(["chat_tracking.{$this->companyId}" => $order->id]);
        $this->orderId = $order->id;
        $this->selectedBranchId = $order->branch_id;
        $this->lastNotifiedStatus = null;
        $this->transitionTo('ORDER_TRACKING');
        $this->checkPaymentStatus();
    }

    private function initialize(): void
    {
        $company = $this->currentCompany();
        $companyName = $company?->name ?? config('app.name');
        $companyId = $this->companyId;

        $hasOpenBranch = Cache::remember(
            "open_branches:company:{$companyId}",
            now()->addMinutes(1),
            function () use ($company, $companyId) {
                $now = now(config('app.timezone'));
                $nowTime = $now->format('H:i:s');
                $currentDay = (int) $now->format('w');

                $candidates = Branch::withoutGlobalScopes()
                    ->where('active', true)
                    ->where('company_id', $companyId)
                    ->where(function ($query) use ($currentDay) {
                        $query->whereNull('available_days')
                            ->orWhereJsonContains('available_days', $currentDay);
                    })
                    ->where(function ($query) use ($nowTime) {
                        $query->where(function ($q) use ($nowTime) {
                            $q->whereColumn('opens_at', '<=', 'closes_at')
                                ->where('opens_at', '<=', $nowTime)
                                ->where('closes_at', '>=', $nowTime);
                        })
                            ->orWhere(function ($q) use ($nowTime) {
                                $q->whereColumn('opens_at', '>', 'closes_at')
                                    ->where(function ($sub) use ($nowTime) {
                                        $sub->where('opens_at', '<=', $nowTime)
                                            ->orWhere('closes_at', '>=', $nowTime);
                                    });
                            });
                    })
                    ->with('pauses')
                    ->get();

                return $candidates->contains(fn (Branch $branch) => ! $branch->isPaused($now)
                    && (! $company || $branch->canReceiveChatOrders($company)));
            }
        );

        if (! $hasOpenBranch && (! $company?->schedulingEnabled() || ! Branch::withoutGlobalScopes()->where('company_id', $companyId)->where('active', true)->exists())) {
            $this->addMessage('bot', "Olá! Bem-vindo ao {$companyName}! No momento estamos fora do horário de atendimento. Consulte os horários de cada filial e volte mais tarde. 😊");
            $this->transitionTo('CLOSED');

            return;
        }

        if (! $hasOpenBranch) {
            $this->addMessage('bot', 'Estamos fechados agora, mas você pode montar um pedido agendado para um horário disponível.');
        }
        $this->restoreCheckoutProfile();
        $branches = $this->branches;

        if ($branches->count() === 1) {
            $branch = $branches->first();
            $this->selectedBranchId = $branch->id;
            $this->addMessage('bot', "Olá! Bem-vindo ao {$companyName}! 🛍️ Explore o cardápio e monte seu pedido.");
            $this->transitionTo('MENU_BROWSE');
        } else {
            $this->addMessage('bot', "Olá! Bem-vindo ao {$companyName}! 🏪 Escolha uma filial para ver o cardápio.");
            $this->transitionTo('BRANCH_SELECT');
        }
    }

    private function restoreCheckoutProfile(): void
    {
        $customer = $this->verifiedCustomer();
        if ($this->checkoutReady || ! $customer || ($this->phone !== '' && $this->phone !== $customer->phone)) {
            return;
        }
        $this->phone = $customer->phone;
        $this->fillCustomerData($customer);
        $this->useSavedProfile = true;
        $this->checkoutReady = true;
    }

    #[Computed]
    public function immediateOrderAvailable(): bool
    {
        $branch = Branch::withoutGlobalScopes()->where('company_id', $this->companyId)
            ->where('active', true)->find($this->selectedBranchId);

        return $branch && $this->branchOpenNow($branch);
    }

    #[Computed]
    public function pickupAddress(): ?string
    {
        $branch = $this->branches->firstWhere('id', $this->selectedBranchId);

        return $branch?->displayAddress() ?: null;
    }

    #[Computed]
    public function savedProfileAvailable(): bool
    {
        return config('chat_security.code_channel') === 'email'
            || (config('chat_security.code_channel') === 'whatsapp' && \App\Services\Chat\WhatsAppCodeSender::isEnabled());
    }

    // -------------------------------------------------------------------------
    // Real-time listeners
    // -------------------------------------------------------------------------

    public function getListeners(): array
    {
        // Guests poll through the authorized component; order ids never name public channels.
        return [];
    }

    // -------------------------------------------------------------------------
    // Validation rules per step
    // -------------------------------------------------------------------------

    protected function rules(): array
    {
        return $this->rulesFor($this->step);
    }

    protected function rulesFor(string $step): array
    {
        return match ($step) {
            'IDENTIFY_PHONE' => [
                'phone' => ['required', 'string', 'regex:/^\d{10,11}$/'],
            ],
            'REGISTER_NAME' => [
                'name' => ['required', 'string', 'min:3', 'max:100'],
            ],
            'REGISTER_EMAIL' => ['email' => ['nullable', 'email', 'max:200']],
            'REGISTER_ADDRESS' => [
                'address' => ['required', 'string', 'min:5', 'max:255'],
                'number' => ['required', 'string', 'max:20'],
                'complement' => ['nullable', 'string', 'max:100'],
                'neighborhood' => ['required', 'string', 'max:100'],
                'city' => ['required', 'string', 'max:100'],
                'cep' => ['required', 'regex:/^\d{5}-?\d{3}$/'],
            ],
            'CHECKOUT_DELIVERY_ADDRESS' => [
                'address' => ['required', 'string', 'min:5', 'max:255'],
                'number' => ['required', 'string', 'max:20'],
                'complement' => ['nullable', 'string', 'max:100'],
                'neighborhood' => ['required', 'string', 'max:100'],
                'city' => ['required', 'string', 'max:100'],
                'cep' => ['required', 'regex:/^\d{5}-?\d{3}$/'],
            ],
            'CHECKOUT_NOTES' => [
                'notes' => ['nullable', 'string', 'max:500'],
            ],
            'CHECKOUT_CPF' => [
                'taxId' => ['required', 'string', 'regex:/^\d{3}\.?\d{3}\.?\d{3}-?\d{2}$/'],
            ],
            'EDIT_PROFILE' => [
                'name' => ['required', 'string', 'min:3', 'max:100'],
                'address' => ['required', 'string', 'min:5', 'max:255'],
                'number' => ['required', 'string', 'max:20'],
                'complement' => ['nullable', 'string', 'max:100'],
                'neighborhood' => ['required', 'string', 'max:100'],
                'city' => ['required', 'string', 'max:100'],
                'cep' => ['required', 'regex:/^\d{5}-?\d{3}$/'],
            ],
            default => [],
        };
    }

    protected function messages(): array
    {
        return [
            'phone.required' => 'Informe seu telefone.',
            'phone.regex' => 'Telefone inválido. Informe DDD + número (10 ou 11 dígitos).',
            'name.required' => 'Informe seu nome.',
            'name.min' => 'Nome muito curto.',
            'address.required' => 'Informe o endereço.',
            'number.required' => 'Informe o número.',
            'neighborhood.required' => 'Informe o bairro.',
            'city.required' => 'Informe a cidade.',
            'cep.required' => 'Informe o CEP.',
            'cep.regex' => 'CEP inválido. Use o formato 00000-000.',
            'email.email' => 'E-mail inválido.',
            'email.unique' => 'Esse e-mail já está cadastrado. Use outro.',
            'taxId.required' => 'Informe seu CPF.',
            'taxId.regex' => 'CPF inválido. Use o formato 000.000.000-00.',
        ];
    }

    // -------------------------------------------------------------------------
    // Computed properties
    // -------------------------------------------------------------------------

    public function getCartTotalProperty(): float
    {
        return collect($this->cart)->sum(function ($item) {
            $optionsExtra = 0.0;
            foreach ($item['options'] ?? [] as $group) {
                foreach ($group['selections'] ?? [] as $sel) {
                    $optionsExtra += ($sel['qty'] ?? 0) * ($sel['additional_price'] ?? 0);
                }
            }

            return $item['qty'] * ((float) $item['price'] + $optionsExtra);
        });
    }

    public function getOrderTotalProperty(): float
    {
        if ($this->orderId && ($order = $this->findOwnOrder())) {
            return (float) $order->total;
        }
        $deliveryFeeAfterCoupon = ($this->appliedCoupon && $this->appliedCoupon['type'] === 'free_delivery')
            ? 0.0
            : $this->deliveryFee;

        return max(0, $this->getCartTotalProperty() + $deliveryFeeAfterCoupon - $this->couponDiscount);
    }

    public function getCartCountProperty(): int
    {
        return collect($this->cart)->sum(fn ($item) => $item['qty']);
    }

    /** A empresa notifica por WhatsApp de fato: só então o chat pede o consentimento do cliente. */
    #[Computed]
    public function whatsappAvailable(): bool
    {
        $company = $this->currentCompany();

        return config('whatsapp.chat_opt_in_enabled') && $company !== null && app(WhatsAppService::class)->isActiveFor($company);
    }

    #[Computed]
    public function availableTimeSlots(): array
    {
        if (! $this->selectedBranchId || ! $this->scheduleDate) {
            return [];
        }

        $branch = Branch::find($this->selectedBranchId);
        if (! $branch || ! $branch->opens_at || ! $branch->closes_at) {
            return [];
        }

        try {
            $date = \Carbon\Carbon::createFromFormat('Y-m-d', $this->scheduleDate, config('app.timezone'));
        } catch (\Exception) {
            return [];
        }

        $company = $this->currentCompany();
        $minMinutes = $company?->schedule_min_advance_minutes ?? 60;

        return $branch->scheduleTimeSlotsForDate($date, $minMinutes);
    }

    public function getSupportWhatsAppUrlProperty(): ?string
    {
        if (! $this->selectedBranchId) {
            return null;
        }

        $branch = $this->branches->firstWhere('id', $this->selectedBranchId);
        $phone = $branch?->phone ?? null;

        if (! $phone) {
            return null;
        }

        $digits = preg_replace('/\D/', '', $phone);

        if (strlen($digits) === 10 || strlen($digits) === 11) {
            $digits = '55'.$digits;
        }

        return 'https://wa.me/'.$digits;
    }

    public function getBranchesProperty()
    {
        $companyId = $this->companyId;

        $branches = Cache::remember("branches:company:{$companyId}", now()->addMinutes(10), fn () => Branch::withoutGlobalScopes()
            ->where('active', true)
            ->where('company_id', $companyId)
            ->with('deliverySetting')
            ->orderBy('name')
            ->get()
        );

        $company = $this->currentCompany();

        return $company?->requiresCompleteBranch()
            ? $branches->filter(fn (Branch $branch) => $branch->canReceiveChatOrders($company))->values()
            : $branches;
    }

    public function getMenuProperty()
    {
        $companyId = $this->companyId;
        $branchId = $this->selectedBranchId;

        // Invalidado por MenuCache em toda escrita de estoque/catálogo; o TTL é só a rede de segurança.
        return Cache::remember(MenuCache::menuKey((int) $branchId, (int) $companyId), now()->addMinutes(MenuCache::MENU_TTL_MINUTES), function () use ($companyId, $branchId) {
            return ProductCategory::withoutGlobalScopes()
                ->where('active', true)
                ->where('company_id', $companyId)
                ->orderBy('sort_order')
                ->with(['products' => function ($q) use ($branchId) {
                    $q->join('branch_product as bp', function ($join) use ($branchId) {
                        $join->on('bp.product_id', '=', 'products.id')
                            ->where('bp.branch_id', $branchId);
                    })
                        ->where('products.active', true)
                        ->where('products.available_in_delivery', true)
                        ->select('products.*', 'bp.track_stock', 'bp.quantity')
                        ->selectRaw('(bp.available AND bp.system_paused_at IS NULL) AS available')
                        ->orderBy('products.sort_order')
                        ->with([
                            'optionGroups.options' => fn ($q) => $q->where('active', true),
                            'optionGroups.inactiveOptions',
                        ]);
                }])
                ->get();
        });
    }

    // -------------------------------------------------------------------------
    // Component helpers
    // -------------------------------------------------------------------------

    public function endChat(): void
    {
        $this->resetState();
        $this->initialize();
    }

    public function buildProductDataForSidebar(Product $product): ?array
    {
        if ($product->optionGroups->isEmpty()) {
            return null;
        }

        $existingSels = [];
        foreach ($this->cart[$product->id]['options'] ?? [] as $gId => $gData) {
            foreach ($gData['selections'] ?? [] as $oId => $sel) {
                $existingSels[(int) $gId][(int) $oId] = (int) ($sel['qty'] ?? 0);
            }
        }

        $allFixed = $product->optionGroups->every(fn ($g) => $g->fixed);

        return [
            'id' => $product->id,
            'name' => $product->name,
            'price' => (float) $product->effective_price,
            'allFixed' => $allFixed,
            'lastChoice' => $allFixed ? null : $this->lastCartChoiceSummary($product->id),
            'groups' => $product->optionGroups->values()->map(function ($g, $gi) use ($product, $existingSels) {
                $isVariantPriceGroup = $product->is_variant && $gi === 0;
                $resolvePrice = fn ($o) => ($isVariantPriceGroup || ! $g->fixed) ? (float) $o->additional_price : 0.0;

                return [
                    'id' => $g->id,
                    'name' => $g->name,
                    'image_url' => $g->image_url,
                    'total_qty' => $g->total_qty,
                    'min_qty' => $g->min_qty,
                    'fixed' => (bool) $g->fixed,
                    'allow_skip' => (bool) $g->allow_skip,
                    'options' => [
                        ...$g->options->map(fn ($o) => [
                            'id' => $o->id,
                            'name' => $o->name,
                            'image_url' => $o->image_url,
                            'description' => $o->description_html,
                            'additional_price' => $resolvePrice($o),
                            'max_qty' => $o->max_qty,
                            'paused' => false,
                            'prefilledQty' => $g->fixed
                                ? (int) $o->default_qty
                                : ($existingSels[$g->id][$o->id] ?? 0),
                        ])->toArray(),
                        ...$g->inactiveOptions->map(fn ($o) => [
                            'id' => $o->id,
                            'name' => $o->name,
                            'image_url' => $o->image_url,
                            'description' => $o->description_html,
                            'additional_price' => $resolvePrice($o),
                            'paused' => true,
                            'prefilledQty' => 0,
                        ])->toArray(),
                    ],
                ];
            })->toArray(),
        ];
    }

    protected function currentCompany(): ?\App\Models\Company
    {
        return app()->bound('current.company') ? app('current.company') : null;
    }

    /**
     * Mesma régua do painel (EnsureCompanyIsActive): só ACTIVE ou OVERDUE vendem. Empresa
     * bloqueada, com ativação pendente ou desativada pelo super admin não recebe pedido pelo chat.
     */
    protected function companyAcceptsOrders(?\App\Models\Company $company): bool
    {
        return $company !== null && $company->acceptsDirectOrders();
    }

    private function transitionTo(string $step): void
    {
        if ($step === 'CHECKOUT_SCHEDULE') {
            $this->showScheduleForm = false;
        }
        $this->step = $step;
        $this->resetErrorBag();
        $this->saveToSession();
    }

    private function addMessage(string $from, string $text): void
    {
        $this->messages[] = [
            'from' => $from,
            'text' => $text,
            'time' => now()->format('H:i'),
        ];
        $this->saveToSession();
    }

    private function saveToSession(): void
    {
        if ($this->trackingOnly) {
            return;
        }
        session(['chat_state' => [
            'securityVersion' => 2,
            'funnelHash' => $this->funnelHash,
            'checkoutReady' => $this->checkoutReady,
            'rememberDevice' => $this->rememberDevice,
            'rememberDeviceData' => $this->rememberDeviceData,
            'hasDeviceData' => $this->hasDeviceData,
            'deviceDataName' => $this->deviceDataName,
            'needsChange' => $this->needsChange,
            'cashChange' => $this->cashChange,
            'useSavedProfile' => $this->useSavedProfile,
            'orderTypeChosen' => $this->orderTypeChosen,
            'checkoutKey' => $this->checkoutKey,
            'trackingLink' => $this->trackingLink,
            'step' => $this->step,
            'companyId' => $this->companyId,
            'customerId' => $this->customerId,
            'phone' => $this->phone,
            'name' => $this->name,
            'email' => $this->email,
            'address' => $this->address,
            'complement' => $this->complement,
            'neighborhood' => $this->neighborhood,
            'number' => $this->number,
            'city' => $this->city,
            'cep' => $this->cep,
            'whatsappOptIn' => $this->whatsappOptIn,
            'customer_latitude' => $this->customer_latitude,
            'customer_longitude' => $this->customer_longitude,
            'selectedBranchId' => $this->selectedBranchId,
            'cart' => $this->cart,
            'notes' => $this->notes,
            'taxId' => $this->taxId,
            'savedFiscalRecipient' => $this->savedFiscalRecipient,
            'fiscalRecipientCustomerId' => $this->fiscalRecipientCustomerId,
            'orderId' => $this->orderId,
            'scheduledAt' => $this->scheduledAt,
            'scheduleInput' => $this->scheduleInput,
            'scheduleDate' => $this->scheduleDate,
            'scheduleTime' => $this->scheduleTime,
            'paymentMethod' => $this->paymentMethod,
            'paymentOnDelivery' => $this->paymentOnDelivery,
            'orderType' => $this->orderType,
            'deliveryFee' => $this->deliveryFee,
            'freeDelivery' => $this->freeDelivery,
            'previousStep' => $this->previousStep,
            'couponInput' => $this->couponInput,
            'appliedCoupon' => $this->appliedCoupon,
            'couponDiscount' => $this->couponDiscount,
            'pixQrCode' => $this->pixQrCode,
            'pixCopyPaste' => $this->pixCopyPaste,
            'paymentId' => $this->paymentId,
            'expiresAt' => $this->expiresAt,
            'messages' => $this->messages,
            'lastNotifiedStatus' => $this->lastNotifiedStatus,
            'showCancelConfirm' => $this->showCancelConfirm,
            'pendingOrderSummary' => $this->pendingOrderSummary,
            'orderHistoryPreviousStep' => $this->orderHistoryPreviousStep,
        ]]);
    }

    private function resetState(): void
    {
        $this->funnelHash = bin2hex(random_bytes(32));
        $this->repeatWarnings = [];
        $this->savedFiscalRecipient = null;
        $this->fiscalRecipientCustomerId = null;
        $this->showFiscalRecipient = false;
        session()->forget('chat_state');
        $this->checkoutKey = \Illuminate\Support\Str::random(64);
        $this->checkoutReady = false;
        $this->rememberDevice = true;
        $this->rememberDeviceData = true;
        $this->hasDeviceData = false;
        $this->deviceDataName = '';
        $this->needsChange = false;
        $this->cashChange = '';
        $this->useSavedProfile = false;
        $this->orderTypeChosen = false;
        $this->challengeId = null;
        $this->verificationCode = '';
        $this->trackingLink = null;
        $this->step = 'IDENTIFY_PHONE';
        $this->customerId = null;
        $this->phone = '';
        $this->name = '';
        $this->email = '';
        $this->address = '';
        $this->complement = '';
        $this->neighborhood = '';
        $this->number = '';
        $this->city = '';
        $this->cep = '';
        $this->whatsappOptIn = false;
        $this->selectedBranchId = null;
        $this->cart = [];
        $this->notes = '';
        $this->taxId = '';
        $this->orderId = null;
        $this->scheduledAt = null;
        $this->scheduleInput = '';
        $this->scheduleDate = '';
        $this->scheduleTime = '';
        $this->pixQrCode = null;
        $this->pixCopyPaste = null;
        $this->paymentId = null;
        $this->expiresAt = null;
        $this->paymentMethod = 'PIX';
        $this->paymentOnDelivery = false;
        $this->orderType = 'delivery';
        $this->deliveryFee = 0.0;
        $this->freeDelivery = false;
        $this->previousStep = null;
        $this->couponInput = '';
        $this->appliedCoupon = null;
        $this->couponDiscount = 0.0;
        $this->couponError = null;
        $this->messages = [];
        $this->isLoading = false;
        $this->submitting = false;
        $this->cartError = null;
        $this->showEndConfirm = false;
        $this->showCancelConfirm = false;
        $this->lastNotifiedStatus = null;
        $this->pendingOrderSummary = null;
        $this->orderHistory = [];
        $this->orderHistoryPreviousStep = null;
        $this->cardNumber = '';
        $this->cardExpiry = '';
        $this->cardCvv = '';
        $this->cardHolderName = '';
        $this->cardPostalCode = '';
        $this->cardAddressNumber = '';
        $this->cardError = null;
        $this->cardFeeBreakdown = [];
        $this->customerCards = [];
        $this->selectedCardId = null;
        $this->useNewCard = false;
        $this->resetErrorBag();
    }

    // -------------------------------------------------------------------------
    // Render
    // -------------------------------------------------------------------------

    public function render()
    {
        $currentCompany = $this->currentCompany();

        return view('livewire.chat.order-chat', compact('currentCompany'))
            ->layout('layouts.chat', ['trackingPage' => $this->trackingOnly]);
    }

    /** Canal do preço (M-Card-2): ver App\Livewire\Concerns\AppliesChannelPricing. */
    protected function priceChannel(): string
    {
        return 'chat';
    }
}
