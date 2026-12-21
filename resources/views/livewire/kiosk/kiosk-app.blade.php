@php
    $money = fn ($value) => 'R$ '.number_format((float) $value, 2, ',', '.');
    $vars = collect($this->themeVariables)->map(fn ($value, $name) => "{$name}:{$value}")->implode(';');
    $initial = mb_strtoupper(mb_substr($company->name, 0, 1));

    // Etapa do progresso (1 a 5). Telas de espera/falha do pagamento contam como "Pagamento".
    $stepNumber = match ($step) {
        'menu', 'suggestions' => 1,
        'review' => 2,
        'identify' => 3,
        'payment', 'card_wait', 'card_cancel', 'pix_wait', 'pix_expired', 'failed', 'no_reply' => 4,
        default => 0,
    };
    $stepLabels = ['Pedido', 'Revisão', 'Seus dados', 'Pagamento', 'Senha'];
    $withTopbar = ! in_array($step, ['attract', 'done', 'counter_done', 'closed', 'admin_pin', 'admin'], true);
    $withRestart = ! in_array($step, ['card_wait', 'card_cancel', 'pix_wait', 'pix_expired', 'failed', 'no_reply'], true);
    $screenKey = in_array($step, ['menu', 'suggestions'], true) ? 'menu' : $step;

    // Foto do produto: imagem real ou, sem foto, a inicial sobre a cor da marca.
    $photo = function (?string $url, string $name) {
        $inner = $url ? '<img src="'.e($url).'" alt="" loading="lazy">' : '<b>'.e(mb_strtoupper(mb_substr($name, 0, 1))).'</b>';

        return new \Illuminate\Support\HtmlString('<div class="k-photo" aria-hidden="true">'.$inner.'</div>');
    };

    $svg = fn (string $inner, string $extra = '') => new \Illuminate\Support\HtmlString('<svg viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" '.$extra.'>'.$inner.'</svg>');
    $icon = [
        'eat' => $svg('<path d="M18 8v18a6 6 0 0 0 12 0V8M24 8v48M46 8c-8 4-10 14-10 22h10v26"/>'),
        'bag' => $svg('<path d="M12 20h40l-3 38H15z"/><path d="M22 20v-4a10 10 0 0 1 20 0v4"/>'),
        'card' => $svg('<rect x="6" y="14" width="52" height="36" rx="6"/><path d="M6 26h52M14 40h14"/>'),
        'pix' => $svg('<rect x="8" y="8" width="18" height="18" rx="3"/><rect x="38" y="8" width="18" height="18" rx="3"/><rect x="8" y="38" width="18" height="18" rx="3"/><path d="M38 38h6v6h-6zM50 44v12M38 52h8"/>'),
        'cash' => $svg('<path d="M14 6h36v52l-6-4-6 4-6-4-6 4-6-4-6 4z"/><path d="M22 20h20M22 30h20M22 40h12"/>'),
    ];

    $logoMark = fn () => new \Illuminate\Support\HtmlString(
        $company->logo_url
            ? '<img src="'.e($company->logo_url).'" alt="">'
            : '<i aria-hidden="true">'.e($initial).'</i>'
    );

    $skipIdentity = ! $needCpf;
@endphp

