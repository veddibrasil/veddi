<?php

namespace App\Livewire\Kiosk;

use App\Enums\OrderChannel;
use App\Exceptions\CheckoutPriceChanged;
use App\Exceptions\CouponException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\KioskOrderException;
use App\Exceptions\OrderPlacementException;
use App\Helpers\Validation;
use App\Jobs\PrintKioskTicketJob;
use App\Models\Kiosk;
use App\Models\Order;
use App\Services\Kiosk\KioskCatalog;
use App\Services\Kiosk\KioskConfigPayload;
use App\Services\Kiosk\KioskCoupon;
use App\Services\Kiosk\KioskOrderService;
use App\Services\Kiosk\KioskOrderStatus;
use App\Services\Kiosk\KioskPrintDocuments;
use App\Services\Kiosk\KioskSessionStore;
use App\Services\Kiosk\KioskTheme;
use App\Services\Order\OrderService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Tela do totem. Todo estado que decide dinheiro (passo, carrinho, pedido, forma) é #[Locked]: o aparelho
 * só pede ações; preço, estoque, senha e cobrança são decididos aqui no servidor.
 */
#[Layout('layouts.kiosk')]
class KioskApp extends Component
{
    public const STEPS = ['attract', 'consumption', 'menu', 'suggestions', 'review', 'identify', 'payment', 'card_wait', 'card_cancel', 'pix_wait', 'pix_expired', 'failed', 'no_reply', 'counter_done', 'done', 'closed', 'admin_pin', 'admin'];

    #[Locked]
    public string $step = 'attract';

    /** @var array<string, array<string, mixed>> */
    #[Locked]
    public array $cart = [];

    #[Locked]
    public ?string $consumption = null;

    #[Locked]
    public ?int $orderId = null;

    #[Locked]
    public ?string $pickupCode = null;

    #[Locked]
    public ?string $lastKey = null;

    /** Quantas unidades a última adição somou (o "Desfazer" tira só isso). */
    #[Locked]
    public int $lastQty = 1;

    #[Locked]
    public bool $suggestionsShown = false;

    /** @var array<string, mixed> */
    #[Locked]
    public array $pix = [];

    /** @var array<string, mixed> */
    #[Locked]
    public array $identity = ['name' => '', 'cpf' => '', 'phone' => ''];

    #[Locked]
    public ?string $paidVia = null;

    /** Último item adicionado pela folha (diálogo "Adicionado ao pedido", quando after_add = confirm). */
    #[Locked]
    public ?array $added = null;

    /** Itens no carrinho quando as sugestões abriram (o botão vira "Seguir para o pedido" se o cliente adicionou algo). */
    #[Locked]
    public int $suggestionBaseQty = 0;

    /** Pix exige CPF: a identificação some o "Pular" e marca o campo como obrigatório. */
    #[Locked]
    public bool $needCpf = false;

    /** Cupom aplicado, como o KioskCoupon::quote devolve (o OrderService recalcula tudo ao criar o pedido). */
    #[Locked]
    public ?array $coupon = null;

    /** Aviso de cupom removido (carrinho mudou, venceu, esgotou). */
    #[Locked]
    public ?string $couponNotice = null;

    public ?string $couponError = null;

    public string $phone = '';

    public ?int $categoryId = null;

    public ?int $sheetProductId = null;

    /** @var array<int|string, array<int|string, int>> */
    public array $selections = [];

    public int $sheetQty = 1;

    public string $name = '';

    public string $pin = '';

    public string $cpf = '';

    public ?string $error = null;

    public ?string $notice = null;

    /** O cliente cancelou a cobrança (remoção aceita) e está escolhendo outra forma. */
    #[Locked]
    public bool $cancelledByCustomer = false;

    /** Desistência no cartão cuja remoção da fila não foi aceita pela maquininha. */
    #[Locked]
    public bool $removalFailed = false;

    /** Vias já pedidas de cada documento (limite em kiosk.print.max_copies). */
    #[Locked]
    public array $printed = [];

    #[Locked]
    public ?string $printNotice = null;

    /** A impressora do aparelho falhou na senha: o cliente precisa anotar. */
    #[Locked]
    public bool $ticketFailed = false;

    /** A maquininha avisou (RECEBIDA_POS) que a cobrança chegou na tela dela. */
    #[Locked]
    public bool $terminalReceived = false;

    public function mount(KioskSessionStore $store): void
    {
        $state = $store->load($this->kiosk());

        foreach (['step', 'cart', 'consumption', 'orderId', 'pickupCode', 'suggestionsShown', 'pix', 'identity', 'paidVia', 'categoryId', 'coupon', 'removalFailed', 'cancelledByCustomer'] as $key) {
            if (array_key_exists($key, $state)) {
                $this->{$key} = $state[$key];
            }
        }

        if (! in_array($this->step, self::STEPS, true) || in_array($this->step, ['done', 'counter_done', 'closed', 'no_reply', 'admin_pin', 'admin'], true)) {
            $this->resetSession();
        }

        $this->name = (string) ($this->identity['name'] ?? '');
        $this->cpf = (string) ($this->identity['cpf'] ?? '');
        $this->phone = (string) ($this->identity['phone'] ?? '');
    }

    // ── Atração e abertura ────────────────────────────────────────────────────

    public function start(KioskConfigPayload $config): void
    {
        $payload = $config->for($this->kiosk());

        if (! $payload['open'] || ! $payload['online']) {
            $this->step = 'closed';
            $this->persist();

            return;
        }

        $this->step = $this->kiosk()->ask_consumption ? 'consumption' : 'menu';
        $this->consumption = $this->kiosk()->ask_consumption ? null : 'here';
        $this->persist();
    }

    public function chooseConsumption(string $value): void
    {
        abort_unless($this->step === 'consumption', 403);

        $this->consumption = $value === 'to_go' ? 'to_go' : 'here';
        $this->step = 'menu';
        $this->persist();
    }

    public function restart(): void
    {
        $this->resetSession();
    }

    // ── Menu administrativo (toque longo no logo + PIN validado no servidor) ───

