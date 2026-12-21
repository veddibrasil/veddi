<?php

namespace App\Livewire\Table;

use App\Exceptions\OrderPlacementException;
use App\Models\Company;
use App\Models\RestaurantTable;
use App\Models\TableQrRequest;
use App\Services\Pdv\TableQrOrderService;
use App\Support\Money;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Cardápio da mesa aberto pelo QR Code (/m/{token}). O cliente não tem login: o tenant e a mesa
 * vêm só do token, reconferido a cada requisição (QR trocado ou desligado para de funcionar na
 * hora). O carrinho guardado aqui é só intenção: o serviço revalida produto, opções e preço ao
 * enviar.
 */
#[Layout('layouts.table')]
class TableOrder extends Component
{
    #[Locked]
    public string $token = '';

    #[Locked]
    public int $tableNumber = 0;

    #[Locked]
    public ?int $lastRequestId = null;

    public string $view = 'menu';

    public ?int $activeCategoryId = null;

    public ?int $sheetProductId = null;

    /** @var array<int|string, array<int|string, int>> grupo => [opção => qty] */
    public array $selections = [];

    public int $sheetQty = 1;

    public string $sheetNotes = '';

    /** @var array<int, array<string, mixed>> */
    public array $cart = [];

    public string $customerName = '';

    public ?string $notice = null;

    public ?string $error = null;

    private ?RestaurantTable $table = null;

    public function boot(): void
    {
        if ($this->token === '') {
            return;
        }

        $this->table = app(TableQrOrderService::class)->resolve($this->token);

        if ($this->table) {
            $this->bindCompany((int) $this->table->company_id);
        }
    }

    public function mount(string $token): void
    {
        $table = app(TableQrOrderService::class)->resolve($token);

        abort_unless($table, 404);

        $this->token = $token;
        $this->table = $table;
        $this->tableNumber = (int) $table->number;
        $this->bindCompany((int) $table->company_id);

        $pendingId = TableQrRequest::query()
            ->where('company_id', $table->company_id)
            ->where('restaurant_table_id', $table->id)
            ->where('session_hash', $this->sessionHash())
            ->whereIn('status', [TableQrRequest::STATUS_PENDING, TableQrRequest::STATUS_PROCESSING])
            ->where('created_at', '>=', now()->subHours(6))
            ->latest('id')
            ->value('id');

        if ($pendingId) {
            $this->lastRequestId = (int) $pendingId;
        }
    }

    // ── Cardápio ────────────────────────────────────────────────────────────

    /** @return array<int, array<string, mixed>> */
    #[Computed]
    public function categories(): array
    {
        return $this->table ? app(TableQrOrderService::class)->categories($this->table) : [];
    }

    /** @return array<string, mixed>|null */
    #[Computed]
    public function sheet(): ?array
    {
        if (! $this->table || ! $this->sheetProductId) {
            return null;
        }

        return app(TableQrOrderService::class)->sheet($this->table, $this->sheetProductId);
    }

    public function openProduct(int $productId): void
    {
        $this->resetMessages();
        $this->sheetProductId = $productId;
        $this->selections = [];
        $this->sheetQty = 1;
        $this->sheetNotes = '';
        unset($this->sheet);

        if (! $this->sheet) {
            $this->sheetProductId = null;
            $this->error = 'Este produto não está disponível agora.';

            return;
        }

        foreach ($this->sheet['groups'] ?? [] as $group) {
            if (! empty($group['fixed'])) {
                $defaults = [];
                foreach ($group['options'] ?? [] as $option) {
                    if ((int) ($option['default'] ?? 0) > 0) {
                        $defaults[$option['id']] = (int) $option['default'];
                    }
                }
                if ($defaults !== []) {
                    $this->selections[$group['id']] = $defaults;
                }
            }
        }

        $this->view = 'product';
    }

    public function quickAdd(int $productId): void
    {
        $this->resetMessages();

        if (! $this->table) {
            return;
        }

        if (count($this->cart) >= (int) config('catalog.table_qr.max_lines', 30)) {
            $this->error = 'Carrinho cheio: envie este pedido antes de escolher mais.';

            return;
        }

        try {
            $line = app(TableQrOrderService::class)->line($this->table, $productId, 1, [], null);
        } catch (OrderPlacementException $e) {
            $this->openProduct($productId);

            return;
        }

        $this->cart[] = $line;
        $this->notice = "{$line['name']} adicionado ao pedido.";
    }

