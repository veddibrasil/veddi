<?php

namespace App\Livewire\Admin\Kiosks;

use App\Models\Branch;
use App\Models\Kiosk;
use App\Models\PaymentTerminal;
use App\Services\Kiosk\KioskConfigPayload;
use App\Services\Kiosk\KioskPairingService;
use App\Services\Kiosk\KioskTheme;
use App\Services\Kiosk\QueueBoard;
use App\Services\Order\MenuCache;
use App\Support\Modules\ModuleAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Totens da empresa: cadastro, formas de pagamento, maquininha, pareamento do aparelho e
 * revogação. Só company_admin (rota com company.role). O código de pareamento aparece uma única vez.
 */
class Index extends Component
{
    use \App\Livewire\Admin\Concerns\EmbeddedInSetup;

    #[Locked]
    public ?int $editingId = null;

    public bool $showForm = false;

    public string $name = '';

    public ?int $branchId = null;

    /** @var array<int, string> */
    public array $methods = [Kiosk::METHOD_COUNTER];

    public ?int $terminalId = null;

    public string $printerMode = 'none';

    public string $fiscalPrint = 'ask';

    public int $idleResetSeconds = 60;

    public int $paymentWaitSeconds = 180;

    public int $pixWaitSeconds = 300;

    public int $maxOpenCounterOrders = 0;

    public ?string $maxOrderTotal = null;

    public bool $askConsumption = true;

    public bool $askName = true;

    public bool $askCpf = true;

    public bool $showSuggestions = true;

    /** Campo "Tem cupom?" na revisão do pedido no totem (usa os cupons da empresa). */
    public bool $showCoupon = false;

    /** Nota fiscal do totem (como o "Emitir nota" do PDV): desligada, o pedido fica "sem nota" no Controle de notas. */
    public bool $issueFiscalNote = true;

    /** Bloqueio do aparelho: tela cheia obrigatória e saída só pelo PIN do totem. */
    public bool $lockScreen = true;

    public string $welcomeMessage = '';

    public string $successMessage = '';

    public string $terminalHint = '';

    // Aparência do totem (layout): categorias, colunas, cantos, escala, aviso ao adicionar, modo baixo.
    public string $menuLayout = 'rail';

    public string $columns = 'auto';

    public string $cornerStyle = 'soft';

    public string $uiScale = '1.00';

    public string $afterAdd = 'confirm';

    public bool $lowMode = false;

    public string $pin = '';

    /** Código em claro: mostrado uma vez e descartado ao fechar. */
    #[Locked]
    public ?string $issuedCode = null;

    #[Locked]
    public ?int $issuedFor = null;

    #[Locked]
    public ?string $flash = null;

    public function mount(?int $initialBranchId = null): void
    {
        $this->authorizeAdmin();
        $this->branchId = ($initialBranchId ? $this->branches->firstWhere('id', $initialBranchId)?->id : null)
            ?? $this->branches->first()?->id;
    }

    #[Computed]
    public function company(): \App\Models\Company
    {
        return app('current.company');
    }

    #[Computed]
    public function kiosks(): Collection
    {
        return Kiosk::query()->with(['branch', 'paymentTerminal'])->orderBy('name')->get();
    }

    #[Computed]
    public function branches(): Collection
    {
        // Só filiais com o módulo Totem contratado.
        return Branch::query()
            ->whereIn('id', app(ModuleAccess::class)->branchesWith($this->company, 'kiosk')->pluck('id'))
            ->orderBy('name')
            ->get();
    }

    /** Filiais que têm totem: cada uma tem o seu painel de senhas (TV). */
    #[Computed]
    public function boardBranches(): Collection
    {
        return Branch::query()
            ->whereIn('id', $this->kiosks->pluck('branch_id')->unique())
            ->orderBy('name')
            ->get()
            ->each(fn (Branch $branch) => $branch->setAttribute('board_url', QueueBoard::url($branch)));
    }

    /** Endereços que o lojista digita no aparelho: o totem e o pareamento. */
    #[Computed]
    public function totemUrl(): string
    {
        return route('kiosk.app');
    }

    #[Computed]
    public function pairUrl(): string
    {
        return route('kiosk.pair');
    }