    public function openAdmin(): void
    {
        // Dinheiro em trânsito (cartão, Pix, falha, sem resposta): não abre e não mostra erro ao cliente.
        // A camada de bloqueio também esconde o botão "Manutenção" nesses passos.
        if (in_array($this->step, ['card_wait', 'card_cancel', 'pix_wait', 'pix_expired', 'failed', 'no_reply'], true)) {
            return;
        }

        // Da atração (toque longo no logo) ou, com o bloqueio ligado, da camada de "volte à tela cheia" (toque longo em
        // "Manutenção"): assim o técnico não fica preso fora do PIN se a tela cheia não voltar.
        $reachable = $this->step === 'attract'
            || ($this->kiosk()->lock_screen && ! in_array($this->step, ['admin_pin', 'admin'], true));

        abort_unless($reachable, 403);

        $this->pin = '';
        $this->error = null;
        $this->step = 'admin_pin';
    }

    public function verifyPin(): void
    {
        abort_unless($this->step === 'admin_pin', 403);

        if (! $this->checkAdminPin()) {
            return;
        }

        $this->step = 'admin';
    }

    /**
     * Desistência ou cobrança travada sem resposta da máquina (há credenciadoras que não avisam o cancelamento):
     * o atendente confere o aparelho, digita o PIN e libera o totem. Sem corte de 30 min (pode chegar depois).
     * Se a aprovação chegar depois, a conciliação sinaliza.
     */
    public function releaseCancelledCharge(KioskOrderService $service): void
    {
        $allowed = in_array($this->step, ['card_cancel', 'no_reply'], true)
            || ($this->step === 'payment' && $service->hasOpenCharge($this->kiosk()));

        abort_unless($allowed, 403);

        if (! $this->checkAdminPin()) {
            return;
        }

        $order = $this->orderForAttendantRelease($service);

        // Falso quando a máquina respondeu nesse meio-tempo: o poll decide a tela pelo resultado.
        if ($order && ! $service->releaseUnpaidCharge($order)) {
            $this->poll(app(KioskOrderStatus::class));

            return;
        }

        // Liberado na tela de pagamento (cobrança antiga de outro cliente): mantém o carrinho atual para o cliente pagar.
        if ($this->step === 'payment' && $this->cart !== [] && $this->orderId === null) {
            $this->error = null;
            $this->notice = 'Maquininha liberada. Escolha a forma de pagamento.';
            unset($this->hasOpenCharge);
            $this->persist();

            return;
        }

        $this->resetSession();
    }

    /** PIN do menu administrativo, com o mesmo limite de tentativas em qualquer tela que o peça. */
    private function checkAdminPin(): bool
    {
        $kiosk = Kiosk::withoutGlobalScopes()->findOrFail($this->kiosk()->id);
        $max = (int) config('kiosk.pin.max_attempts', 5);

        if ($kiosk->pin_locked_until?->isFuture()) {
            $this->error = 'PIN bloqueado. Tente de novo em alguns minutos.';
            $this->pin = '';
            $this->dispatch('kiosk-pin-reset');

            return false;
        }

        if (! $kiosk->admin_pin_hash || ! \Illuminate\Support\Facades\Hash::check($this->pin, $kiosk->admin_pin_hash)) {
            $attempts = (int) $kiosk->pin_failed_attempts + 1;
            $kiosk->forceFill($attempts >= $max
                ? ['pin_failed_attempts' => 0, 'pin_locked_until' => now()->addMinutes((int) config('kiosk.pin.lock_minutes', 15))]
                : ['pin_failed_attempts' => $attempts])->save();

            if ($attempts >= $max) {
                // Só ids no log: nunca o PIN digitado.
                Log::channel('discord')->critical('Totem: PIN administrativo bloqueado por tentativas', ['type' => 'kiosk', 'kiosk_id' => $kiosk->id, 'company_id' => $kiosk->company_id]);
            }

            $this->error = $kiosk->admin_pin_hash ? 'PIN incorreto.' : 'PIN não configurado para este totem.';
            $this->pin = '';
            $this->dispatch('kiosk-pin-reset');

            return false;
        }

        $kiosk->forceFill(['pin_failed_attempts' => 0, 'pin_locked_until' => null])->save();
        $this->pin = '';
        $this->error = null;

        return true;
    }

    /** Técnico (PIN já validado) libera o aparelho da tela cheia por alguns minutos: sair do app, instalar, desinstalar. */
    public function adminSuspendLock(): void
    {
        abort_unless($this->step === 'admin' && $this->kiosk()->lock_screen, 403);

        $this->dispatch('kiosk-maintenance');
    }

    public function adminReloadMenu(): void
    {
        abort_unless($this->step === 'admin', 403);

        app(\App\Services\Order\MenuCache::class)->forgetBranch($this->kiosk()->branch_id, $this->kiosk()->company_id);
        $this->notice = 'Cardápio recarregado.';
    }

    // ── Impressão (cupom com senha e recibo automático; nota só se pedir) ──────

    public function printDoc(string $document, KioskPrintDocuments $documents): void
    {
        abort_unless(in_array($this->step, ['done', 'counter_done'], true), 403);

        $kiosk = $this->kiosk();
        // Quem vai pagar no caixa ainda não pagou: só o cupom com a senha. A nota sai no caixa.
        $allowed = $this->step === 'done'
            ? [KioskPrintDocuments::TICKET, KioskPrintDocuments::FISCAL]
            : [KioskPrintDocuments::TICKET];
        abort_unless(in_array($document, $allowed, true) && $documents->hasPrinter($kiosk), 403);

        $order = $this->order();

        if (! $order || ($this->printed[$document] ?? 0) >= (int) config('kiosk.print.max_copies', 2)) {
            return;
        }

        if ($document === KioskPrintDocuments::FISCAL && $documents->fiscalState($kiosk, $order) !== KioskPrintDocuments::FISCAL_READY) {
            return;
        }

        if ($kiosk->printer_mode === 'smartpos') {
            try {
                PrintKioskTicketJob::dispatch($order->id, $document);
            } catch (\Throwable $e) {
                Log::channel('orders')->warning('Totem: falha ao enfileirar impressão', ['order_id' => $order->id, 'document' => $document, 'exception' => $e::class]);
                $this->printNotice = 'Não conseguimos imprimir agora. Peça no balcão.';

                return;
            }

            $this->printNotice = 'Enviado para a maquininha. Pegue o papel nela.';
        } else {
            $payload = $documents->forDevice($document, $order);

            if ($payload === null) {
                return;
            }

            $this->printNotice = null;
            $this->dispatch('kiosk-print', document: $document, escpos: $payload['escpos'], html: $payload['html'], printer: $payload['printer']);
        }

        $this->printed[$document] = ($this->printed[$document] ?? 0) + 1;
    }