    #[Computed]
    public function sheetTotal(): float
    {
        $sheet = $this->sheet;
        if (! $sheet) {
            return 0.0;
        }

        $unitCents = Money::toCents($sheet['price'] ?? 0);
        foreach ($sheet['groups'] ?? [] as $group) {
            $selected = $this->selections[$group['id']] ?? [];
            foreach ($group['options'] ?? [] as $option) {
                $qty = (int) ($selected[$option['id']] ?? 0);
                if ($qty > 0 && (float) ($option['price'] ?? 0) > 0) {
                    $unitCents += Money::toCents($option['price']) * $qty;
                }
            }
        }

        return Money::toFloat($unitCents * max(1, $this->sheetQty));
    }

    public function closeProduct(): void
    {
        $this->sheetProductId = null;
        $this->view = 'menu';
    }

    public function changeOption(int $groupId, int $optionId, int $delta): void
    {
        $sheet = $this->sheet;
        $group = collect($sheet['groups'] ?? [])->firstWhere('id', $groupId);
        $option = collect($group['options'] ?? [])->firstWhere('id', $optionId);

        if (! $group || ! $option || ! empty($group['fixed']) || ! in_array($delta, [-1, 1], true)) {
            return;
        }

        $current = (int) ($this->selections[$groupId][$optionId] ?? 0);
        $groupTotal = array_sum(array_map('intval', $this->selections[$groupId] ?? []));
        $max = (int) $group['max'];

        if ($delta > 0) {
            if ($max === 1) {
                // Grupo de escolha única: trocar a opção em vez de bloquear.
                $this->selections[$groupId] = [$optionId => 1];

                return;
            }

            if (($max > 0 && $groupTotal >= $max) || ($option['max'] !== null && $current >= $option['max'])) {
                return;
            }
        }

        $next = max(0, $current + $delta);

        if ($next === 0) {
            unset($this->selections[$groupId][$optionId]);
        } else {
            $this->selections[$groupId][$optionId] = $next;
        }
    }

    public function addToCart(): void
    {
        $this->resetMessages();

        if (! $this->table || ! $this->sheetProductId) {
            return;
        }

        try {
            $line = app(TableQrOrderService::class)->line(
                $this->table,
                $this->sheetProductId,
                $this->sheetQty,
                $this->selections,
                $this->sheetNotes,
            );
        } catch (OrderPlacementException $e) {
            $this->error = $e->getMessage();

            return;
        }

        if (count($this->cart) >= (int) config('catalog.table_qr.max_lines', 30)) {
            $this->error = 'Carrinho cheio: envie este pedido antes de escolher mais.';

            return;
        }

        $this->cart[] = $line;
        $this->sheetProductId = null;
        $this->view = 'menu';
        $this->notice = "{$line['name']} no carrinho.";
    }

    public function changeQty(int $index, int $delta): void
    {
        if (! isset($this->cart[$index]) || ! in_array($delta, [-1, 1], true)) {
            return;
        }

        $qty = (int) $this->cart[$index]['qty'] + $delta;

        if ($qty <= 0) {
            $this->removeLine($index);

            return;
        }

        $qty = min((int) config('catalog.table_qr.max_qty', 20), $qty);
        $this->cart[$index]['qty'] = $qty;
        $this->cart[$index]['subtotal'] = Money::toFloat(Money::toCents($this->cart[$index]['unit']) * $qty);
    }

    public function removeLine(int $index): void
    {
        unset($this->cart[$index]);
        $this->cart = array_values($this->cart);

        if ($this->cart === [] && $this->view === 'cart') {
            $this->view = 'menu';
        }
    }

    public function showCart(): void
    {
        $this->resetMessages();
        $this->view = $this->cart === [] ? 'menu' : 'cart';
    }

    public function backToMenu(): void
    {
        $this->resetMessages();
        $this->view = 'menu';
    }

    // ── Envio ───────────────────────────────────────────────────────────────