<div class="kiosk {{ $kiosk->menu_layout === 'tabs' ? 'tabs' : '' }} {{ $kiosk->low_mode ? 'low' : '' }}"
     style="{{ $vars }}"
     x-data="kioskShell({{ max(30, (int) $kiosk->idle_reset_seconds) }}, {{ $kiosk->lock_screen ? 'true' : 'false' }}, {{ config('kiosk.require_install') ? 'true' : 'false' }})"
     data-step="{{ $step }}"
     @kiosk-print.window="window.kioskPrinter.print($event.detail).then((ok) => $wire.printResult($event.detail.document, ok))">

    <div class="k-lowtop" aria-hidden="true"><span>Modo acessível<br>Tudo o que você toca fica ao alcance da mão</span></div>

    @switch($step)

        {{-- T0 Atração --}}
        @case('attract')
            <div class="k-screen attract" wire:key="screen-attract">
                <div class="blob" aria-hidden="true" style="width:520px;height:520px;right:-140px;top:-160px;background:var(--k-primary)"></div>
                <div class="blob" aria-hidden="true" style="width:380px;height:380px;left:-100px;bottom:-140px;background:var(--k-hi)"></div>
                <h1 class="k-title">{{ $kiosk->welcome_message ?: 'Peça aqui, sem fila' }}</h1>
                @if ($company->tagline)<p>{{ $company->tagline }}</p>@endif
                <button type="button" class="k-btn pri go" wire:click="start">Toque para começar</button>
                <div class="foot">
                    <span>{{ $this->hours ? 'Hoje: '.$this->hours : '' }}</span>
                    {{-- Toque longo (3 s) no logo abre o menu administrativo (PIN validado no servidor). --}}
                    <button type="button" class="k-logo" x-data="kioskLongPress()" @pointerdown="down()" @pointerup="up()" @pointerleave="up()" @pointercancel="up()" aria-label="Logo da loja">{{ $logoMark() }}<span>{{ $company->name }}</span></button>
                </div>
            </div>
            @break

        @case('closed')
            <div class="k-screen attract" wire:key="screen-closed">
                <div class="blob" aria-hidden="true" style="width:520px;height:520px;right:-140px;top:-160px;background:var(--k-primary)"></div>
                <h1 class="k-title">Fora do ar no momento</h1>
                <p>Estamos fechados ou sem forma de pagamento disponível. Faça seu pedido no caixa.</p>
                <button type="button" class="k-btn pri go" wire:click="restart">Voltar</button>
            </div>
            @break

        {{-- Menu administrativo --}}
        @case('admin_pin')
            <div class="k-screen k-admin" wire:key="screen-admin-pin" x-data="kioskKeyboard('pin', 'pin', '')" @kiosk-pin-reset.window="value = ''">
                <div class="k-center" style="gap:20px">
                    <h1 class="k-title" style="font-size:44px">Digite o PIN</h1>
                    <div class="dots" role="img" x-bind:aria-label="value.length + ' de 6 dígitos'">
                        <template x-for="i in 6" :key="i"><i :class="{ f: i <= value.length }"></i></template>
                    </div>
                    <div class="k-err" role="alert">{{ $error }}&nbsp;</div>
                </div>
                <div class="k-kb num" role="group" aria-label="Teclado numérico">
                    <template x-for="(row, i) in rows.pin.slice(0, 3)" :key="i">
                        <div class="kr"><template x-for="k in row" :key="k"><button type="button" class="k-key" x-text="k" @click="press(k)"></button></template></div>
                    </template>
                    <div class="kr">
                        <button type="button" class="k-key" aria-label="Apagar" @click="back()">⌫</button>
                        <button type="button" class="k-key" @click="press('0')">0</button>
                        <button type="button" class="k-key act" wire:click="verifyPin">OK</button>
                    </div>
                </div>
                <div class="k-foot"><button type="button" class="k-btn" wire:click="restart">Cancelar</button></div>
            </div>
            @break

        @case('admin')
            <div class="k-screen k-admin" wire:key="screen-admin">
                <header class="k-top">
                    <div class="k-logo" style="color:#fff">Menu administrativo</div>
                    <button type="button" class="k-btn sm" wire:click="restart">Sair</button>
                </header>
                <div style="padding:24px 40px;flex:1;overflow:auto">
                    <div class="row"><span>Totem</span><span>{{ $kiosk->name }}</span></div>
                    <div class="row"><span>Filial aberta</span><span>{{ $this->config['open'] ? 'sim' : 'não' }}</span></div>
                    <div class="row"><span>Formas ativas</span><span>{{ implode(', ', $this->config['methods']) ?: 'nenhuma' }}</span></div>
                    <div class="row"><span>Impressão</span><span>{{ ['none' => 'só na tela', 'device' => 'impressora do aparelho', 'smartpos' => 'maquininha'][$kiosk->printer_mode] ?? $kiosk->printer_mode }}</span></div>
                    <div class="row"><span>Versão do app</span><span>{{ $kiosk->app_version ?: '—' }}</span></div>
                    <div class="row"><span>Nota fiscal</span><span>{{ $kiosk->issue_fiscal_note ? 'ligada' : 'desligada' }}</span></div>
                    <div class="row"><span>Bloqueio do aparelho</span><span x-text="!lockOn ? 'desligado' : (maintenance ? 'liberado para manutenção' : (mode === 'fullscreen' ? 'tela cheia' : (mode === 'standalone' ? 'app instalado' : 'sem tela cheia')))"></span></div>
                    @if ($kiosk->printer_mode === 'device')
                        {{-- Escolha guardada no aparelho (localStorage): cada totem tem a sua impressora. --}}
                        <div x-data="kioskPrinterSetup()" wire:ignore style="margin-top:18px">
                            <div class="row"><span>Impressora deste aparelho</span><span x-text="label"></span></div>
                            <div class="k-row" style="margin-top:14px;justify-content:flex-start">
                                <button type="button" class="k-btn sm" x-show="usbSupported" @click="connectUsb()">Conectar impressora USB</button>
                                <button type="button" class="k-btn sm" @click="useAuto()">Automática</button>
                                <button type="button" class="k-btn sm" @click="useQz()">Escolher no QZ Tray</button>
                                <button type="button" class="k-btn sm" @click="useSystem()">Usar impressora do sistema</button>
                                <button type="button" class="k-btn sm pri" @click="$wire.adminPrintTest()">Imprimir teste</button>
                            </div>
                            <div class="k-row" style="margin-top:14px;justify-content:flex-start;flex-wrap:wrap" x-show="qzPrinters.length" x-cloak>
                                <template x-for="name in qzPrinters" :key="name"><button type="button" class="k-btn sm" x-text="name" @click="chooseQz(name)"></button></template>
                            </div>
                            <p class="k-muted" style="margin-top:10px;font-size:24px;color:#c9d0e6" x-text="hint"></p>
                        </div>
                    @endif
                    @if ($notice)<p class="k-note" role="status" style="margin-top:18px">{{ $notice }}</p>@endif
                    <div class="k-row" style="margin-top:22px;justify-content:flex-start">
                        <button type="button" class="k-btn" wire:click="adminReloadMenu">Recarregar cardápio</button>
                        @if ($kiosk->lock_screen)
                            <button type="button" class="k-btn" x-show="!maintenance" wire:click="adminSuspendLock">Liberar o aparelho (10 min)</button>
                            <button type="button" class="k-btn pri" x-show="maintenance" x-cloak @click="endMaintenance()">Travar de novo</button>
                        @endif
                    </div>
                    @if ($kiosk->lock_screen)<p class="k-muted" style="margin-top:14px;font-size:24px;color:#c9d0e6">Liberado, o aparelho sai da tela cheia para você fechar ou desinstalar o app. Ao sair deste menu ele trava de novo.</p>@endif
                </div>
            </div>
            @break

        {{-- T1 Consumo --}}
        @case('consumption')
            <div class="k-screen" wire:key="screen-consumption">
                @include('livewire.kiosk.partials.topbar')
                <div class="k-center">
                    <h1 class="k-title">Onde você vai comer?</h1>
                    <div class="choice">
                        <button type="button" class="k-btn" wire:click="chooseConsumption('here')">{{ $icon['eat'] }}Comer aqui</button>
                        <button type="button" class="k-btn" wire:click="chooseConsumption('to_go')">{{ $icon['bag'] }}Para levar</button>
                    </div>
                </div>
            </div>
            @break

        {{-- T2 Cardápio · T3 folha · T4 sugestões --}}
        @case('menu')
        @case('suggestions')
            @php($categories = $this->categories)
            @php($activeId = $categoryId && collect($categories)->contains('id', $categoryId) ? $categoryId : ($categories[0]['id'] ?? null))
            <div class="k-screen" wire:key="screen-menu">
                @include('livewire.kiosk.partials.topbar')

                @if ($categories === [])
                    <div class="k-center">
                        <h1 class="k-title">Cardápio indisponível</h1>
                        <p class="k-big">Faça seu pedido no caixa.</p>
                    </div>
                @else
                    <div class="k-menu">
                        <nav class="k-rail" aria-label="Categorias">
                            @foreach ($categories as $category)
                                <button type="button" wire:key="cat-{{ $category['id'] }}" wire:click="selectCategory({{ $category['id'] }})" @if ($category['id'] === $activeId) aria-current="true" @endif>{{ $category['name'] }}</button>
                            @endforeach
                        </nav>
                        <main class="k-grid">
                            @foreach (collect($categories)->firstWhere('id', $activeId)['products'] ?? [] as $product)
                                @php($inOrder = collect($cart)->where('product_id', $product['id'])->sum('qty'))
                                <button type="button" class="k-card" wire:key="prod-{{ $product['id'] }}" wire:click="openProduct({{ $product['id'] }})" aria-label="{{ $product['name'] }}, {{ $money($product['price']) }}{{ $inOrder > 0 ? ', '.$inOrder.' no pedido' : '' }}">
                                    @if ($inOrder > 0)<span class="inc">{{ $inOrder }} no pedido</span>@endif
                                    {{ $photo($product['image_url'], $product['name']) }}
                                    <span class="nm">{{ $product['name'] }}</span>
                                    <span class="row"><span class="k-price">{{ $money($product['price']) }}</span><span class="k-plus" aria-hidden="true">+</span></span>
                                </button>
                            @endforeach
                        </main>
                    </div>

                    @if ($notice && $lastKey)
                        <div class="k-snack" role="status" wire:key="snack-{{ $lastKey }}-{{ $this->itemCount }}" x-data="{ t: null }" x-init="t = setTimeout(() => $wire.dismissAdded(), 5000)" x-effect="$el.isConnected || clearTimeout(t)">
                            <span class="t"><b>✓ {{ $notice }}</b></span>
                            <button type="button" class="k-btn sm ghost" wire:click="undoLast">Desfazer</button>
                            <button type="button" class="k-btn sm" wire:click="viewOrder">Ver pedido</button>
                        </div>
                    @endif
                    @if ($error && ! $this->sheet)<div class="k-banner err" role="alert">{{ $error }}</div>@endif

                    <div class="k-cartbar">
                        <button type="button" class="k-cartl" wire:click="viewOrder" @disabled($cart === [])><span class="badge" :class="{ bump }">{{ $this->itemCount }}</span>Meu pedido · <b>{{ $money($this->total) }}</b></button>
                        <button type="button" class="k-btn pri" wire:click="checkout" @disabled($cart === [])>Finalizar pedido</button>
                    </div>
                @endif

                {{-- T3 Folha do produto --}}
                @if ($sheet = $this->sheet)
                    @php($extra = 0.0)
                    @php($missing = [])
                    @foreach ($sheet['groups'] as $group)
                        @php($picked = array_sum($selections[$group['id']] ?? []))
                        @if (! $group['fixed'] && $group['min'] > 0 && ! $group['allow_skip'] && $picked < $group['min']) @php($missing[$group['id']] = $group['min'] - $picked) @endif
                        @foreach ($group['options'] as $option)
                            @php($extra += (float) $option['price'] * (int) ($selections[$group['id']][$option['id']] ?? 0))
                        @endforeach
                    @endforeach
                    @php($firstMissing = collect($sheet['groups'])->first(fn ($group) => isset($missing[$group['id']])))
                    <div class="k-scrim" wire:key="sheet-{{ $sheet['id'] }}">
                        <div class="k-sheet" role="dialog" aria-modal="true" aria-label="{{ $sheet['name'] }}">
                            <div class="hd">
                                {{ $photo($sheet['image_url'], $sheet['name']) }}
                                <div style="flex:1;min-width:0">
                                    <h2 class="k-title" style="font-size:44px">{{ $sheet['name'] }}</h2>
                                    @if ($sheet['description'])<div class="k-muted" style="font-size:26px;margin:6px 0">{{ $sheet['description'] }}</div>@endif
                                    <div class="k-price">{{ $money($sheet['price']) }}</div>
                                </div>
                                <button type="button" class="k-btn sm ghost" style="align-self:flex-start" wire:click="closeSheet">Voltar</button>
                            </div>
                            <div class="scroll">
                                @foreach ($sheet['groups'] as $group)
                                    @php($required = ! $group['fixed'] && $group['min'] > 0 && ! $group['allow_skip'])
                                    <section class="k-group" wire:key="grp-{{ $group['id'] }}" role="group" aria-label="{{ $group['name'] }}">
                                        <h3>{{ $group['name'] }}
                                            <span class="tag {{ $required ? 'req' : '' }}">
                                                @if ($group['fixed']) Incluso
                                                @elseif ($group['max'] === 1) Escolha 1 · {{ $required ? 'obrigatório' : 'opcional' }}
                                                @elseif ($required && $group['min'] === $group['max']) Escolha {{ $group['min'] }}
                                                @elseif ($required) Escolha de {{ $group['min'] }} a {{ $group['max'] }}
                                                @else Até {{ $group['max'] }} · opcional
                                                @endif
                                                @if (isset($missing[$group['id']]))
                                                    · {{ $missing[$group['id']] === 1 ? 'Falta 1' : 'Faltam '.$missing[$group['id']] }}
                                                @endif
                                            </span>
                                        </h3>
                                        <div class="k-opts">
                                            @foreach ($group['options'] as $option)
                                                @php($qty = $selections[$group['id']][$option['id']] ?? 0)
                                                @if ($group['fixed'])
                                                    <div class="k-opt" wire:key="opt-{{ $option['id'] }}"><span>{{ $option['name'] }}</span></div>
                                                @elseif ($group['max'] === 1)
                                                    <button type="button" class="k-opt" wire:key="opt-{{ $option['id'] }}" wire:click="adjustOption({{ $group['id'] }}, {{ $option['id'] }}, {{ $qty > 0 ? -1 : 1 }})" aria-pressed="{{ $qty > 0 ? 'true' : 'false' }}">
                                                        <span class="ck" aria-hidden="true">{{ $qty > 0 ? '✓' : '' }}</span>{{ $option['name'] }}@if ($option['price'] > 0) <span class="k-muted">+{{ $money($option['price']) }}</span>@endif
                                                    </button>
                                                @else
                                                    <div class="k-opt" wire:key="opt-{{ $option['id'] }}">
                                                        <span>{{ $option['name'] }}@if ($option['price'] > 0) <span class="k-muted">+{{ $money($option['price']) }}</span>@endif</span>
                                                        <span class="qty sm">
                                                            <button type="button" aria-label="Tirar {{ $option['name'] }}" wire:click="adjustOption({{ $group['id'] }}, {{ $option['id'] }}, -1)" @disabled($qty < 1)>–</button>
                                                            <output>{{ $qty }}</output>
                                                            <button type="button" aria-label="Pôr {{ $option['name'] }}" wire:click="adjustOption({{ $group['id'] }}, {{ $option['id'] }}, 1)">+</button>
                                                        </span>
                                                    </div>
                                                @endif
                                            @endforeach
                                        </div>
                                    </section>
                                @endforeach
                                @if ($sheet['groups'] === [])<p class="k-muted">Sem opções para este produto.</p>@endif
                                @if ($error)<div class="k-err" role="alert">{{ $error }}</div>@endif
                            </div>
                            <div class="ft">
                                <div class="qty">
                                    <button type="button" aria-label="Menos uma unidade" wire:click="adjustSheetQty(-1)">–</button>
                                    <b aria-live="polite">{{ $sheetQty }}</b>
                                    <button type="button" aria-label="Mais uma unidade" wire:click="adjustSheetQty(1)">+</button>
                                </div>
                                <div style="flex:1;text-align:center"><div class="why" role="status">{{ $firstMissing ? 'Falta escolher: '.$firstMissing['name'] : '' }}</div></div>
                                <button type="button" class="k-btn pri" wire:click="confirmSheet" @disabled($missing !== [])>Adicionar · {{ $money(($sheet['price'] + $extra) * $sheetQty) }}</button>
                            </div>
                        </div>
                    </div>
                @endif

                {{-- Adicionado ao pedido (after_add = confirm) --}}
                @if ($added)
                    <div class="k-scrim" wire:key="added-{{ $lastKey }}">
                        <div class="k-added" role="dialog" aria-modal="true" aria-label="Item adicionado">
                            <div class="ico"><svg viewBox="0 0 64 64" fill="none" aria-hidden="true"><path d="M14 34l14 14 24-28" stroke="#fff" stroke-width="8" stroke-linecap="round" stroke-linejoin="round"/></svg></div>
                            <h2 class="k-title" style="font-size:48px">Adicionado ao pedido</h2>
                            <div class="line"><b>{{ $added['qty'] }}× {{ $added['name'] }}</b>@if ($added['summary'])<div class="k-muted" style="font-size:24px">{{ $added['summary'] }}</div>@endif</div>
                            <div class="k-muted">Seu pedido: {{ $this->itemCount }} {{ $this->itemCount === 1 ? 'item' : 'itens' }} · <b>{{ $money($this->total) }}</b></div>
                            <div class="btns">
                                <button type="button" class="k-btn pri" wire:click="dismissAdded">Continuar comprando</button>
                                <button type="button" class="k-btn" wire:click="viewOrder">Ver meu pedido</button>
                                <button type="button" class="k-btn ghost" wire:click="undoLast">Desfazer</button>
                            </div>
                        </div>
                    </div>
                @endif

                {{-- T4 Sugestões --}}
                @if ($step === 'suggestions')
                    <div class="k-scrim" wire:key="suggestions">
                        <div class="k-pop" role="dialog" aria-modal="true" aria-label="Que tal completar seu pedido?">
                            <h2 class="k-title" style="font-size:46px">Que tal completar seu pedido?</h2>
                            <div class="k-grid">
                                @foreach ($this->suggestionList as $product)
                                    <button type="button" class="k-card" wire:key="sug-{{ $product['id'] }}" wire:click="openProduct({{ $product['id'] }})" aria-label="{{ $product['has_options'] ? 'Escolher' : 'Adicionar' }} {{ $product['name'] }}, {{ $money($product['price']) }}">
                                        {{ $photo($product['image_url'], $product['name']) }}
                                        <span class="nm">{{ $product['name'] }}</span>
                                        <span class="row"><span class="k-price">{{ $money($product['price']) }}</span><span class="k-add" aria-hidden="true">{{ $product['has_options'] ? 'Escolher' : 'Adicionar' }}</span></span>
                                    </button>
                                @endforeach
                            </div>
                            <div style="margin-top:24px"><button type="button" class="k-btn" wire:click="skipSuggestions">{{ $this->itemCount > $suggestionBaseQty ? 'Seguir para o pedido' : 'Não, obrigado' }}</button></div>
                        </div>
                    </div>
                @endif
            </div>
            @break

        {{-- T5 Revisão --}}
        @case('review')
            @php($offerCoupon = ! $coupon && $cart !== [] && $this->couponOffered)
            <div class="k-screen" wire:key="screen-review" x-data="kioskCoupon()" @kiosk-coupon-applied.window="close()">
                @include('livewire.kiosk.partials.topbar')
                @if ($error)<div class="k-banner" role="alert">{{ $error }}</div>@endif
                @if ($couponNotice)<div class="k-banner" role="alert">{{ $couponNotice }}</div>@endif
                <div class="k-review" x-show="!open">
                    <div class="k-list">
                        @forelse ($cart as $key => $line)
                            <div class="k-line" wire:key="line-{{ $key }}">
                                {{ $photo($line['image_url'] ?? null, $line['name']) }}
                                <div class="mid">
                                    <div class="nm">{{ $line['name'] }}</div>
                                    @if ($line['summary'])<div class="op">{{ $line['summary'] }}</div>@endif
                                </div>
                                <div class="qty sm">
                                    <button type="button" aria-label="Menos uma unidade de {{ $line['name'] }}" wire:click="changeQty('{{ $key }}', -1)">–</button>
                                    <output>{{ $line['qty'] }}</output>
                                    <button type="button" aria-label="Mais uma unidade de {{ $line['name'] }}" wire:click="changeQty('{{ $key }}', 1)">+</button>
                                </div>
                                <div class="k-price">{{ $money($line['subtotal']) }}</div>
                                <button type="button" class="k-btn sm ghost" aria-label="Remover {{ $line['name'] }}" wire:click="removeLine('{{ $key }}')">Remover</button>
                            </div>
                        @empty
                            <div class="k-center"><h2 class="k-title">Seu pedido está vazio</h2></div>
                        @endforelse
                        <button type="button" class="k-btn" style="align-self:flex-start;flex:none" wire:click="backToMenu">+ Continuar comprando</button>
                    </div>
                    <aside class="k-sum {{ $coupon ? 'discounted' : '' }}">
                        <div class="r"><span>Itens</span><span>{{ $this->itemCount }}</span></div>
                        @if ($coupon)
                            <div class="r"><span>Subtotal</span><span>{{ $money($this->subtotal) }}</span></div>
                            <div class="r off"><span>Cupom {{ $coupon['code'] }}</span><span class="v">{{ $coupon['gift'] ? 'Brinde' : '−'.$money($coupon['discount']) }}</span></div>
                            @if ($coupon['gift'])<div class="k-muted">Você ganha: {{ $coupon['gift'] }}</div>@endif
                            @if ($coupon['payment_label'])<div class="k-muted">Vale só no {{ $coupon['payment_label'] }}</div>@endif
                            @if ($coupon['needs_phone'])<div class="k-muted">Vamos pedir seu telefone</div>@endif
                        @endif
                        <div class="r tot"><span>Total</span><span>{{ $money($this->total) }}</span></div>
                        <div class="grow"></div>
                        @if ($coupon)
                            <button type="button" class="k-btn sm ghost" wire:click="removeCoupon">Remover cupom</button>
                        @elseif ($offerCoupon)
                            <button type="button" class="k-btn sm" @click="show()">Tem cupom?</button>
                        @endif
                        <button type="button" class="k-btn pri" wire:click="toIdentify" @disabled($cart === [])>{{ ($kiosk->ask_name || $kiosk->ask_cpf || ($coupon['needs_phone'] ?? false)) ? 'Seguir para seus dados' : 'Ir para o pagamento' }}</button>
                    </aside>
                </div>

                @if ($offerCoupon)
                    <div class="k-coupon" x-show="open" x-cloak>
                        <div class="k-form">
                            <h2 class="k-title" style="font-size:46px">Digite seu cupom</h2>
                            <input class="k-input focus" type="text" readonly inputmode="none" autocomplete="off" spellcheck="false" aria-label="Código do cupom" placeholder="Código do cupom" x-model="code">
                            <div class="k-err" role="alert">{{ $couponError }}</div>
                        </div>
                        <div class="k-kb" role="group" aria-label="Teclado">
                            <template x-for="(row, i) in rows" :key="i">
                                <div class="kr">
                                    <template x-for="k in row" :key="k"><button type="button" class="k-key" x-text="k" @click="press(k)"></button></template>
                                    <template x-if="i === 3"><button type="button" class="k-key" aria-label="Apagar" @click="back()">⌫</button></template>
                                </div>
                            </template>
                        </div>
                        <div class="k-foot">
                            <button type="button" class="k-btn ghost" @click="close()">Voltar</button>
                            <button type="button" class="k-btn pri" @click="$wire.applyCoupon(code)" wire:loading.attr="disabled" wire:target="applyCoupon">Aplicar cupom</button>
                        </div>
                    </div>
                @endif
            </div>
            @break

        {{-- T6 Seus dados --}}
        @case('identify')
            {{-- Pix exige CPF e cupom com limite por cliente exige telefone, mesmo com o campo desligado no totem. --}}
            @php($withCpf = $kiosk->ask_cpf || $needCpf)
            @php($withPhone = (bool) ($coupon['needs_phone'] ?? false))
            <div class="k-screen" wire:key="screen-identify-{{ (int) $withCpf }}{{ (int) $needCpf }}{{ (int) $withPhone }}" x-data="kioskForm(@js($name), @js($cpf), @js((bool) $kiosk->ask_name), @js($withCpf), @js($phone), @js($withPhone), @js($needCpf ? 'cpf' : ($withPhone && $couponError ? 'phone' : null)))">
                @include('livewire.kiosk.partials.topbar')
                {{-- Fora da área que rola: com três campos e teclado, o erro embaixo deles ficava escondido. --}}
                @if ($withPhone && ($error || $couponError))<div class="k-banner err" role="alert">{{ $error ?: $couponError }}</div>@endif
                <div class="k-form {{ $withPhone ? 'three' : '' }}">
                    <h2 class="k-title" style="font-size:46px">{{ $withPhone ? 'Informe seus dados' : 'Quer informar seus dados?' }}</h2>
                    @if ($kiosk->ask_name)
                        <div class="k-field">
                            <label for="k-name">Nome<small>Para chamarmos você</small></label>
                            <input id="k-name" name="name" class="k-input" :class="{ focus: focus === 'name' }" type="text" readonly inputmode="none" autocomplete="off" spellcheck="false" placeholder="Maria…" x-model="name" @click="focus = 'name'">
                        </div>
                    @endif
                    @if ($withCpf)
                        <div class="k-field">
                            <label for="k-cpf">{{ $kiosk->issue_fiscal_note ? 'CPF na nota' : 'CPF' }}{{ $needCpf ? ' *' : '' }}<small>{{ $needCpf ? 'Obrigatório para pagar com Pix' : 'Opcional' }}</small></label>
                            <input id="k-cpf" name="cpf" class="k-input {{ $error ? 'err' : '' }}" :class="{ focus: focus === 'cpf' }" type="text" readonly inputmode="none" autocomplete="off" spellcheck="false" placeholder="000.000.000-00" x-model="cpf" @click="focus = 'cpf'" @if ($error) aria-invalid="true" @endif>
                        </div>
                    @endif
                    @if ($withPhone)
                        <div class="k-field">
                            <label for="k-phone">Telefone *<small>Para usar o cupom</small></label>
                            <input id="k-phone" name="phone" class="k-input {{ $couponError ? 'err' : '' }}" :class="{ focus: focus === 'phone' }" type="text" readonly inputmode="none" autocomplete="off" spellcheck="false" placeholder="(00) 00000-0000" x-model="phone" @click="focus = 'phone'" @if ($couponError) aria-invalid="true" @endif>
                        </div>
                    @endif
                    @unless ($withPhone)<div class="k-err" role="alert">{{ $error }}</div>@endunless
                    <div class="k-muted" style="font-size:24px">Usamos seus dados só neste pedido{{ $kiosk->issue_fiscal_note ? ' e na nota fiscal' : '' }}. Nada fica salvo no totem.</div>
                </div>
                <div class="k-kb" x-show="!isNum()" x-cloak role="group" aria-label="Teclado">
                    <template x-for="(row, i) in alpha" :key="i">
                        <div class="kr">
                            <template x-for="k in row" :key="k"><button type="button" class="k-key" x-text="k" @click="press(k)"></button></template>
                            <template x-if="i === 2"><button type="button" class="k-key" aria-label="Apagar" @click="back()">⌫</button></template>
                        </div>
                    </template>
                    <div class="kr">
                        <button type="button" class="k-key wide" @click="space()">espaço</button>
                        @if ($withCpf || $withPhone)<button type="button" class="k-key act" @click="ok()">OK</button>@endif
                    </div>
                </div>
                <div class="k-kb num" x-show="isNum()" x-cloak role="group" aria-label="Teclado numérico">
                    <template x-for="(row, i) in num" :key="i">
                        <div class="kr"><template x-for="k in row" :key="k"><button type="button" class="k-key" x-text="k" @click="press(k)"></button></template></div>
                    </template>
                    <div class="kr">
                        <button type="button" class="k-key" aria-label="Apagar" @click="back()">⌫</button>
                        <button type="button" class="k-key" @click="press('0')">0</button>
                        @if ($kiosk->ask_name)<button type="button" class="k-key act" @click="focus = 'name'" aria-label="Voltar ao nome">Nome</button>@else<span></span>@endif
                    </div>
                </div>
                <div class="k-foot {{ $withPhone ? 'three' : '' }}">
                    <button type="button" class="k-btn ghost" wire:click="backToMenu">Voltar</button>
                    <div class="k-row">
                        @if ($withPhone)
                            <button type="button" class="k-btn" wire:click="removeCoupon">Sem cupom</button>
                        @elseif ($skipIdentity)
                            <button type="button" class="k-btn" wire:click="skipIdentity">Pular</button>
                        @endif
                        <button type="button" class="k-btn pri" wire:click="saveIdentity">Ir para o pagamento</button>
                    </div>
                </div>
            </div>
            @break

        {{-- T7 Pagamento --}}
        @case('payment')
            @php($methods = $this->payMethods())
            @php($blockedByCharge = $this->hasOpenCharge)
            <div class="k-screen" wire:key="screen-payment" x-data="{ card: false, attendant: false }">
                @include('livewire.kiosk.partials.topbar')
                <div class="k-center" x-show="!attendant">
                    <h1 class="k-title">Como você quer pagar?</h1>
                    <div class="k-tot">Total {{ $money($this->total) }}</div>
                    @if ($coupon)<div class="k-muted">Cupom {{ $coupon['code'] }}{{ $coupon['gift'] ? ': brinde '.$coupon['gift'] : ': você economiza '.$money($coupon['discount']) }}{{ $coupon['payment_label'] ? ' · só no '.$coupon['payment_label'] : '' }}</div>@endif
                    @if ($notice)<div class="k-note" role="status">{{ $notice }}</div>@endif
                    @if ($error)<div class="k-note" role="alert">{{ $error }}</div>@endif
                    @if ($blockedByCharge)
                        <div class="k-note" role="alert">
                            A maquininha deste totem tem uma cobrança anterior pendente.
                            {{ in_array('counter', $methods) ? 'Você pode pagar no caixa ou chamar um atendente.' : 'Procure um atendente para liberar.' }}
                        </div>
                    @endif
                    @if ($methods === [])
                        <p class="k-big">No momento o totem está sem forma de pagamento. Procure o caixa.</p>
                    @else
                        <div class="sub-choice" x-show="card" x-cloak>
                            <button type="button" class="k-btn pri" wire:click="pay('card', 'credit')" wire:loading.attr="disabled" wire:target="pay">
                                <span wire:loading.remove wire:target="pay">Crédito à vista</span>
                                <span wire:loading wire:target="pay">Enviando…</span>
                            </button>
                            <button type="button" class="k-btn pri" wire:click="pay('card', 'debit')" wire:loading.attr="disabled" wire:target="pay">
                                <span wire:loading.remove wire:target="pay">Débito</span>
                                <span wire:loading wire:target="pay">Enviando…</span>
                            </button>
                            <button type="button" class="k-btn ghost" @click="card = false" wire:loading.attr="disabled" wire:target="pay">Voltar</button>
                        </div>
                        <div class="k-pay" x-show="!card">
                            @if (in_array('card', $methods))<button type="button" class="k-btn" @click="card = true" wire:loading.attr="disabled" wire:target="pay">{{ $icon['card'] }}Cartão</button>@endif
                            @if (in_array('pix', $methods))
                                <button type="button" class="k-btn" wire:click="pay('pix')" wire:loading.attr="disabled" wire:target="pay">
                                    <span wire:loading.remove wire:target="pay">{{ $icon['pix'] }}Pix</span>
                                    <span wire:loading wire:target="pay">Enviando…</span>
                                </button>
                            @endif
                            @if (in_array('counter', $methods))
                                <button type="button" class="k-btn {{ $blockedByCharge ? 'pri' : '' }}" wire:click="pay('counter')" wire:loading.attr="disabled" wire:target="pay">
                                    <span wire:loading.remove wire:target="pay">{{ $icon['cash'] }}Pagar no caixa</span>
                                    <span wire:loading wire:target="pay">Confirmando…</span>
                                </button>
                            @endif
                        </div>
                    @endif
                    <div class="k-row">
                        <button type="button" class="k-btn ghost sm" wire:click="backToMenu" wire:loading.attr="disabled" wire:target="pay">Voltar ao pedido</button>
                        @if ($blockedByCharge && $kiosk->admin_pin_hash)
                            <button type="button" class="k-btn ghost sm" @click="attendant = true">Sou atendente</button>
                        @endif
                    </div>
                </div>

                @if ($blockedByCharge && $kiosk->admin_pin_hash)
                    <div class="k-attendant" x-show="attendant" x-cloak x-data="kioskKeyboard('pin', 'pin', '')" @kiosk-pin-reset.window="value = ''">
                        <div class="k-center">
                            <h1 class="k-title">Liberar maquininha?</h1>
                            <p class="k-big" style="font-size:28px;max-width:900px">Confira na maquininha e no comprovante que a cobrança anterior <strong>não foi paga</strong>. Depois digite o PIN e toque em OK.</p>
                            <div class="dots k-dots-dark" role="img" x-bind:aria-label="value.length + ' de 6 dígitos'">
                                <template x-for="i in 6" :key="i"><i :class="{ f: i <= value.length }"></i></template>
                            </div>
                            <div class="k-err" role="alert">{{ $error }}</div>
                            <button type="button" class="k-btn ghost sm" @click="attendant = false; value = ''; sync()">Voltar</button>
                        </div>
                        <div class="k-kb num" role="group" aria-label="Teclado numérico">
                            <template x-for="(row, i) in rows.pin.slice(0, 3)" :key="i">
                                <div class="kr"><template x-for="k in row" :key="k"><button type="button" class="k-key" x-text="k" @click="press(k)"></button></template></div>
                            </template>
                            <div class="kr">
                                <button type="button" class="k-key" aria-label="Apagar" @click="back()">⌫</button>
                                <button type="button" class="k-key" @click="press('0')">0</button>
                                <button type="button" class="k-key act" wire:click="releaseCancelledCharge" wire:loading.attr="disabled" wire:target="releaseCancelledCharge">OK</button>
                            </div>
                        </div>
                    </div>
                @endif
            </div>
            @break

        {{-- T8 Espera do cartão --}}
        @case('card_wait')
            <div class="k-screen k-cardwait" wire:key="screen-card-wait" wire:poll.2s="poll" x-data="kioskCountdown({{ (int) $kiosk->payment_wait_seconds }}, () => $wire.cardNoReply())">
                @include('livewire.kiosk.partials.topbar')
                <div class="k-center">
                    <h1 class="k-title">{{ $paidVia === 'pix' ? 'Pague o Pix na maquininha' : 'Siga na maquininha' }}</h1>
                    <div class="k-wait">
                        <div class="posw"><div class="pos">{{ $kiosk->terminal_hint ?: 'Maquininha ao lado da tela' }}</div><span class="arrow" aria-hidden="true">➜</span></div>
                        <div class="k-steps3">
                            @if ($paidVia === 'pix')
                                <div><span class="n">1</span>Abra o app do seu banco e escolha Pix</div>
                                <div><span class="n">2</span>Escaneie o código na tela da maquininha</div>
                            @else
                                <div><span class="n">1</span>Aproxime, insira ou passe o cartão</div>
                                <div><span class="n">2</span>Digite a senha se pedir</div>
                            @endif
                            <div><span class="n">3</span>Aguarde a confirmação</div>
                        </div>
                    </div>
                    <div class="k-row" style="gap:40px">
                        @include('livewire.kiosk.partials.ring')
                        <div class="k-tot">Valor {{ $money($this->total) }}</div>
                    </div>
                    @if ($terminalReceived)
                        <p class="k-note" role="status">Cobrança na tela da maquininha — conclua o pagamento nela.</p>
                    @else
                        <p class="k-muted" x-show="total - left >= 15" x-cloak role="status">A maquininha ainda não confirmou o recebimento. Verifique se ela está acesa.</p>
                    @endif
                    {{-- Quem cancela é a máquina: só assim ela avisa o sistema e fica livre para a próxima cobrança. --}}
                    <p class="k-note" role="status">Para cancelar ou trocar a forma, aperte <strong>cancelar na maquininha</strong></p>
                    {{-- Só depois de um tempo: a remoção pelo sistema pode calar o aviso da máquina. --}}
                    <div class="k-row" x-data="{ sure: false }" x-show="total - left >= 20" x-cloak>
                        <button type="button" class="k-btn ghost sm" x-show="!sure" @click="sure = true">A maquininha não respondeu</button>
                        <span class="k-row" x-show="sure" x-cloak>
                            <button type="button" class="k-btn sm" wire:click="cancelPayment" wire:loading.attr="disabled" wire:target="cancelPayment">Cancelar por aqui</button>
                            <button type="button" class="k-btn pri sm" @click="sure = false">Continuar esperando</button>
                        </span>
                    </div>
                </div>
            </div>
            @break

        {{-- T8b A maquininha recusou a remoção: só sai com resultado. Remoção aceita vai direto à troca de forma. --}}
        @case('card_cancel')
            <div class="k-screen k-warnscr" wire:key="screen-card-cancel" wire:poll.2s="poll" x-data="{ attendant: false }">
                @include('livewire.kiosk.partials.topbar')
                <div class="k-center" x-show="!attendant">
                    <h1 class="k-title">Cancele também na maquininha</h1>
                    <p class="k-big" style="max-width:900px" role="alert">
                        A maquininha não recebeu o cancelamento.
                        Aperte cancelar ou voltar nela. {{ $paidVia === 'pix' ? 'Não pague o Pix.' : 'Não aproxime o cartão.' }}
                    </p>
                    <p class="k-big" style="max-width:900px">Já cancelou? A maquininha nem sempre avisa o sistema: chame um atendente e informe o código</p>
                    <div class="senha" style="font-size:110px;letter-spacing:.02em">T{{ $kiosk->id }}-{{ $pickupCode }}</div>
                    <div class="k-note" role="status">Aguardando a confirmação da maquininha</div>
                    @if ($kiosk->admin_pin_hash)
                        <button type="button" class="k-btn ghost sm" @click="attendant = true">Sou atendente</button>
                    @else
                        {{-- Sem PIN o aparelho não libera nada: a única saída é a conciliação no painel. --}}
                        <p class="k-muted">Atendente: confira a maquininha e encerre a cobrança no painel, em Conciliar maquininha.</p>
                    @endif
                </div>

                {{-- Há maquininhas que não avisam o cancelamento: o atendente confere o aparelho e libera o totem. --}}
                <div class="k-attendant" x-show="attendant" x-cloak x-data="kioskKeyboard('pin', 'pin', '')" @kiosk-pin-reset.window="value = ''">
                    <div class="k-center">
                        <h1 class="k-title">A maquininha cancelou?</h1>
                        <p class="k-big" style="font-size:28px;max-width:900px">Confira nela e no comprovante que <strong>nada foi cobrado</strong>. Depois digite o PIN e toque em OK para cancelar o pedido.</p>
                        <div class="dots k-dots-dark" role="img" x-bind:aria-label="value.length + ' de 6 dígitos'">
                            <template x-for="i in 6" :key="i"><i :class="{ f: i <= value.length }"></i></template>
                        </div>
                        <div class="k-err" role="alert">{{ $error }}</div>
                        <button type="button" class="k-btn ghost sm" @click="attendant = false; value = ''; sync()">Voltar</button>
                    </div>
                    <div class="k-kb num" role="group" aria-label="Teclado numérico">
                        <template x-for="(row, i) in rows.pin.slice(0, 3)" :key="i">
                            <div class="kr"><template x-for="k in row" :key="k"><button type="button" class="k-key" x-text="k" @click="press(k)"></button></template></div>
                        </template>
                        <div class="kr">
                            <button type="button" class="k-key" aria-label="Apagar" @click="back()">⌫</button>
                            <button type="button" class="k-key" @click="press('0')">0</button>
                            <button type="button" class="k-key act" wire:click="releaseCancelledCharge">OK</button>
                        </div>
                    </div>
                </div>
            </div>
            @break

        {{-- T9 Pix --}}
        @case('pix_wait')
            <div class="k-screen" wire:key="screen-pix-wait" wire:poll.2s="poll" x-data="kioskCountdown({{ (int) ($pix['expires_in'] ?? $kiosk->pix_wait_seconds) }}, () => $wire.pixTimeout())">
                @include('livewire.kiosk.partials.topbar')
                <div class="k-center" style="gap:22px">
                    <h1 class="k-title">Pague com Pix</h1>
                    <div class="k-wait">
                        <div class="qr" x-data="kioskQr(@js($pix['copy_paste'] ?? null))"><canvas x-ref="canvas" width="460" height="460" role="img" aria-label="QR Code do Pix"></canvas></div>
                        <div class="k-steps3">
                            <div><span class="n">1</span>Abra o app do seu banco</div>
                            <div><span class="n">2</span>Escolha Pix</div>
                            <div><span class="n">3</span>Escaneie este código</div>
                            <div class="k-tot" style="margin-top:8px">{{ $money($this->total) }}</div>
                        </div>
                    </div>
                    <div class="k-row" style="gap:30px">
                        @include('livewire.kiosk.partials.ring')
                        <button type="button" class="k-btn" wire:click="chooseAnotherMethod">Pagar de outra forma</button>
                        <button type="button" class="k-btn ghost" wire:click="cancelPayment">Cancelar</button>
                    </div>
                </div>
            </div>
            @break

        @case('pix_expired')
            <div class="k-screen k-warnscr" wire:key="screen-pix-expired" wire:poll.2s="poll">
                @include('livewire.kiosk.partials.topbar')
                <div class="k-center">
                    <h1 class="k-title">O tempo do QR acabou</h1>
                    <p class="k-big" style="max-width:900px">{{ $notice ?: 'Se você já pagou, o valor será devolvido automaticamente.' }}</p>
                    @if ($error)<div class="k-note" role="alert">{{ $error }}</div>@endif
                    <div class="k-row">
                        <button type="button" class="k-btn pri" wire:click="newQr">Gerar novo QR</button>
                        <button type="button" class="k-btn" wire:click="chooseAnotherMethod">Pagar de outra forma</button>
                    </div>
                </div>
            </div>
            @break

        {{-- T10 Recusado / falha --}}
        @case('failed')
            @php($methods = $this->payMethods())
            <div class="k-screen" wire:key="screen-failed" wire:poll.4s="poll">
                @include('livewire.kiosk.partials.topbar')
                <div class="k-center">
                    <div class="k-failico" aria-hidden="true">!</div>
                    @if ($cancelledByCustomer)
                        <h1 class="k-title">Pagamento cancelado</h1>
                        <p class="k-big" style="max-width:900px" role="alert">
                            {{ $error ?: 'Aperte cancelar na maquininha e depois escolha como pagar. '.($paidVia === 'pix' ? 'Não pague o Pix anterior.' : 'Não aproxime o cartão ainda.') }}
                        </p>
                    @else
                        <h1 class="k-title">Pagamento não aprovado</h1>
                        <p class="k-big" role="alert">{{ $error ?: 'Não foi possível concluir o pagamento.' }}</p>
                    @endif
                    <div class="k-row">
                        @if (in_array('card', $methods))
                            <button type="button" class="k-btn pri" wire:click="retryCard('credit')" wire:loading.attr="disabled" wire:target="retryCard,payPixInstead,switchToCounter,cancelPayment">
                                <span wire:loading.remove wire:target="retryCard('credit')">Tentar no crédito</span>
                                <span wire:loading wire:target="retryCard('credit')">Enviando…</span>
                            </button>
                            <button type="button" class="k-btn pri" wire:click="retryCard('debit')" wire:loading.attr="disabled" wire:target="retryCard,payPixInstead,switchToCounter,cancelPayment">
                                <span wire:loading.remove wire:target="retryCard('debit')">Tentar no débito</span>
                                <span wire:loading wire:target="retryCard('debit')">Enviando…</span>
                            </button>
                        @endif
                        @if (in_array('pix', $methods))<button type="button" class="k-btn" wire:click="payPixInstead" wire:loading.attr="disabled" wire:target="retryCard,payPixInstead,switchToCounter,cancelPayment">Pagar com Pix</button>@endif
                        @if (in_array('counter', $methods))<button type="button" class="k-btn" wire:click="switchToCounter" wire:loading.attr="disabled" wire:target="retryCard,payPixInstead,switchToCounter,cancelPayment">Pagar no caixa</button>@endif
                        <button type="button" class="k-btn ghost" wire:click="cancelPayment" wire:loading.attr="disabled" wire:target="retryCard,payPixInstead,switchToCounter,cancelPayment">Recomeçar</button>
                    </div>
                </div>
            </div>
            @break

        @case('no_reply')
            {{-- A confirmação pode chegar atrasada (a maquininha espera um toque na tela final): continua conferindo. --}}
            <div class="k-screen k-warnscr" wire:key="screen-no-reply" wire:poll.3s="poll" x-data="{ attendant: false }">
                @include('livewire.kiosk.partials.topbar')
                <div class="k-center" x-show="!attendant" x-data="kioskCountdown(60, () => { if (!attendant) $wire.restart(); })">
                    <h1 class="k-title">Não conseguimos confirmar</h1>
                    <p class="k-big" style="max-width:900px">Procure um atendente e informe o código</p>
                    <div class="senha" style="font-size:110px;letter-spacing:.02em">T{{ $kiosk->id }}-{{ $pickupCode }}</div>
                    <p class="k-muted" role="status">Se a maquininha mostrou aprovado, aguarde: ainda estamos conferindo. Não pague de novo.</p>
                    <div class="k-note">Voltando ao início em <span x-text="left"></span> s</div>
                    <div class="k-row">
                        <button type="button" class="k-btn pri" wire:click="restart">Entendi</button>
                        @if ($kiosk->admin_pin_hash)
                            <button type="button" class="k-btn ghost sm" @click="attendant = true">Sou atendente</button>
                        @endif
                    </div>
                </div>

                @if ($kiosk->admin_pin_hash)
                    <div class="k-attendant" x-show="attendant" x-cloak x-data="kioskKeyboard('pin', 'pin', '')" @kiosk-pin-reset.window="value = ''">
                        <div class="k-center">
                            <h1 class="k-title">A maquininha cobrou?</h1>
                            <p class="k-big" style="font-size:28px;max-width:900px">Confira nela e no comprovante que <strong>nada foi cobrado</strong>. Depois digite o PIN e toque em OK para cancelar o pedido e liberar o totem.</p>
                            <div class="dots k-dots-dark" role="img" x-bind:aria-label="value.length + ' de 6 dígitos'">
                                <template x-for="i in 6" :key="i"><i :class="{ f: i <= value.length }"></i></template>
                            </div>
                            <div class="k-err" role="alert">{{ $error }}</div>
                            <button type="button" class="k-btn ghost sm" @click="attendant = false; value = ''; sync()">Voltar</button>
                        </div>
                        <div class="k-kb num" role="group" aria-label="Teclado numérico">
                            <template x-for="(row, i) in rows.pin.slice(0, 3)" :key="i">
                                <div class="kr"><template x-for="k in row" :key="k"><button type="button" class="k-key" x-text="k" @click="press(k)"></button></template></div>
                            </template>
                            <div class="kr">
                                <button type="button" class="k-key" aria-label="Apagar" @click="back()">⌫</button>
                                <button type="button" class="k-key" @click="press('0')">0</button>
                                <button type="button" class="k-key act" wire:click="releaseCancelledCharge" wire:loading.attr="disabled" wire:target="releaseCancelledCharge">OK</button>
                            </div>
                        </div>
                    </div>
                @endif
            </div>
            @break

        {{-- T11 Sucesso / T11b Caixa --}}
        @case('done')
        @case('counter_done')
            @php($atCounter = $step === 'counter_done')
            @php($print = $this->printOptions)
            @php($smartpos = $kiosk->printer_mode === 'smartpos')
            @php($copies = (int) config('kiosk.print.max_copies', 2))
            {{-- Qualquer toque reinicia a contagem: quem está imprimindo não é expulso da tela. --}}
            <div class="k-screen k-ok {{ $print['printer'] || $print['fiscal'] ? 'has-print' : '' }}" wire:key="screen-{{ $step }}" x-data="kioskCountdown({{ $print['printer'] || $print['fiscal'] ? 45 : 20 }}, () => $wire.restart())"
                 @click="left = total"
                 data-hold="{{ $kiosk->fiscal_print === 'auto' && $print['printer'] && $print['fiscal'] === 'pending' ? '1' : '0' }}"
                 @if ($print['printer'] || $print['fiscal'] === 'pending') wire:poll.3s="refreshDone" @endif>
                <div class="check"><svg viewBox="0 0 64 64" fill="none" aria-hidden="true"><path d="M14 34l14 14 24-28" stroke-width="8" stroke-linecap="round" stroke-linejoin="round"/></svg></div>
                <h1 class="k-title" style="font-size:{{ $atCounter ? '52' : '60' }}px">{{ $atCounter ? 'Pague no caixa' : ($kiosk->success_message ?: 'Pedido confirmado!') }}</h1>
                <div style="font-size:30px;margin-bottom:-6px">SUA SENHA</div>
                <div class="senha" aria-label="Senha {{ $pickupCode }}">{{ $pickupCode }}</div>
                <div style="font-size:32px;max-width:1100px">
                    {{ $consumption === 'to_go' ? 'Para levar' : 'Comer aqui' }} ·
                    @if ($atCounter)
                        Informe a senha ao atendente para pagar. Seu pedido só será preparado depois do pagamento.
                    @else
                        Retire no balcão quando chamarmos.
                    @endif
                </div>

                @if ($print['printer'] && ! $print['ticket_failed'])
                    <div class="k-note" role="status">
                        @if ($smartpos)
                            {{ $atCounter ? 'Pegue o cupom com a senha na maquininha e leve ao caixa' : 'Pegue o cupom com a sua senha na maquininha' }}
                        @else
                            {{ $atCounter ? 'Retire o cupom com a senha e leve ao caixa' : 'Retire o cupom com a sua senha na impressora' }}
                        @endif
                    </div>
                @else
                    <div class="k-note" role="status">{{ $print['ticket_failed'] ? 'Não conseguimos imprimir. Anote sua senha ou tire uma foto da tela' : 'Anote sua senha ou tire uma foto da tela' }}</div>
                @endif

                {{-- Opcional: só sai se o cliente tocar. --}}
                @if ($print['printer'] || $print['fiscal'])
                    <div class="k-row k-print" x-data="{ qr: false }">
                        @if ($print['printer'])
                            <button type="button" class="k-btn sm out" wire:click="printDoc('ticket')" wire:loading.attr="disabled"
                                    @disabled(($printed['ticket'] ?? 0) >= $copies)>{{ $print['ticket_failed'] ? 'Tentar imprimir a senha' : 'Imprimir cupom de novo' }}</button>
                        @endif

                        @if ($print['fiscal'] === 'ready')
                            @if ($print['printer'])
                                <button type="button" class="k-btn sm out" wire:click="printDoc('fiscal')" wire:loading.attr="disabled"
                                        @disabled(($printed['fiscal'] ?? 0) >= $copies)>{{ ($printed['fiscal'] ?? 0) > 0 ? 'Imprimir nota de novo' : 'Imprimir nota fiscal' }}</button>
                            @endif
                            @if ($print['fiscal_qr'])
                                <button type="button" class="k-btn sm out" @click="qr = true">Ver QR da nota</button>
                                <div class="k-qrover" x-show="qr" x-cloak role="dialog" aria-modal="true" aria-label="QR Code da nota fiscal">
                                    <p>Aponte a câmera do celular para guardar a sua nota</p>
                                    <div class="qr k-noteqr" x-data="kioskQr(@js($print['fiscal_qr']))" wire:ignore><canvas x-ref="canvas" aria-label="QR Code da nota fiscal"></canvas></div>
                                    <button type="button" class="k-btn" @click="qr = false">Fechar</button>
                                </div>
                            @endif
                        @elseif ($print['fiscal'] === 'pending')
                            <button type="button" class="k-btn sm out" disabled>{{ $kiosk->fiscal_print === 'auto' && $print['printer'] ? 'Aguarde a nota fiscal…' : 'Nota fiscal saindo…' }}</button>
                        @elseif ($print['fiscal'] === 'unavailable')
                            <div class="k-note">Nota fiscal: peça no balcão</div>
                        @endif
                    </div>
                    @if ($printNotice)<div class="k-note" role="status">{{ $printNotice }}</div>@endif
                @endif

                <div class="k-row" style="gap:24px">
                    <button type="button" class="k-btn" wire:click="restart">Novo pedido</button>
                    <div class="k-note">Voltando ao início em <span x-text="left"></span> s</div>
                </div>
            </div>
            @break
    @endswitch

    {{-- Bloqueio do aparelho: fora da tela cheia a tela do pedido fica coberta até o toque que volta à tela cheia. --}}
    @if ($kiosk->lock_screen)
        <div class="k-lock" x-show="lockNeeded && !adminStep()" x-cloak role="alertdialog" aria-modal="true" aria-label="Totem bloqueado">
            <div class="box">
                <div class="ico" aria-hidden="true"><svg viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"><rect x="14" y="28" width="36" height="28" rx="6"/><path d="M22 28v-8a10 10 0 0 1 20 0v8"/></svg></div>
                @if (config('kiosk.require_install'))
                    {{-- Instalação obrigatória: o totem só roda no app instalado, que abre em tela cheia e só sai com o PIN. --}}
                    <h2 class="k-title">Instale o app do totem</h2>
                    <p class="k-muted">Este totem só funciona no app instalado: ele abre em tela cheia e só sai com a senha.</p>
                    <template x-if="justInstalled">
                        <p class="k-muted"><b>App instalado.</b> Feche esta aba e abra o app <b>Totem</b> pela tela inicial do aparelho.</p>
                    </template>
                    <template x-if="!justInstalled && canInstall">
                        <button type="button" class="k-btn pri" @click="installApp()">Instalar o totem</button>
                    </template>
                    <template x-if="!justInstalled && !canInstall && ios">
                        <p class="k-muted">Toque em <b>Compartilhar</b> e depois em <b>Adicionar à Tela de Início</b>. Abra o app <b>Totem</b> que aparecer.</p>
                    </template>
                    <template x-if="!justInstalled && !canInstall && !ios">
                        <p class="k-muted">Abra o menu do navegador (<b>⋮</b>) e toque em <b>Instalar app</b>. Se o app já está instalado, abra o <b>Totem</b> pela tela inicial.</p>
                    </template>
                @else
                    <h2 class="k-title">Toque para continuar</h2>
                    <p class="k-muted">Este totem funciona em tela cheia.</p>
                    <button type="button" class="k-btn pri" @click="enterFullscreen()">Continuar</button>
                @endif
            </div>
            {{-- Técnico: toque longo (3 s) abre o PIN, mesmo se a tela cheia não voltar. --}}
            <button type="button" class="k-maint" x-show="!['card_wait', 'card_cancel', 'pix_wait', 'pix_expired', 'failed', 'no_reply'].includes($wire.step)" x-data="kioskLongPress()" @pointerdown="down()" @pointerup="up()" @pointerleave="up()" @pointercancel="up()" aria-label="Manutenção: segure por 3 segundos">Manutenção</button>
        </div>
    @endif

    {{-- T12 Aviso de inatividade (alerta visual; o som fica por conta do aparelho) --}}
    <div class="k-idle" x-show="warning" x-cloak role="alertdialog" aria-label="Ainda está aí?">
        <div class="box">
            <h2 class="k-title">Ainda está aí?</h2>
            <b class="n2" x-text="remaining()" aria-live="off"></b>
            <button type="button" class="k-btn pri" @click="keepGoing()">Continuar pedido</button>
        </div>
    </div>
</div>