    /**
     * Poll da tela de sucesso. Com o totem em "nota automática", o DANFE sai como segunda impressão assim que a
     * NFC-e é autorizada, uma vez só. É a tela que dispara de propósito: depois que o cliente sai, nada imprime
     * em cima do pagamento do próximo.
     */
    public function refreshDone(KioskPrintDocuments $documents): void
    {
        $kiosk = $this->kiosk();

        if ($this->step !== 'done' || $kiosk->fiscal_print !== 'auto' || isset($this->printed[KioskPrintDocuments::FISCAL])
            || ! $documents->hasPrinter($kiosk)) {
            return;
        }

        $order = $this->order();

        if ($order && $documents->fiscalState($kiosk, $order) === KioskPrintDocuments::FISCAL_READY) {
            $this->printDoc(KioskPrintDocuments::FISCAL, $documents);
        }
    }

    /** Resposta do navegador sobre a impressora do aparelho: só muda o aviso e orders.kiosk_ticket_status. */
    public function printResult(string $document, bool $ok): void
    {
        if ($this->step === 'admin') {
            $this->notice = $ok ? 'Teste enviado para a impressora.' : 'A impressora não respondeu. Confira cabo, papel e a conexão.';

            return;
        }

        // Resposta atrasada (a tela já voltou ao início) não vira erro na cara do próximo cliente.
        if (! in_array($this->step, ['done', 'counter_done'], true)
            || $this->kiosk()->printer_mode !== 'device'
            || ! isset($this->printed[$document])) {
            return;
        }

        $order = $this->order();

        if ($document === KioskPrintDocuments::TICKET) {
            $this->ticketFailed = ! $ok;

            if ($order) {
                Order::withoutGlobalScopes()->whereKey($order->id)->where('company_id', $order->company_id)
                    ->update(['kiosk_ticket_status' => $ok ? 'sent' : 'failed']);
            }
        }

        if ($ok) {
            return;
        }

        // Falha não gasta a via: o cliente pode tentar de novo.
        $this->printed[$document] = max(0, $this->printed[$document] - 1);
        $this->printNotice = $document === KioskPrintDocuments::TICKET
            ? 'Não conseguimos imprimir. Anote sua senha ou tire uma foto da tela.'
            : 'Não conseguimos imprimir. Peça no balcão.';

        Log::channel('orders')->warning('Totem: impressora do aparelho falhou', ['order_id' => $order?->id, 'kiosk_id' => $this->kiosk()->id, 'document' => $document]);
    }

    public function adminPrintTest(KioskPrintDocuments $documents): void
    {
        abort_unless($this->step === 'admin' && $this->kiosk()->printer_mode === 'device', 403);

        $payload = $documents->test($this->kiosk());
        $this->notice = null;
        $this->dispatch('kiosk-print', document: KioskPrintDocuments::TEST, escpos: $payload['escpos'], html: $payload['html'], printer: $payload['printer']);
    }

    /** O que a tela de sucesso pode oferecer agora. */
    #[Computed]
    public function printOptions(): array
    {
        $documents = app(KioskPrintDocuments::class);
        $kiosk = $this->kiosk();
        $order = in_array($this->step, ['done', 'counter_done'], true) ? $this->order() : null;
        $printer = $order !== null && $documents->hasPrinter($kiosk);
        $fiscal = $order !== null && $this->step === 'done' ? $documents->fiscalState($kiosk, $order) : null;

        return [
            'printer' => $printer,
            'ticket_failed' => $this->ticketFailed || ($printer && $order->kiosk_ticket_status === 'failed'),
            'fiscal' => $fiscal,
            // Na maquininha a nota sai só como chave (texto): o QR fica na tela para o cliente fotografar.
            'fiscal_qr' => $fiscal === KioskPrintDocuments::FISCAL_READY && $kiosk->printer_mode !== 'device'
                ? $documents->authorizedNote($order)?->qrData()
                : null,
        ];
    }

    /** Impressora do aparelho: a senha sai sozinha quando a tela de sucesso abre (na maquininha, é o job). */
    private function printTicketOnDevice(): void
    {
        if (! in_array($this->step, ['done', 'counter_done'], true) || $this->kiosk()->printer_mode !== 'device') {
            return;
        }

        try {
            $this->printDoc(KioskPrintDocuments::TICKET, app(KioskPrintDocuments::class));
        } catch (\Throwable $e) {
            // Impressão nunca atrapalha a venda: a senha continua na tela.
            Log::channel('orders')->warning('Totem: falha ao montar a senha para impressão', ['order_id' => $this->orderId, 'exception' => $e::class]);
            $this->ticketFailed = true;
        }
    }

    // ── Cardápio e carrinho ───────────────────────────────────────────────────

    public function selectCategory(int $id): void
    {
        $this->categoryId = $id;
        $this->persist();
    }

    /** Produto sem opção entra direto; com opção abre a folha. */
    public function openProduct(int $productId, KioskCatalog $catalog): void
    {
        abort_unless(in_array($this->step, ['menu', 'suggestions'], true), 403);
        $this->error = null;

        $sheet = $catalog->sheet($this->kiosk(), $productId);

        if (! $sheet) {
            $this->error = 'Este produto não está disponível agora.';

            return;
        }

        if ($sheet['groups'] === []) {
            $this->addLine($productId, 1, []);

            return;
        }

        $this->sheetProductId = $productId;
        $this->sheetQty = 1;
        $this->selections = [];

        foreach ($sheet['groups'] as $group) {
            foreach ($group['options'] as $option) {
                if ($group['fixed'] && $option['default'] > 0) {
                    $this->selections[$group['id']][$option['id']] = $option['default'];
                }
            }
        }
    }

    public function closeSheet(): void
    {
        $this->sheetProductId = null;
        $this->selections = [];
        $this->error = null;
    }