    /** Maquininhas ativas da filial escolhida, livres ou já deste totem. */
    #[Computed]
    public function terminals(): Collection
    {
        if (! $this->branchId) {
            return collect();
        }

        $taken = Kiosk::withTrashed()->whereNotNull('payment_terminal_id')->when($this->editingId, fn ($q) => $q->whereKeyNot($this->editingId))->pluck('payment_terminal_id');

        return PaymentTerminal::query()
            ->where('branch_id', $this->branchId)
            ->where('status', PaymentTerminal::STATUS_ACTIVE)
            ->whereNotIn('id', $taken)
            ->orderBy('name')
            ->get();
    }

    /**
     * Situação fiscal da filial escolhida: o totem emite pela NFC-e automática dela (a mesma regra do PDV).
     * 'off' = sem configuração fiscal ativa, 'manual' = ativa mas sem emissão automática, 'auto' = automática ligada.
     */
    #[Computed]
    public function branchFiscal(): string
    {
        if (! $this->branchId || ! $this->company->canUseFiscalNotes()) {
            return 'off';
        }

        $config = app(\App\Services\Fiscal\FiscalConfigResolver::class)->forBranch($this->company, $this->branchId);

        return match (true) {
            ! $config?->enabled => 'off',
            $config->autoIssueActive() => 'auto',
            default => 'manual',
        };
    }

    /** Nenhuma filial com o módulo tem vaga. */
    #[Computed]
    public function limitReached(): bool
    {
        return $this->branches->every(fn (Branch $branch) => $this->branchIsFull($branch->id));
    }

    private function branchIsFull(int $branchId): bool
    {
        return $this->kiosks->where('branch_id', $branchId)->reject(fn (Kiosk $kiosk) => $kiosk->id === $this->editingId)->count()
            >= $this->company->kioskLimit();
    }

    /** @return array<int, array{0: string, 1: float, 2: float}> contraste das cores da empresa no totem */
    #[Computed]
    public function themeChecks(): array
    {
        return app(KioskTheme::class)->checks($this->company);
    }

    /** A maquininha é da filial: trocar de filial descarta a escolha anterior. */
    public function updatedBranchId(): void
    {
        $this->terminalId = null;
        $this->resetErrorBag('terminalId');
    }

    public function create(): void
    {
        $this->authorizeAdmin();
        $this->flash = null;

        if (! $this->company->canUseKiosk()) {
            $this->flash = 'Ative o módulo Totem para cadastrar totens.';

            return;
        }

        if ($this->limitReached) {
            $this->flash = 'Limite de totens por filial atingido ('.$this->company->kioskLimit().'). Fale com o suporte para ampliar.';

            return;
        }

        $this->resetForm();
        $this->showForm = true;
        $this->scrollToForm();
    }

    public function edit(int $id): void
    {
        $this->authorizeAdmin();
        $kiosk = Kiosk::findOrFail($id);

        $this->editingId = $kiosk->id;
        $this->name = $kiosk->name;
        $this->branchId = $kiosk->branch_id;
        $this->methods = $kiosk->payment_methods ?? [];
        $this->terminalId = $kiosk->payment_terminal_id;
        $this->printerMode = $kiosk->printer_mode;
        $this->fiscalPrint = $kiosk->fiscal_print ?: 'ask';
        $this->idleResetSeconds = $kiosk->idle_reset_seconds;
        $this->paymentWaitSeconds = $kiosk->payment_wait_seconds;
        $this->pixWaitSeconds = $kiosk->pix_wait_seconds;
        $this->maxOpenCounterOrders = $kiosk->max_open_counter_orders;
        $this->maxOrderTotal = $kiosk->max_order_total !== null ? number_format((float) $kiosk->max_order_total, 2, ',', '') : null;
        $this->askConsumption = $kiosk->ask_consumption;
        $this->askName = $kiosk->ask_name;
        $this->askCpf = $kiosk->ask_cpf;
        $this->showSuggestions = $kiosk->show_suggestions;
        $this->showCoupon = (bool) $kiosk->show_coupon;
        $this->issueFiscalNote = $kiosk->issue_fiscal_note;
        $this->lockScreen = $kiosk->lock_screen;
        $this->welcomeMessage = (string) $kiosk->welcome_message;
        $this->successMessage = (string) $kiosk->success_message;
        $this->terminalHint = (string) $kiosk->terminal_hint;
        $this->menuLayout = $kiosk->menu_layout ?: 'rail';
        $this->columns = $kiosk->columns ? (string) $kiosk->columns : 'auto';
        $this->cornerStyle = $kiosk->corner_style ?: 'soft';
        $this->uiScale = number_format((float) ($kiosk->ui_scale ?: 1), 2, '.', '');
        $this->afterAdd = $kiosk->after_add ?: 'confirm';
        $this->lowMode = (bool) $kiosk->low_mode;
        $this->pin = '';
        $this->showForm = true;
        $this->scrollToForm();
    }