    public function submit(): void
    {
        $this->resetMessages();

        if (! $this->table) {
            return;
        }

        $this->validate([
            'customerName' => ['nullable', 'string', 'max:40'],
        ], [], ['customerName' => 'Seu nome']);

        $key = 'table-qr:submit:'.$this->table->id.':'.$this->sessionHash();

        if (RateLimiter::tooManyAttempts($key, 6)) {
            $this->error = 'Muitos pedidos seguidos. Aguarde um pouco ou chame o garçom.';

            return;
        }

        RateLimiter::hit($key, 600);

        try {
            $request = app(TableQrOrderService::class)->submit($this->table, $this->cart, $this->customerName, $this->sessionHash());
        } catch (OrderPlacementException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->lastRequestId = $request->id;
        $this->cart = [];
        $this->view = 'sent';
    }

    /** Status do último envio (a tela consulta enquanto o garçom não decide). */
    #[Computed]
    public function lastRequest(): ?TableQrRequest
    {
        if (! $this->table || ! $this->lastRequestId) {
            return null;
        }

        return TableQrRequest::query()
            ->where('company_id', $this->table->company_id)
            ->where('restaurant_table_id', $this->table->id)
            ->where('session_hash', $this->sessionHash())
            ->find($this->lastRequestId);
    }

    // ── Conta ───────────────────────────────────────────────────────────────

    #[Computed]
    public function bill(): array
    {
        if (! $this->table) {
            return ['tabs' => [], 'total' => 0.0, 'requested' => false];
        }

        $tabs = app(TableQrOrderService::class)->openTabs($this->table);

        return [
            'tabs' => $tabs->map(fn ($order) => [
                'label' => $order->table_label,
                'items' => $order->items->map(fn ($item) => [
                    'name' => $item->product_name,
                    'qty' => (int) $item->quantity,
                    'subtotal' => (float) $item->subtotal,
                ])->all(),
                'service_fee' => (float) $order->service_fee,
                'couvert_fee' => (float) $order->couvert_fee,
                'discount' => (float) $order->discount + (float) $order->manual_discount,
                'total' => (float) $order->total,
            ])->all(),
            'total' => Money::toFloat($tabs->sum(fn ($order) => Money::toCents($order->total))),
            'requested' => $tabs->isNotEmpty() && $tabs->every(fn ($order) => $order->bill_requested_at !== null),
        ];
    }

    public function showBill(): void
    {
        $this->resetMessages();
        unset($this->bill);
        $this->view = 'bill';
    }

    public function requestBill(): void
    {
        $this->resetMessages();

        if (! $this->table) {
            return;
        }

        $key = 'table-qr:bill:'.$this->table->id;

        if (RateLimiter::tooManyAttempts($key, 3)) {
            $this->notice = 'O garçom já foi avisado. Já, já ele traz a conta.';

            return;
        }

        RateLimiter::hit($key, 300);

        $count = app(TableQrOrderService::class)->requestBill($this->table);
        unset($this->bill);

        $this->notice = $count > 0 || $this->bill['requested']
            ? 'Pronto! O garçom foi avisado e já traz a conta.'
            : 'Ainda não há consumo lançado nesta mesa.';
    }

    public function render()
    {
        return view('livewire.table.table-order', [
            'closed' => $this->table === null,
            'companyName' => $this->table ? (string) Company::whereKey($this->table->company_id)->value('name') : '',
            'cartTotal' => Money::toFloat(array_sum(array_map(fn ($line) => Money::toCents($line['subtotal'] ?? 0), $this->cart))),
            'cartCount' => array_sum(array_map(fn ($line) => (int) ($line['qty'] ?? 0), $this->cart)),
        ]);
    }

    private function sessionHash(): string
    {
        return hash('sha256', 'table-qr|'.session()->getId());
    }

    private function resetMessages(): void
    {
        $this->notice = null;
        $this->error = null;
    }

    private function bindCompany(int $companyId): void
    {
        $bound = app()->bound('current.company') ? app('current.company') : null;

        if (! $bound || (int) $bound->id !== $companyId) {
            $company = Company::find($companyId);

            if ($company) {
                app()->instance('current.company', $company);
                view()->share('currentCompany', $company);
            }
        } else {
            view()->share('currentCompany', $bound);
        }
    }
}