    /** +/- de uma opção na folha; respeita o máximo do grupo e da opção (o servidor valida de novo ao adicionar). */
    public function adjustOption(int $groupId, int $optionId, int $delta, KioskCatalog $catalog): void
    {
        $sheet = $this->sheetProductId ? $catalog->sheet($this->kiosk(), $this->sheetProductId) : null;
        $group = collect($sheet['groups'] ?? [])->firstWhere('id', $groupId);
        $option = collect($group['options'] ?? [])->firstWhere('id', $optionId);

        if (! $group || ! $option || $group['fixed']) {
            return;
        }

        $current = (int) ($this->selections[$groupId][$optionId] ?? 0);

        // Grupo de escolha única: tocar numa opção troca a anterior.
        if ($group['max'] === 1) {
            $this->selections[$groupId] = $delta > 0 ? [$optionId => 1] : [];

            return;
        }

        $groupTotal = array_sum($this->selections[$groupId] ?? []);
        $next = max(0, $current + $delta);

        if ($delta > 0 && ($groupTotal >= $group['max'] || ($option['max'] !== null && $next > $option['max']))) {
            return;
        }

        $next > 0 ? $this->selections[$groupId][$optionId] = $next : $this->selections[$groupId] = array_diff_key($this->selections[$groupId] ?? [], [$optionId => 1]);
    }

    public function adjustSheetQty(int $delta): void
    {
        $this->sheetQty = max(1, min(99, $this->sheetQty + $delta));
    }

    public function confirmSheet(): void
    {
        if ($this->sheetProductId === null) {
            return;
        }

        $this->addLine($this->sheetProductId, $this->sheetQty, $this->selections);
    }

    public function changeQty(string $key, int $delta): void
    {
        $this->assertCartEditable();
        abort_unless(isset($this->cart[$key]), 404);

        $line = $this->cart[$key];
        $qty = (int) $line['qty'] + $delta;

        if ($qty < 1) {
            $this->removeLine($key);

            return;
        }

        $this->cart[$key] = array_merge($line, [
            'qty' => min(99, $qty),
            'subtotal' => round((float) $line['unit'] * min(99, $qty), 2),
        ]);
        $this->recheckCoupon();
        $this->persist();
    }

    public function removeLine(string $key): void
    {
        $this->assertCartEditable();
        unset($this->cart[$key]);
        $this->lastKey = null;
        $this->recheckCoupon();

        if ($this->cart === [] && $this->step === 'review') {
            $this->step = 'menu';
        }

        $this->persist();
    }

    public function undoLast(): void
    {
        if ($this->lastKey && isset($this->cart[$this->lastKey])) {
            $remove = max(1, $this->lastQty);
            $line = $this->cart[$this->lastKey];

            if ((int) $line['qty'] <= $remove) {
                $this->removeLine($this->lastKey);
            } else {
                $this->changeQty($this->lastKey, -$remove);
            }
        }

        $this->added = null;
        $this->notice = null;
        $this->lastKey = null;
        $this->persist();
    }

    /** "Continuar comprando" no diálogo ou fim do aviso rápido: volta ao cardápio, mesma categoria e rolagem. */
    public function dismissAdded(): void
    {
        $this->added = null;
        $this->notice = null;
    }

    /** "Ver meu pedido": vai direto à revisão (sem passar pelas sugestões, que ficam no "Finalizar pedido"). */
    public function viewOrder(): void
    {
        abort_unless($this->step === 'menu' && $this->cart !== [], 403);

        $this->added = null;
        $this->notice = null;
        $this->step = 'review';
        $this->persist();
    }

    public function checkout(): void
    {
        abort_unless($this->step === 'menu' && $this->cart !== [], 403);

        $this->added = null;
        $this->notice = null;

        if ($this->kiosk()->show_suggestions && ! $this->suggestionsShown && $this->suggestions() !== []) {
            $this->suggestionsShown = true;
            $this->suggestionBaseQty = (int) array_sum(array_column($this->cart, 'qty'));
            $this->step = 'suggestions';
        } else {
            $this->step = 'review';
        }

        $this->persist();
    }

    public function skipSuggestions(): void
    {
        abort_unless($this->step === 'suggestions', 403);
        $this->step = 'review';
        $this->persist();
    }

    public function backToMenu(): void
    {
        abort_unless(in_array($this->step, ['review', 'suggestions', 'identify', 'payment'], true), 403);
        $this->step = 'menu';
        $this->error = null;
        $this->notice = null;
        $this->persist();
    }

    // ── Cupom ─────────────────────────────────────────────────────────────────

    public function applyCoupon(string $code): void
    {
        abort_unless($this->step === 'review' && $this->cart !== [], 403);

        $this->couponError = null;
        $code = mb_substr(mb_strtoupper(trim($code)), 0, 50);

        if ($code === '') {
            $this->couponError = 'Digite o código do cupom.';

            return;
        }

        if (! $quote = $this->quoteCoupon($code)) {
            return;
        }

        $this->coupon = $quote;
        $this->couponNotice = null;
        $this->persist();
        $this->dispatch('kiosk-coupon-applied');
    }

    public function removeCoupon(): void
    {
        abort_unless(in_array($this->step, ['review', 'identify', 'payment'], true), 403);

        $this->coupon = null;
        $this->couponNotice = null;
        $this->couponError = null;
        $this->error = null;

        // A identificação só existia por causa do telefone do cupom: segue para o pagamento.
        if ($this->step === 'identify' && ! $this->asksIdentity()) {
            $this->step = 'payment';
        }

        $this->persist();
    }

    public function toIdentify(): void
    {
        abort_unless($this->step === 'review' && $this->cart !== [], 403);

        $had = $this->coupon !== null;
        $this->recheckCoupon();

        // Cupom caiu agora (venceu, esgotou): o cliente fica na revisão e vê o novo total antes de seguir.
        if ($had && $this->coupon === null) {
            $this->persist();

            return;
        }

        $this->couponError = null;
        $this->step = ($this->asksIdentity() || $this->needsPhone()) ? 'identify' : 'payment';
        $this->persist();
    }

    public function saveIdentity(): void
    {
        abort_unless($this->step === 'identify', 403);

        $this->error = null;
        $this->couponError = null;
        $cpf = preg_replace('/\D+/', '', $this->cpf) ?? '';

        if ($cpf !== '' && ! Validation::isValidCpf($cpf)) {
            $this->error = 'Confira o CPF: precisa ter 11 números válidos.';

            return;
        }

        if ($this->needCpf && $cpf === '') {
            $this->error = 'Informe o CPF para pagar com Pix.';

            return;
        }

        $phone = '';

        if ($this->needsPhone()) {
            $phone = preg_replace('/\D+/', '', $this->phone) ?? '';

            if (! preg_match('/^\d{10,11}$/', $phone)) {
                $this->couponError = 'Informe seu telefone com DDD para usar o cupom.';

                return;
            }

            // Agora há telefone: confere o limite por cliente.
            if (! $quote = $this->quoteCoupon($this->coupon['code'], $phone)) {
                return;
            }

            $this->coupon = $quote;
        }

        $this->needCpf = false;
        $this->identity = ['name' => mb_substr(trim($this->name), 0, 60), 'cpf' => $cpf, 'phone' => $phone];
        $this->error = null;
        $this->step = 'payment';
        $this->persist();
    }