    public function save(): void
    {
        $this->authorizeAdmin();

        $data = $this->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'branchId' => ['required', 'integer'],
            'methods' => ['required', 'array', 'min:1'],
            'methods.*' => ['in:'.implode(',', Kiosk::METHODS)],
            'terminalId' => ['nullable', 'integer'],
            'printerMode' => ['required', 'in:'.implode(',', Kiosk::PRINTER_MODES)],
            'fiscalPrint' => ['required', 'in:'.implode(',', Kiosk::FISCAL_PRINT_MODES)],
            'idleResetSeconds' => ['required', 'integer', 'min:30', 'max:600'],
            'paymentWaitSeconds' => ['required', 'integer', 'min:60', 'max:600'],
            'pixWaitSeconds' => ['required', 'integer', 'min:60', 'max:900'],
            'maxOpenCounterOrders' => ['required', 'integer', 'min:0', 'max:200'],
            'maxOrderTotal' => ['nullable', 'regex:/^\d{1,6}([.,]\d{1,2})?$/'],
            'welcomeMessage' => ['nullable', 'string', 'max:120'],
            'successMessage' => ['nullable', 'string', 'max:120'],
            'terminalHint' => ['nullable', 'string', 'max:60'],
            'menuLayout' => ['required', 'in:rail,tabs'],
            'columns' => ['required', 'in:auto,2,3,4,5'],
            'cornerStyle' => ['required', 'in:soft,sharp,round'],
            'uiScale' => ['required', 'in:0.80,1.00,1.20,1.40'],
            'afterAdd' => ['required', 'in:confirm,snack'],
            'pin' => ['nullable', 'regex:/^\d{'.config('kiosk.pin.length').'}$/'],
        ], [
            'methods.required' => 'Escolha ao menos uma forma de pagamento.',
            'pin.regex' => 'O PIN precisa ter '.config('kiosk.pin.length').' números.',
            'maxOrderTotal.regex' => 'Informe um valor válido, como 250,00.',
        ]);

        $branch = Branch::query()->where('active', true)->find($data['branchId']);

        if (! $branch) {
            $this->addError('branchId', 'Filial inválida.');

            return;
        }

        if (! $branch->hasModule('kiosk')) {
            $this->addError('branchId', 'O módulo Totem não está ativo nesta filial.');

            return;
        }

        // O PIN é a única saída do aparelho travado: sem ele ninguém faz manutenção sem apagar o app.
        $hasPin = filled($data['pin']) || ($this->editingId && Kiosk::whereKey($this->editingId)->whereNotNull('admin_pin_hash')->exists());

        if ($this->lockScreen && ! $hasPin) {
            $this->addError('pin', 'Defina o PIN: com o bloqueio ligado ele é a senha para sair do totem.');

            return;
        }

        // Cancelamento feito na maquininha pode não avisar o sistema: o PIN é como o atendente libera o aparelho.
        if ($data['terminalId'] && array_intersect($data['methods'], [Kiosk::METHOD_CARD, Kiosk::METHOD_PIX]) && ! $hasPin) {
            $this->addError('pin', 'Defina o PIN: com a maquininha, é com ele que o atendente libera o totem depois de um cancelamento.');

            return;
        }

        if (in_array(Kiosk::METHOD_CARD, $data['methods'], true) && ! $branch->hasModule('pdv')) {
            $this->addError('methods', 'Cartão no totem usa a maquininha do módulo PDV: ative o PDV ou desmarque o cartão.');

            return;
        }

        if (in_array(Kiosk::METHOD_PIX, $data['methods'], true) && ! $data['terminalId'] && ! KioskConfigPayload::branchCanChargePix($branch)) {
            $this->addError('methods', 'Pix na tela usa o telefone da filial como contato da cobrança: cadastre o telefone da filial (com DDD), escolha a maquininha ou desmarque o Pix.');

            return;
        }

        $terminal = null;

        if ($data['terminalId'] && ! $branch->hasModule('pdv')) {
            $this->addError('terminalId', 'A maquininha do totem exige o módulo PDV.');

            return;
        }

        if ($data['terminalId']) {
            $terminal = $this->terminals->firstWhere('id', $data['terminalId']);

            if (! $terminal) {
                $this->addError('terminalId', 'Esta maquininha não está disponível para esta filial.');

                return;
            }
        }

        if (in_array(Kiosk::METHOD_CARD, $data['methods'], true) && ! $terminal) {
            $this->addError('terminalId', 'Escolha a maquininha do totem para aceitar cartão.');

            return;
        }

        // Sem maquininha o "imprimir na maquininha" nunca sairia: o cliente ficaria sem senha em papel.
        if ($data['printerMode'] === 'smartpos' && ! $terminal) {
            $this->addError('terminalId', 'A impressão na maquininha precisa de uma maquininha no totem.');

            return;
        }

        $moves = ! $this->editingId || Kiosk::findOrFail($this->editingId)->branch_id !== $branch->id;

        if ($moves && $this->branchIsFull($branch->id)) {
            $this->addError('name', 'Não é possível cadastrar mais totens nesta filial.');

            return;
        }

        $attributes = [
            'name' => trim($data['name']),
            'branch_id' => $branch->id,
            'payment_methods' => array_values(array_unique($data['methods'])),
            'payment_terminal_id' => $terminal?->id,
            'printer_mode' => $data['printerMode'],
            'fiscal_print' => $data['fiscalPrint'],
            'idle_reset_seconds' => $data['idleResetSeconds'],
            'payment_wait_seconds' => $data['paymentWaitSeconds'],
            'pix_wait_seconds' => $data['pixWaitSeconds'],
            'max_open_counter_orders' => $data['maxOpenCounterOrders'],
            'max_order_total' => filled($data['maxOrderTotal']) ? (float) str_replace(',', '.', $data['maxOrderTotal']) : null,
            'ask_consumption' => $this->askConsumption,
            'ask_name' => $this->askName,
            'ask_cpf' => $this->askCpf,
            'issue_fiscal_note' => $this->issueFiscalNote,
            'lock_screen' => $this->lockScreen,
            'show_suggestions' => $this->showSuggestions,
            'show_coupon' => $this->showCoupon,
            'welcome_message' => filled($data['welcomeMessage']) ? trim($data['welcomeMessage']) : null,
            'success_message' => filled($data['successMessage']) ? trim($data['successMessage']) : null,
            'terminal_hint' => filled($data['terminalHint']) ? trim($data['terminalHint']) : null,
            'menu_layout' => $data['menuLayout'],
            'columns' => $data['columns'] === 'auto' ? null : (int) $data['columns'],
            'corner_style' => $data['cornerStyle'],
            'ui_scale' => (float) $data['uiScale'],
            'after_add' => $data['afterAdd'],
            'low_mode' => $this->lowMode,
        ];

        $kiosk = $this->editingId ? Kiosk::findOrFail($this->editingId) : new Kiosk;
        $kiosk->fill($attributes);

        if ($data['pin'] !== '' && $data['pin'] !== null) {
            $kiosk->admin_pin_hash = Hash::make($data['pin']);
            $kiosk->pin_failed_attempts = 0;
            $kiosk->pin_locked_until = null;
        }

        $kiosk->save();

        // Trocar de filial muda o cardápio do aparelho.
        app(MenuCache::class)->forgetBranch($kiosk->branch_id, $kiosk->company_id);

        Log::channel('orders')->info('Totem: configuração salva', ['kiosk_id' => $kiosk->id, 'user_id' => auth()->id()]);

        $this->flash = 'Totem salvo.';
        $this->closeForm();
        unset($this->kiosks);
    }

    public function closeForm(): void
    {
        $this->showForm = false;
        $this->resetForm();
    }

    public function issueCode(int $id, KioskPairingService $pairing): void
    {
        $this->authorizeAdmin();
        $kiosk = Kiosk::findOrFail($id);

        if (! $kiosk->isActive() || ! app(ModuleAccess::class)->has((int) $kiosk->branch_id, 'kiosk')) {
            $this->flash = 'Ative o totem antes de parear.';

            return;
        }

        $this->issuedCode = $pairing->issueCode($kiosk, auth()->user());
        $this->issuedFor = $kiosk->id;
    }

    /** Cria (ou troca) o link do painel de senhas da filial; o link antigo para de funcionar na hora. */
    public function generateBoardLink(int $branchId): void
    {
        $this->authorizeAdmin();

        if (! app(ModuleAccess::class)->has($branchId, 'kiosk') || ! $this->kiosks->contains('branch_id', $branchId)) {
            $this->flash = 'Cadastre um totem nesta filial antes de criar o painel de senhas.';

            return;
        }

        $branch = Branch::query()->findOrFail($branchId);
        $branch->forceFill(['queue_display_token' => QueueBoard::newToken()])->save();

        Log::channel('orders')->info('Totem: link do painel de senhas gerado', ['branch_id' => $branch->id, 'user_id' => auth()->id()]);

        $this->flash = "Link do painel de senhas de {$branch->name} gerado. Abra-o na TV.";
        unset($this->boardBranches);
    }

    public function revokeBoardLink(int $branchId): void
    {
        $this->authorizeAdmin();

        $branch = Branch::query()->findOrFail($branchId);
        $branch->forceFill(['queue_display_token' => null])->save();

        Log::channel('orders')->info('Totem: link do painel de senhas desativado', ['branch_id' => $branch->id, 'user_id' => auth()->id()]);

        $this->flash = "Painel de senhas de {$branch->name} desativado. A TV deixa de mostrar as senhas.";
        unset($this->boardBranches);
    }

    public function dismissCode(): void
    {
        $this->issuedCode = null;
        $this->issuedFor = null;
    }

    public function revoke(int $id, KioskPairingService $pairing): void
    {
        $this->authorizeAdmin();
        $kiosk = Kiosk::findOrFail($id);

        $pairing->revoke($kiosk);
        $this->flash = "Aparelho de {$kiosk->name} desconectado.";
        unset($this->kiosks);
    }

    public function toggle(int $id, KioskPairingService $pairing): void
    {
        $this->authorizeAdmin();
        $kiosk = Kiosk::findOrFail($id);

        if ($kiosk->isActive()) {
            $kiosk->update(['status' => Kiosk::STATUS_DISABLED]);
            $pairing->revoke($kiosk);
        } elseif (app(ModuleAccess::class)->has((int) $kiosk->branch_id, 'kiosk')) {
            $kiosk->update(['status' => Kiosk::STATUS_ACTIVE]);
        } else {
            $this->flash = 'Ative o módulo Totem na filial deste totem antes de religá-lo.';
        }

        unset($this->kiosks);
    }

    /** Totem com pedidos não se apaga (histórico fiscal e de caixa): só desativa. */
    public function remove(int $id, KioskPairingService $pairing): void
    {
        $this->authorizeAdmin();
        $kiosk = Kiosk::findOrFail($id);

        if ($kiosk->orders()->exists()) {
            $this->flash = 'Este totem já tem pedidos: desative-o em vez de excluir.';

            return;
        }

        $pairing->revoke($kiosk);
        // A maquininha é única por totem (unique) e o seletor considera os excluídos: solta para poder usar em outro.
        $kiosk->forceFill(['payment_terminal_id' => null])->save();
        $kiosk->delete();
        unset($this->kiosks);
    }

    public function render()
    {
        return view('livewire.admin.kiosks.index')->layout('layouts.app', ['title' => 'Totens']);
    }

    /** O formulário abre abaixo da lista: leva a tela até ele para não parecer que nada aconteceu. */
    private function scrollToForm(): void
    {
        $this->js("setTimeout(() => document.getElementById('kiosk-form')?.scrollIntoView({ behavior: 'smooth', block: 'start' }), 60)");
    }

    private function resetForm(): void
    {
        $this->reset(['editingId', 'name', 'terminalId', 'maxOrderTotal', 'welcomeMessage', 'successMessage', 'terminalHint', 'pin']);
        $this->fiscalPrint = 'ask';
        $this->menuLayout = 'rail';
        $this->columns = 'auto';
        $this->cornerStyle = 'soft';
        $this->uiScale = '1.00';
        $this->afterAdd = 'confirm';
        $this->lowMode = false;
        $this->showCoupon = false;
        $this->branchId = $this->branches->first()?->id;
        $this->methods = [Kiosk::METHOD_COUNTER];
        $this->printerMode = 'none';
        $this->idleResetSeconds = 60;
        $this->paymentWaitSeconds = 180;
        $this->pixWaitSeconds = 300;
        $this->maxOpenCounterOrders = 0;
        $this->askConsumption = $this->askName = $this->askCpf = $this->showSuggestions = true;
        $this->issueFiscalNote = true;
        $this->lockScreen = true;
        $this->resetErrorBag();
    }

    private function authorizeAdmin(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;

        abort_unless($company && auth()->user()?->isCompanyAdmin($company), 403);
    }
}