    public function skipIdentity(): void
    {
        abort_unless($this->step === 'identify' && ! $this->needCpf && ! $this->needsPhone(), 403);
        $this->identity = ['name' => '', 'cpf' => '', 'phone' => ''];
        $this->name = '';
        $this->cpf = '';
        $this->phone = '';
        $this->step = 'payment';
        $this->persist();
    }

    // ── Pagamento ─────────────────────────────────────────────────────────────

    public function pay(string $method, ?string $cardType = null): void
    {
        // Toque duplo na tela enquanto a 1ª requisição já abriu a espera: ignora sem lançar 403/recarregar o totem.
        if (in_array($this->step, ['card_wait', 'pix_wait', 'counter_done'], true) && $this->orderId !== null) {
            return;
        }

        abort_unless(in_array($this->step, ['payment', 'failed'], true) && $this->cart !== [], 403);
        $service = app(KioskOrderService::class);
        $this->error = null;

        if ($this->coupon !== null) {
            if (! in_array($method, $this->payMethods(), true)) {
                $this->error = 'O cupom '.$this->coupon['code'].' não vale para esta forma de pagamento.';
                $this->step = 'payment';
                $this->persist();

                return;
            }

            if ($this->needsPhone() && ($this->identity['phone'] ?? '') === '') {
                $this->step = 'identify';
                $this->persist();

                return;
            }
        }

        $pixOnTerminal = $method === 'pix' && $service->pixOnTerminal($this->kiosk());

        if ($method === 'pix' && ! $pixOnTerminal && ($this->identity['cpf'] ?? '') === '') {
            // Pix online exige CPF (mesma regra do chat): volta para a identificação.
            $this->error = null;
            $this->needCpf = true;
            $this->step = 'identify';
            $this->persist();

            return;
        }

        try {
            $result = $service->place(
                $this->kiosk(),
                $this->orderCart(),
                $method,
                $cardType,
                $this->buyer(),
                $this->consumption,
                $this->netTotal(),
                couponId: $this->coupon['id'] ?? null,
            );
        } catch (CouponException $e) {
            $this->dropCoupon($e->getMessage());
            $this->step = 'review';
            $this->persist();

            return;
        } catch (KioskOrderException|OrderPlacementException|InsufficientStockException $e) {
            $this->error = $e->getMessage();
            $this->step = 'payment';
            $this->persist();

            return;
        } catch (CheckoutPriceChanged) {
            $this->repriceCart();
            $this->error = 'O valor mudou. Confira o novo total.';
            $this->step = 'review';
            $this->persist();

            return;
        }

        $this->orderId = $result['order']->id;
        $this->pickupCode = $this->formatCode($result['order']);
        $this->paidVia = $method;
        $this->terminalReceived = false;

        if ($method === 'pix' && ! $result['on_terminal']) {
            $this->pix = ['copy_paste' => $result['pix']['copy_paste'] ?? null, 'expires_in' => (int) $this->kiosk()->pix_wait_seconds];
        }

        $this->step = match (true) {
            $result['on_terminal'] => 'card_wait',
            $method === 'pix' => 'pix_wait',
            default => 'counter_done',
        };
        $this->printTicketOnDevice();
        $this->persist();
    }

    /** Poll de 2 s nas esperas: decide o próximo passo pelo estado real do pedido. */
    public function poll(KioskOrderStatus $statuses): void
    {
        $order = $this->order();

        if (! $order || ! in_array($this->step, ['card_wait', 'card_cancel', 'pix_wait', 'pix_expired', 'failed', 'no_reply'], true)) {
            return;
        }

        $status = $statuses->for($order);
        $this->terminalReceived = (bool) ($status['received'] ?? false);

        if ($status['state'] === KioskOrderStatus::PAID) {
            $this->step = 'done';
            $this->printTicketOnDevice();
        } elseif ($this->step === 'card_cancel') {
            // Só sai com resultado: a máquina recusou/cancelou ou o atendente encerrou na conciliação.
            // Sem resposta ou em revisão, continua aqui: voltar ao início deixaria a cobrança para o próximo cliente.
            if ($status['state'] === KioskOrderStatus::CANCELLED) {
                $this->resetSession();

                return;
            }

            if ($status['state'] === KioskOrderStatus::DECLINED) {
                // O texto da cobrança é para o operador: o cliente recebe o nosso.
                $this->error = 'Pagamento cancelado.';
                $this->step = 'failed';
            }
        } elseif ($this->step === 'failed' && $this->cancelledByCustomer && $status['state'] === KioskOrderStatus::CANCELLED) {
            // O gerente encerrou a cobrança na conciliação: não há mais pedido para trocar de forma.
            $this->resetSession();

            return;
        } elseif ($status['state'] === KioskOrderStatus::DECLINED && in_array($this->step, ['card_wait', 'no_reply'], true)) {
            $this->error = $status['message'];
            $this->cancelledByCustomer = $status['cancelled'] ?? false;
            $this->step = 'failed';
        } elseif ($status['state'] === KioskOrderStatus::REVIEW && $this->step === 'card_wait') {
            $this->step = 'no_reply';
        } elseif ($status['state'] === KioskOrderStatus::CANCELLED && in_array($this->step, ['pix_wait', 'pix_expired'], true)) {
            $this->notice = $status['message'];
            $this->step = 'pix_expired';
        }

        $this->persist();
    }

    public function retryCard(string $cardType, KioskOrderService $service): void
    {
        // Toque duplo enquanto a nova cobrança já foi aberta: idempotente, sem 403.
        if ($this->step === 'card_wait' && $this->orderId !== null) {
            return;
        }

        abort_unless($this->step === 'failed', 403);

        try {
            $service->retryCard($this->requireOrder(), $cardType);
            $this->paidVia = $cardType === 'pix' ? 'pix' : 'card';
            $this->cancelledByCustomer = false;
            $this->terminalReceived = false;
            $this->error = null;
            $this->step = 'card_wait';
        } catch (KioskOrderException $e) {
            $this->error = $e->getMessage();
        }

        $this->persist();
    }

    public function switchToCounter(KioskOrderService $service): void
    {
        abort_unless($this->step === 'failed', 403);

        // Cobrança cancelada ainda sem retorno fica no pedido antigo (conciliação); no caixa vai um pedido limpo.
        if (($order = $this->order()) && $service->hasOpenChargeFor($order)) {
            // O pedido da sessão só muda se o novo for criado (estoque ou cupom podem faltar).
            $this->pay('counter');

            if ($this->step === 'counter_done') {
                $this->cancelledByCustomer = false;
                $this->persist();
            }

            return;
        }

        try {
            $service->switchToCounter($this->requireOrder());
            $this->paidVia = 'counter';
            $this->error = null;
            $this->step = 'counter_done';
            $this->printTicketOnDevice();
        } catch (KioskOrderException $e) {
            $this->error = $e->getMessage();
        }

        $this->persist();
    }

    /** Cartão não deu e o cliente prefere Pix: cancela o pedido antigo (estoque volta) e abre Pix em pedido novo. */
    public function payPixInstead(OrderService $orders, KioskOrderService $service): void
    {
        abort_unless(in_array($this->step, ['failed', 'pix_expired'], true), 403);
        // Antes de cancelar o pedido atual: cupom preso a outra forma não troca para Pix.
        abort_unless($this->coupon === null || in_array(Kiosk::METHOD_PIX, $this->payMethods(), true), 403);

        $order = $this->order();

        // Com maquininha, a troca fica no mesmo pedido (mesma senha, sem segurar estoque e cupom duas vezes).
        if ($this->step === 'failed' && $order && $service->pixOnTerminal($this->kiosk())) {
            $this->retryCard('pix', $service);

            return;
        }

        $this->releaseOrderForNewPayment($orders, $service);
        $this->step = 'payment';
        $this->pay('pix');
    }

    /** Desistiu do Pix ou do cartão que falhou: libera o pedido e volta à escolha da forma de pagamento. */
    public function chooseAnotherMethod(OrderService $orders, KioskOrderService $service): void
    {
        abort_unless(in_array($this->step, ['pix_wait', 'pix_expired', 'failed'], true), 403);

        $this->releaseOrderForNewPayment($orders, $service);
        $this->pix = [];
        $this->error = null;
        $this->notice = null;
        $this->step = 'payment';
        $this->persist();
    }

    /** QR vencido: cancela o pedido antigo e gera outro com o mesmo carrinho e a mesma senha. */
    public function newQr(OrderService $orders, KioskOrderService $service): void
    {
        abort_unless($this->step === 'pix_expired', 403);

        $old = $this->order();

        if ($old) {
            // Já cancelado pelo job/webhook ou pago numa corrida: o retorno não diz qual dos dois, então relê o pedido.
            $orders->cancelBySystem($old, 'Totem: QR Pix vencido', 'kiosk_pix_expired');
            $old->refresh();

            // Pago entre o QR vencer e o toque em "novo QR": nunca abrir outro pedido (cobrança dupla).
            if (in_array($old->status, Order::CONFIRMED_STATUSES, true) || $old->payments()->where('status', 'paid')->exists()) {
                $this->step = 'done';
                $this->printTicketOnDevice();
                $this->persist();

                return;
            }
        }

        $this->step = 'payment';
        $this->orderId = null;

        try {
            $result = $service->place(
                $this->kiosk(), $this->orderCart(), 'pix', null,
                $this->buyer(),
                $this->consumption, $this->netTotal(),
                ['code' => (int) $old?->pickup_code, 'date' => $old?->pickup_date?->toDateString()],
                $this->coupon['id'] ?? null,
            );
        } catch (CouponException $e) {
            $this->dropCoupon($e->getMessage());
            $this->step = 'review';
            $this->persist();

            return;
        } catch (CheckoutPriceChanged) {
            $this->repriceCart();
            $this->error = 'O valor mudou. Confira o novo total.';
            $this->step = 'review';
            $this->persist();

            return;
        } catch (KioskOrderException|OrderPlacementException|InsufficientStockException $e) {
            $this->error = $e->getMessage();
            $this->persist();

            return;
        }

        $this->orderId = $result['order']->id;
        $this->notice = null;

        // Maquininha vinculada depois do primeiro QR: a nova cobrança já vai para ela.
        if ($result['on_terminal']) {
            $this->pix = [];
            $this->step = 'card_wait';
        } else {
            $this->pix = ['copy_paste' => $result['pix']['copy_paste'] ?? null, 'expires_in' => (int) $this->kiosk()->pix_wait_seconds];
            $this->step = 'pix_wait';
        }
        $this->persist();
    }

    /** O tempo do QR na tela acabou: antes de oferecer novo QR, confere se já não foi pago. */
    public function pixTimeout(KioskOrderStatus $statuses): void
    {
        abort_unless($this->step === 'pix_wait', 403);

        $order = $this->order();

        if ($order && $statuses->for($order)['state'] === KioskOrderStatus::PAID) {
            $this->step = 'done';
            $this->printTicketOnDevice();
        } else {
            $this->step = 'pix_expired';
        }

        $this->persist();
    }

    /** Desistência: cartão vai para a conciliação (nunca "não pagou" sozinho); Pix cancela o pedido. */
    public function cancelPayment(OrderService $orders, KioskOrderService $service): void
    {
        abort_unless(in_array($this->step, ['card_wait', 'pix_wait', 'pix_expired', 'failed'], true), 403);

        $order = $this->order();

        // No cartão a cobrança pode continuar na tela da máquina: o totem pede para cancelar nela e espera.
        if ($order && $this->step === 'card_wait') {
            $this->removalFailed = ! $service->requestCardCancel($order);
            // Remoção aceita: o cliente já pode escolher outra forma. Recusada: fica preso até haver resultado.
            $this->cancelledByCustomer = ! $this->removalFailed;
            $this->error = null;
            $this->step = $this->removalFailed ? 'card_cancel' : 'failed';
            $this->persist();

            return;
        }

        if ($order) {
            $this->releaseOrderForNewPayment($orders, $service);
        }

        $this->resetSession();
    }

    /**
     * Sem resposta no prazo da tela (cliente foi embora ou a máquina travou): pede a remoção para o totem não ficar
     * preso. Aceita, a cobrança deixa de bloquear; recusada, vai para a conciliação e segue bloqueando. A tela ainda
     * confere por um minuto, porque a aprovação pode chegar atrasada.
     */
    public function cardNoReply(KioskOrderService $service): void
    {
        abort_unless($this->step === 'card_wait', 403);

        $order = $this->order();

        if ($order && ! $service->requestCardCancel($order)) {
            $service->markCardNoResponse($order);
        }

        $this->step = 'no_reply';
        $this->persist();
    }

    /** Cliente foi embora: pagamento que falhou ou QR vencido não fica segurando estoque, cupom e senha. */
    public function idleReset(OrderService $orders, KioskOrderService $service): void
    {
        if (in_array($this->step, ['failed', 'pix_expired'], true)) {
            $this->releaseOrderForNewPayment($orders, $service);
        }

        $this->resetSession();
    }

    public function resetSession(): void
    {
        $this->reset(['cart', 'consumption', 'orderId', 'pickupCode', 'lastKey', 'suggestionsShown', 'pix', 'paidVia', 'categoryId', 'sheetProductId', 'selections', 'name', 'cpf', 'error', 'notice', 'added', 'needCpf', 'lastQty', 'suggestionBaseQty', 'coupon', 'couponNotice', 'couponError', 'phone', 'removalFailed', 'cancelledByCustomer', 'terminalReceived', 'printed', 'printNotice', 'ticketFailed']);
        $this->identity = ['name' => '', 'cpf' => '', 'phone' => ''];
        $this->sheetQty = 1;
        $this->step = 'attract';

        app(KioskSessionStore::class)->clear($this->kiosk());
    }

    // ── Leitura para a tela ───────────────────────────────────────────────────

    #[Computed]
    public function categories(): array
    {
        return app(KioskCatalog::class)->categories($this->kiosk());
    }

    #[Computed]
    public function sheet(): ?array
    {
        return $this->sheetProductId ? app(KioskCatalog::class)->sheet($this->kiosk(), $this->sheetProductId) : null;
    }

    /** @return array<int, array<string, mixed>> até 3 produtos sugeridos que ainda não estão no carrinho */
    #[Computed]
    public function suggestionList(): array
    {
        return $this->suggestions();
    }

    /** Total a pagar (já com o cupom). */
    #[Computed]
    public function total(): float
    {
        return $this->netTotal();
    }

    #[Computed]
    public function subtotal(): float
    {
        return $this->cartTotal();
    }

    #[Computed]
    public function couponOffered(): bool
    {
        return app(KioskCoupon::class)->offeredBy($this->kiosk());
    }

    /** @return array<int, string> formas aptas agora que o cupom aplicado aceita */
    public function payMethods(): array
    {
        return app(KioskCoupon::class)->methodsFor($this->coupon['payment_method'] ?? null, $this->config()['methods']);
    }

    public function needsPhone(): bool
    {
        return (bool) ($this->coupon['needs_phone'] ?? false);
    }

    #[Computed]
    public function itemCount(): int
    {
        return (int) array_sum(array_column($this->cart, 'qty'));
    }

    #[Computed]
    public function hasOpenCharge(): bool
    {
        return app(KioskOrderService::class)->hasOpenCharge($this->kiosk());
    }

    #[Computed]
    public function config(): array
    {
        return app(KioskConfigPayload::class)->for($this->kiosk());
    }

    /** "11h às 23h" (horário de hoje) para a atração; null quando a filial não tem horário. */
    #[Computed]
    public function hours(): ?string
    {
        $branch = \App\Models\Branch::withoutGlobalScopes()
            ->where('company_id', $this->kiosk()->company_id)
            ->find($this->kiosk()->branch_id);

        $day = $branch?->hoursForDay((int) now(config('app.timezone'))->format('w'));

        if (! $day || ! $day['opens_at'] || ! $day['closes_at']) {
            return null;
        }

        $fmt = function (string $time): string {
            $t = \Illuminate\Support\Carbon::parse($time);

            return $t->format('i') === '00' ? $t->format('G').'h' : $t->format('G\\hi');
        };

        if (str_starts_with((string) $day['opens_at'], '00:00') && str_starts_with((string) $day['closes_at'], '23:59')) {
            return 'aberto 24 horas';
        }

        return $fmt((string) $day['opens_at']).' às '.$fmt((string) $day['closes_at']);
    }

    #[Computed]
    public function themeVariables(): array
    {
        return app(KioskTheme::class)->variables($this->company(), $this->kiosk());
    }

    public function render(): View
    {
        return view('livewire.kiosk.kiosk-app', [
            'kiosk' => $this->kiosk(),
            'company' => $this->company(),
        ]);
    }

    // ── Internos ──────────────────────────────────────────────────────────────

    private function addLine(int $productId, int $qty, array $selections): void
    {
        try {
            $line = app(KioskCatalog::class)->line($this->kiosk(), $productId, $qty, $selections);
        } catch (OrderPlacementException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $key = md5($line['product_id'].'|'.json_encode($line['options']));

        if (isset($this->cart[$key])) {
            $merged = min(99, (int) $this->cart[$key]['qty'] + $line['qty']);
            $line['qty'] = $merged;
            $line['subtotal'] = round($line['unit'] * $merged, 2);
        }

        $this->cart[$key] = $line;
        $this->recheckCoupon();
        $this->lastKey = $key;
        $this->lastQty = (int) $qty;

        // Produto com opções (veio da folha) + after_add=confirm: diálogo com os caminhos claros.
        // Produto sem opções, sugestão ou after_add=snack: só a faixa com "Desfazer".
        $fromSheet = $this->sheetProductId === $productId;

        if ($fromSheet && $this->kiosk()->after_add !== 'snack' && $this->step === 'menu') {
            $this->added = ['name' => $line['name'], 'qty' => (int) $qty, 'summary' => (string) ($line['summary'] ?? '')];
            $this->notice = null;
        } else {
            $this->added = null;
            $this->notice = $line['name'].' adicionado ao pedido';
        }

        $this->closeSheet();
        $this->persist();
        $this->dispatch('kiosk-added');
    }

    /** @return array<int, array<string, mixed>> */
    private function suggestions(): array
    {
        $inCart = array_column($this->cart, 'product_id');

        return collect($this->categories())
            ->flatMap(fn ($category) => $category['products'])
            ->filter(fn ($product) => $product['suggest'] && ! in_array($product['id'], $inCart, true))
            ->take(3)
            ->values()
            ->all();
    }

    /** Preço mudou entre o carrinho e o pagamento: recota cada linha no servidor e tira o que saiu de venda. */
    private function repriceCart(): void
    {
        $catalog = app(KioskCatalog::class);
        $fresh = [];

        foreach ($this->cart as $key => $line) {
            $selections = [];

            foreach ($line['options'] as $groupId => $group) {
                foreach ($group['selections'] ?? [] as $optionId => $selection) {
                    $selections[$groupId][$optionId] = (int) ($selection['qty'] ?? 0);
                }
            }

            try {
                $fresh[$key] = $catalog->line($this->kiosk(), (int) $line['product_id'], (int) $line['qty'], $selections);
            } catch (OrderPlacementException) {
                // Saiu de venda ou mudou a regra de opções: a linha cai e o cliente vê o carrinho atualizado.
            }
        }

        $this->cart = $fresh;
        $this->recheckCoupon();
    }

    private function assertCartEditable(): void
    {
        abort_unless(in_array($this->step, ['menu', 'review', 'suggestions'], true), 403);
    }

    private function asksIdentity(): bool
    {
        return $this->kiosk()->ask_name || $this->kiosk()->ask_cpf || $this->needCpf;
    }

    /** @return array{name: ?string, cpf: ?string, phone: ?string} */
    private function buyer(): array
    {
        return [
            'name' => $this->identity['name'] ?? null,
            'cpf' => $this->identity['cpf'] ?? null,
            'phone' => $this->needsPhone() ? ($this->identity['phone'] ?? null) : null,
        ];
    }

    /**
     * Cupom digitado ou conferido pelo cliente. Só os erros contam no limite de tentativas do totem
     * (mesma proteção do chat contra adivinhar código).
     */
    private function quoteCoupon(string $code, #[\SensitiveParameter] ?string $phone = null): ?array
    {
        $failKey = 'kiosk-coupon-fail:'.$this->kiosk()->id;

        if (RateLimiter::tooManyAttempts($failKey, 10)) {
            $this->couponError = 'Muitas tentativas de cupom. Aguarde alguns minutos.';

            return null;
        }

        try {
            return app(KioskCoupon::class)->quote($this->kiosk(), $code, $this->cart, $this->config()['methods'], $phone);
        } catch (CouponException $e) {
            RateLimiter::hit($failKey, 600);
            $this->couponError = $e->getMessage();

            return null;
        }
    }

    /** O carrinho mudou: recalcula o desconto ou tira o cupom dizendo o motivo. */
    private function recheckCoupon(): void
    {
        if ($this->coupon === null) {
            return;
        }

        unset($this->total, $this->subtotal);

        if ($this->cart === []) {
            $this->coupon = null;

            return;
        }

        try {
            $this->coupon = app(KioskCoupon::class)->quote($this->kiosk(), $this->coupon['code'], $this->cart, $this->config()['methods']);
        } catch (CouponException $e) {
            $this->dropCoupon($e->getMessage());
        }
    }

    private function dropCoupon(string $reason): void
    {
        $this->couponNotice = 'Cupom '.($this->coupon['code'] ?? '').' removido: '.$reason;
        $this->coupon = null;
        unset($this->total);
    }

    /** O carrinho que vai ao OrderService: só product_id, qty e opções — preço nunca vai. */
    private function orderCart(): array
    {
        $cart = [];

        foreach ($this->cart as $key => $line) {
            $cart[$key] = ['product_id' => $line['product_id'], 'qty' => $line['qty'], 'options' => $line['options']];
        }

        return $cart;
    }

    private function cartTotal(): float
    {
        return round((float) array_sum(array_column($this->cart, 'subtotal')), 2);
    }

    private function netTotal(): float
    {
        return round(max(0, $this->cartTotal() - (float) ($this->coupon['discount'] ?? 0)), 2);
    }

    private function order(): ?Order
    {
        if (! $this->orderId) {
            return null;
        }

        // O pedido é do totem e recente: id forjado de outro totem/empresa não resolve (404 lógico).
        return Order::withoutGlobalScopes()
            ->where('company_id', $this->kiosk()->company_id)
            ->where('kiosk_id', $this->kiosk()->id)
            ->where('channel', OrderChannel::Totem->value)
            ->where('created_at', '>=', now()->subMinutes((int) config('kiosk.expiration.order_view_minutes', 30)))
            ->find($this->orderId);
    }

    private function requireOrder(): Order
    {
        return $this->order() ?? throw new KioskOrderException('Pedido não encontrado.');
    }

    /**
     * Busca o pedido da cobrança a encerrar pelo atendente (PIN já validado): sem limite de 30 min para nunca
     * deixar o totem preso após uma ausência longa do atendente.
     */
    private function orderForAttendantRelease(KioskOrderService $service): ?Order
    {
        if ($this->orderId) {
            $order = Order::withoutGlobalScopes()
                ->where('company_id', $this->kiosk()->company_id)
                ->where('kiosk_id', $this->kiosk()->id)
                ->where('channel', OrderChannel::Totem->value)
                ->find($this->orderId);

            if ($order) {
                return $order;
            }
        }

        return $service->openChargeOrderFor($this->kiosk());
    }

    private function releaseOrderForNewPayment(OrderService $orders, KioskOrderService $service): void
    {
        $order = $this->order();

        if ($order && ! $service->hasOpenChargeFor($order)) {
            $orders->cancelBySystem($order, 'Totem: cliente trocou a forma de pagamento', 'kiosk_switched');
        }

        $this->orderId = null;
    }

    private function formatCode(Order $order): string
    {
        return \App\Services\Kiosk\PickupCodeGenerator::format((int) $order->pickup_code);
    }

    private function kiosk(): Kiosk
    {
        return app('current.kiosk');
    }

    private function company(): \App\Models\Company
    {
        return app('current.company');
    }

    private function persist(): void
    {
        app(KioskSessionStore::class)->save($this->kiosk(), [
            'step' => $this->step,
            'cart' => $this->cart,
            'consumption' => $this->consumption,
            'orderId' => $this->orderId,
            'pickupCode' => $this->pickupCode,
            'suggestionsShown' => $this->suggestionsShown,
            'pix' => $this->pix,
            'identity' => $this->identity,
            'paidVia' => $this->paidVia,
            'categoryId' => $this->categoryId,
            'coupon' => $this->coupon,
            'removalFailed' => $this->removalFailed,
            'cancelledByCustomer' => $this->cancelledByCustomer,
        ]);
    }
}
