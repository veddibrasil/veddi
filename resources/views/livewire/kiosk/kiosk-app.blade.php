@php
    $money = fn ($value) => 'R$ '.number_format((float) $value, 2, ',', '.');
    $vars = collect($this->themeVariables)->map(fn ($value, $name) => "{$name}:{$value}")->implode(';');
    $buying = in_array($step, ['menu', 'suggestions', 'review', 'identify', 'payment'], true);
    $stepNumber = match ($step) { 'menu', 'suggestions' => 1, 'review' => 2, 'identify' => 3, 'payment' => 4, default => 0 };
    $initial = mb_strtoupper(mb_substr($company->name, 0, 1));
@endphp

<div class="kiosk {{ $step === 'attract' ? 'k-attract' : '' }} {{ $step === 'done' ? 'k-done' : '' }}"
     style="{{ $vars }}"
     x-data="kioskShell({{ max(30, (int) $kiosk->idle_reset_seconds) }})"
     data-step="{{ $step }}">

    {{-- Barra superior --}}
    @unless (in_array($step, ['attract', 'done', 'counter_done']))
        <header class="k-top">
            <div class="k-brand">
                @if ($company->logo_url)
                    <img src="{{ $company->logo_url }}" alt="" width="60" height="60">
                @else
                    <span class="k-logo-fallback" aria-hidden="true">{{ $initial }}</span>
                @endif
                <span>{{ $company->name }}</span>
            </div>
            @if ($buying)
                <div class="k-steps" aria-label="Passo {{ $stepNumber }} de 5">
                    @foreach (['Pedido', 'Revisão', 'Seus dados', 'Pagamento', 'Senha'] as $i => $label)
                        <span @if ($i + 1 === $stepNumber) aria-current="step" @endif>@if ($i + 1 === $stepNumber)<b>{{ $label }}</b>@else{{ $label }}@endif{{ $i < 4 ? ' ›' : '' }}</span>
                    @endforeach
                </div>
            @endif
            @if (! in_array($step, ['card_wait', 'no_reply', 'closed']))
                <button type="button" class="k-btn ghost" wire:click="restart">Recomeçar</button>
            @endif
        </header>
    @endunless

    <main class="k-body">
        @switch($step)

            {{-- T0 Atração --}}
            @case('attract')
                <div class="k-center">
                    <div x-data="kioskLongPress()" @pointerdown="down()" @pointerup="up()" @pointerleave="up()" @pointercancel="up()" style="touch-action:none">
                    @if ($company->logo_url)
                        <img class="k-hero" src="{{ $company->logo_url }}" alt="" draggable="false">
                    @else
                        <span class="k-logo-fallback" aria-hidden="true">{{ $initial }}</span>
                    @endif
                    </div>
                    <h1 class="k-title">{{ $kiosk->welcome_message ?: 'Peça aqui, sem fila' }}</h1>
                    @if ($company->tagline)<p class="k-sub" style="color:#dfe5ee">{{ $company->tagline }}</p>@endif
                    <button type="button" class="k-btn primary big" wire:click="start">Toque para começar</button>
                </div>
                @break

            {{-- Menu administrativo --}}
            @case('admin_pin')
                <div class="k-center" wire:key="admin-pin" x-data="kioskKeyboard('pin', 'pin', '')" @kiosk-pin-reset.window="value = ''">
                    <h1 class="k-title">PIN do administrador</h1>
                    <div class="k-field" style="width:min(100%,calc(var(--u)*50))">
                        <input type="password" readonly inputmode="none" autocomplete="off" aria-label="PIN" x-bind:value="'●'.repeat(value.length)">
                    </div>
                    @if ($error)<div class="k-error" role="alert">{{ $error }}</div>@endif
                    <div class="k-kbd" role="group" aria-label="Teclado numérico" style="max-width:calc(var(--u)*45)">
                        <template x-for="(row, i) in rows.pin" :key="i">
                            <div class="r"><template x-for="k in row" :key="k"><button type="button" class="key" x-text="k" @click="press(k)"></button></template>
                                <template x-if="i === 3"><button type="button" class="key" aria-label="Apagar" @click="back()">⌫</button></template></div>
                        </template>
                    </div>
                    <div class="k-row">
                        <button type="button" class="k-btn" wire:click="restart">Voltar</button>
                        <button type="button" class="k-btn primary" wire:click="verifyPin">Entrar</button>
                    </div>
                </div>
                @break

            @case('admin')
                <div class="k-center" wire:key="admin">
                    <h1 class="k-title">{{ $kiosk->name }}</h1>
                    <ul class="k-steps-list" style="list-style:none;padding:0;margin:0">
                        <li>Filial aberta: <b style="width:auto;padding:0 12px">{{ $this->config['open'] ? 'sim' : 'não' }}</b></li>
                        <li>Formas ativas: <strong>{{ implode(', ', $this->config['methods']) ?: 'nenhuma' }}</strong></li>
                        <li>Impressão: <strong>{{ $kiosk->printer_mode }}</strong></li>
                        <li>Versão do app: <strong>{{ $kiosk->app_version ?: '—' }}</strong></li>
                    </ul>
                    @if ($notice)<p class="k-sub" role="status">✓ {{ $notice }}</p>@endif
                    <div class="k-row">
                        <button type="button" class="k-btn" wire:click="adminReloadMenu">Recarregar cardápio</button>
                        <button type="button" class="k-btn primary" wire:click="restart">Sair</button>
                    </div>
                </div>
                @break

            @case('closed')
                <div class="k-center">
                    <h1 class="k-title">Fora do ar no momento</h1>
                    <p class="k-sub">Estamos fechados ou sem forma de pagamento disponível. Faça seu pedido no caixa.</p>
                    <button type="button" class="k-btn primary" wire:click="restart">Voltar</button>
                </div>
                @break

            {{-- T1 Consumo --}}
            @case('consumption')
                <div class="k-center" wire:key="consumption">
                    <h1 class="k-title">Onde você vai comer?</h1>
                    <div class="k-choices">
                        <button type="button" class="k-choice" wire:click="chooseConsumption('here')"><span class="ico" aria-hidden="true">🍽</span>Comer aqui</button>
                        <button type="button" class="k-choice" wire:click="chooseConsumption('to_go')"><span class="ico" aria-hidden="true">🛍</span>Para levar</button>
                    </div>
                </div>
                @break

            {{-- T2 Cardápio --}}
            @case('menu')
            @case('suggestions')
                @php($categories = $this->categories)
                @php($activeId = $categoryId && collect($categories)->contains('id', $categoryId) ? $categoryId : ($categories[0]['id'] ?? null))
                @if ($categories === [])
                    <div class="k-center">
                        <h1 class="k-title">Cardápio indisponível</h1>
                        <p class="k-sub">Faça seu pedido no caixa.</p>
                    </div>
                @else
                    <div class="k-menu">
                        <nav class="k-rail" aria-label="Categorias">
                            @foreach ($categories as $category)
                                <button type="button" class="k-cat" wire:key="cat-{{ $category['id'] }}" wire:click="selectCategory({{ $category['id'] }})" @if ($category['id'] === $activeId) aria-current="true" @endif>{{ $category['name'] }}</button>
                            @endforeach
                        </nav>
                        <div class="k-grid-wrap">
                            <div class="k-grid">
                                @foreach (collect($categories)->firstWhere('id', $activeId)['products'] ?? [] as $product)
                                    @php($inOrder = collect($cart)->where('product_id', $product['id'])->sum('qty'))
                                    <button type="button" class="k-card" wire:key="prod-{{ $product['id'] }}" wire:click="openProduct({{ $product['id'] }})">
                                        @if ($product['image_url'])
                                            <img src="{{ $product['image_url'] }}" alt="" width="480" height="360" loading="lazy">
                                        @else
                                            <span class="ph" aria-hidden="true">{{ mb_strtoupper(mb_substr($product['name'], 0, 1)) }}</span>
                                        @endif
                                        <span class="meta">
                                            <span class="nm">{{ $product['name'] }}</span>
                                            <span class="pr">{{ $money($product['price']) }}</span>
                                            @if ($inOrder > 0)<span class="inorder">{{ $inOrder }} no pedido</span>@endif
                                        </span>
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    </div>

                    @if ($notice && $lastKey)
                        <div class="k-snack" role="status">
                            <span>✓ {{ $notice }}</span>
                            <span class="acts">
                                <button type="button" class="k-btn" wire:click="undoLast">Desfazer</button>
                                <button type="button" class="k-btn" wire:click="checkout">Ver pedido</button>
                            </span>
                        </div>
                    @endif
                    @if ($error)<div class="k-error" role="alert" style="margin:8px 24px">{{ $error }}</div>@endif

                    <div class="k-cartbar">
                        <div class="sum"><span class="count" aria-hidden="true">{{ $this->itemCount }}</span> Meu pedido · {{ $money($this->total) }}</div>
                        <button type="button" class="k-btn primary" wire:click="checkout" @disabled($cart === [])>Finalizar pedido</button>
                    </div>
                @endif

                {{-- T3 Folha do produto --}}
                @if ($sheet = $this->sheet)
                    <div class="k-sheet-bg" wire:key="sheet-{{ $sheet['id'] }}" wire:click.self="closeSheet">
                        <div class="k-sheet" role="dialog" aria-modal="true" aria-label="{{ $sheet['name'] }}">
                            <div class="head">
                                @if ($sheet['image_url'])<img src="{{ $sheet['image_url'] }}" alt="">@endif
                                <div style="flex:1">
                                    <h2 style="margin:0">{{ $sheet['name'] }}</h2>
                                    @if ($sheet['description'])<p class="k-why" style="margin:6px 0 0">{{ $sheet['description'] }}</p>@endif
                                    <strong>{{ $money($sheet['price']) }}</strong>
                                </div>
                                <button type="button" class="k-btn" wire:click="closeSheet">Voltar</button>
                            </div>
                            <div class="body">
                                @php($missing = [])
                                @foreach ($sheet['groups'] as $group)
                                    @php($picked = array_sum($selections[$group['id']] ?? []))
                                    @php($required = ! $group['fixed'] && $group['min'] > 0 && ! $group['allow_skip'])
                                    @if ($required && $picked < $group['min']) @php($missing[] = $group['name']) @endif
                                    <section class="k-group" wire:key="grp-{{ $group['id'] }}">
                                        <h3>{{ $group['name'] }}
                                            <span class="rule">
                                                @if ($group['fixed']) · incluso
                                                @elseif ($group['max'] === 1) · Escolha 1{{ $required ? ' · obrigatório' : ' · opcional' }}
                                                @else · Escolha até {{ $group['max'] }}{{ $required ? ' · obrigatório' : ' · opcional' }}
                                                @endif
                                            </span>
                                        </h3>
                                        <div class="k-opts">
                                            @foreach ($group['options'] as $option)
                                                @php($qty = $selections[$group['id']][$option['id']] ?? 0)
                                                @if ($group['fixed'])
                                                    <div class="k-opt multi" wire:key="opt-{{ $option['id'] }}"><span>{{ $option['name'] }}</span></div>
                                                @elseif ($group['max'] === 1)
                                                    <button type="button" class="k-opt" wire:key="opt-{{ $option['id'] }}" wire:click="adjustOption({{ $group['id'] }}, {{ $option['id'] }}, {{ $qty > 0 ? -1 : 1 }})" aria-pressed="{{ $qty > 0 ? 'true' : 'false' }}">
                                                        <span>{{ $option['name'] }}</span><span>{{ $option['price'] > 0 ? '+ '.$money($option['price']) : '' }}</span>
                                                    </button>
                                                @else
                                                    <div class="k-opt multi" wire:key="opt-{{ $option['id'] }}">
                                                        <span>{{ $option['name'] }} {{ $option['price'] > 0 ? '+ '.$money($option['price']) : '' }}</span>
                                                        <span class="k-qty">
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
                                @if ($error)<div class="k-error" role="alert">{{ $error }}</div>@endif
                            </div>
                            <div class="foot">
                                <span class="k-qty">
                                    <button type="button" aria-label="Menos um" wire:click="adjustSheetQty(-1)">–</button>
                                    <output>{{ $sheetQty }}</output>
                                    <button type="button" aria-label="Mais um" wire:click="adjustSheetQty(1)">+</button>
                                </span>
                                <span style="flex:1">@if ($missing !== [])<span class="k-why" role="status">Falta escolher: {{ implode(', ', $missing) }}</span>@endif</span>
                                <button type="button" class="k-btn primary" wire:click="confirmSheet" @disabled($missing !== [])>Adicionar ao pedido</button>
                            </div>
                        </div>
                    </div>
                @endif

                {{-- T4 Sugestões --}}
                @if ($step === 'suggestions')
                    <div class="k-sheet-bg" wire:key="suggestions">
                        <div class="k-sheet" role="dialog" aria-modal="true" aria-label="Que tal completar seu pedido?">
                            <div class="head"><h2 style="margin:0;flex:1">Que tal completar seu pedido?</h2></div>
                            <div class="body">
                                <div class="k-grid">
                                    @foreach ($this->suggestionList as $product)
                                        <button type="button" class="k-card" wire:key="sug-{{ $product['id'] }}" wire:click="openProduct({{ $product['id'] }})">
                                            @if ($product['image_url'])<img src="{{ $product['image_url'] }}" alt="" loading="lazy">@else<span class="ph" aria-hidden="true">{{ mb_strtoupper(mb_substr($product['name'], 0, 1)) }}</span>@endif
                                            <span class="meta"><span class="nm">{{ $product['name'] }}</span><span class="pr">{{ $money($product['price']) }}</span></span>
                                        </button>
                                    @endforeach
                                </div>
                            </div>
                            <div class="foot"><span></span><button type="button" class="k-btn primary" wire:click="skipSuggestions">Não, obrigado</button></div>
                        </div>
                    </div>
                @endif
                @break

            {{-- T5 Revisão --}}
            @case('review')
                <div class="k-review">
                    <div class="k-lines">
                        @forelse ($cart as $key => $line)
                            <div class="k-line" wire:key="line-{{ $key }}">
                                <div class="info">
                                    <div class="nm">{{ $line['name'] }}</div>
                                    @if ($line['summary'])<div class="op">{{ $line['summary'] }}</div>@endif
                                </div>
                                <span class="k-qty">
                                    <button type="button" aria-label="Menos um {{ $line['name'] }}" wire:click="changeQty('{{ $key }}', -1)">–</button>
                                    <output>{{ $line['qty'] }}</output>
                                    <button type="button" aria-label="Mais um {{ $line['name'] }}" wire:click="changeQty('{{ $key }}', 1)">+</button>
                                </span>
                                <span class="pr">{{ $money($line['subtotal']) }}</span>
                                <button type="button" class="k-btn" aria-label="Remover {{ $line['name'] }}" wire:click="removeLine('{{ $key }}')">Remover</button>
                            </div>
                        @empty
                            <p class="k-sub">Seu pedido está vazio.</p>
                        @endforelse
                    </div>
                    <aside class="k-summary">
                        @if ($error)<div class="k-error" role="alert">{{ $error }}</div>@endif
                        <div class="k-total"><span>Total</span><span>{{ $money($this->total) }}</span></div>
                        <button type="button" class="k-btn primary" wire:click="toIdentify" @disabled($cart === [])>Seguir para seus dados</button>
                        <button type="button" class="k-btn" wire:click="backToMenu">+ Continuar comprando</button>
                    </aside>
                </div>
                @break

            {{-- T6 Seus dados --}}
            @case('identify')
                <div class="k-center" x-data="{ active: 'name' }">
                    <h1 class="k-title">Quer informar seus dados?</h1>
                    <div class="k-form">
                        @if ($kiosk->ask_name)
                            <div class="k-field" x-data="kioskKeyboard('name', 'alpha', @js($name))" x-show="active === 'name'" x-cloak style="display:none" x-bind:style="active === 'name' ? '' : 'display:none'">
                                <label for="k-name">Nome <small>para chamarmos você</small></label>
                                <input id="k-name" type="text" readonly inputmode="none" autocomplete="off" spellcheck="false" placeholder="Maria…" x-model="value" aria-selected="true">
                                <div class="k-kbd" role="group" aria-label="Teclado">
                                    <template x-for="(row, i) in rows.alpha" :key="i">
                                        <div class="r"><template x-for="k in row" :key="k"><button type="button" class="key" x-text="k" @click="press(k)"></button></template></div>
                                    </template>
                                    <div class="r">
                                        <button type="button" class="key wide" @click="space()">espaço</button>
                                        <button type="button" class="key" aria-label="Apagar" @click="back()">⌫</button>
                                        @if ($kiosk->ask_cpf)<button type="button" class="key wide" @click="active = 'cpf'">CPF ›</button>@endif
                                    </div>
                                </div>
                            </div>
                        @endif
                        @if ($kiosk->ask_cpf)
                            <div class="k-field" x-data="kioskKeyboard('cpf', 'numeric', @js($cpf))" x-show="active === 'cpf' || {{ $kiosk->ask_name ? 'false' : 'true' }}" x-bind:style="(active === 'cpf' || {{ $kiosk->ask_name ? 'false' : 'true' }}) ? '' : 'display:none'" style="{{ $kiosk->ask_name ? 'display:none' : '' }}">
                                <label for="k-cpf">CPF na nota <small>opcional · obrigatório para Pix</small></label>
                                <input id="k-cpf" type="text" readonly inputmode="none" autocomplete="off" spellcheck="false" placeholder="000.000.000-00" x-model="value">
                                <div class="k-kbd" role="group" aria-label="Teclado numérico">
                                    <template x-for="(row, i) in rows.numeric" :key="i">
                                        <div class="r"><template x-for="k in row" :key="k"><button type="button" class="key" x-text="k" @click="press(k)"></button></template>
                                            <template x-if="i === 3"><button type="button" class="key" aria-label="Apagar" @click="back()">⌫</button></template></div>
                                    </template>
                                    @if ($kiosk->ask_name)<div class="r"><button type="button" class="key wide" @click="active = 'name'">‹ Nome</button></div>@endif
                                </div>
                            </div>
                        @endif
                        @if ($error)<div class="k-error" role="alert">{{ $error }}</div>@endif
                        <p class="k-why">Usamos seus dados apenas neste pedido e na nota fiscal.</p>
                    </div>
                    <div class="k-row">
                        <button type="button" class="k-btn" wire:click="skipIdentity">Pular</button>
                        <button type="button" class="k-btn primary" wire:click="saveIdentity">Ir para o pagamento</button>
                    </div>
                </div>
                @break

            {{-- T7 Pagamento --}}
            @case('payment')
                @php($methods = $this->config['methods'])
                <div class="k-center" x-data="{ card: false }">
                    <h1 class="k-title">Como você quer pagar?</h1>
                    <p class="k-sub"><strong>Total {{ $money($this->total) }}</strong></p>
                    @if ($error)<div class="k-error" role="alert">{{ $error }}</div>@endif
                    <div class="k-choices">
                        @if (in_array('card', $methods))
                            <button type="button" class="k-choice" @click="card = !card" x-bind:aria-expanded="card"><span class="ico" aria-hidden="true">💳</span>Cartão</button>
                        @endif
                        @if (in_array('pix', $methods))
                            <button type="button" class="k-choice" wire:click="pay('pix')"><span class="ico" aria-hidden="true">▦</span>Pix</button>
                        @endif
                        @if (in_array('counter', $methods))
                            <button type="button" class="k-choice" wire:click="pay('counter')"><span class="ico" aria-hidden="true">🧾</span>Pagar no caixa<small>Receba sua senha e pague no balcão</small></button>
                        @endif
                    </div>
                    @if (in_array('card', $methods))
                        <div class="k-row" x-show="card" x-cloak style="display:none" x-bind:style="card ? '' : 'display:none'">
                            <button type="button" class="k-btn primary" wire:click="pay('card', 'credit')">Crédito à vista</button>
                            <button type="button" class="k-btn primary" wire:click="pay('card', 'debit')">Débito</button>
                        </div>
                    @endif
                    <button type="button" class="k-btn ghost" wire:click="backToMenu">Voltar ao pedido</button>
                </div>
                @break

            {{-- T8 Espera do cartão --}}
            @case('card_wait')
                <div class="k-center" wire:poll.2s="poll" wire:key="card-wait" x-data="kioskCountdown({{ (int) $kiosk->payment_wait_seconds }}, () => $wire.cardNoReply())">
                    <h1 class="k-title">Siga na maquininha</h1>
                    @if ($kiosk->terminal_hint)<p class="k-sub">Maquininha: {{ $kiosk->terminal_hint }}</p>@endif
                    <ol class="k-steps-list" style="list-style:none;padding:0;margin:0">
                        <li><b>1</b>Aproxime, insira ou passe o cartão</li>
                        <li><b>2</b>Digite a senha se pedir</li>
                        <li><b>3</b>Aguarde a confirmação</li>
                    </ol>
                    <div class="k-timer" x-text="label()" role="timer" aria-live="off"></div>
                    <p class="k-sub">Valor: <strong>{{ $money($this->total) }}</strong></p>
                    <div x-data="{ sure: false }">
                        <button type="button" class="k-btn" x-show="!sure" @click="sure = true">Cancelar pagamento</button>
                        <span class="k-row" x-show="sure" x-cloak style="display:none" x-bind:style="sure ? '' : 'display:none'">
                            <button type="button" class="k-btn primary" wire:click="cancelPayment">Sim, cancelar</button>
                            <button type="button" class="k-btn" @click="sure = false">Continuar pagando</button>
                        </span>
                    </div>
                </div>
                @break

            {{-- T9 Pix --}}
            @case('pix_wait')
                <div class="k-center" wire:poll.2s="poll" wire:key="pix-wait" x-data="kioskCountdown({{ (int) ($pix['expires_in'] ?? $kiosk->pix_wait_seconds) }}, () => $wire.pixTimeout())">
                    <h1 class="k-title">Pague com Pix</h1>
                    <div class="k-pix">
                        <div class="k-qr" x-data="kioskQr(@js($pix['copy_paste'] ?? null))"><canvas x-ref="canvas" role="img" aria-label="QR Code do Pix"></canvas></div>
                        <div>
                            <ol class="k-steps-list" style="list-style:none;padding:0;margin:0">
                                <li><b>1</b>Abra o app do seu banco</li>
                                <li><b>2</b>Escolha Pix</li>
                                <li><b>3</b>Escaneie este código</li>
                            </ol>
                            <p class="k-sub">Valor <strong>{{ $money($this->total) }}</strong></p>
                            <div class="k-timer" x-text="label()" role="timer" aria-live="off"></div>
                        </div>
                    </div>
                    <div class="k-row">
                        <button type="button" class="k-btn" wire:click="payPixInstead">Pagar de outra forma</button>
                        <button type="button" class="k-btn" wire:click="cancelPayment">Cancelar</button>
                    </div>
                </div>
                @break

            @case('pix_expired')
                <div class="k-center" wire:poll.2s="poll" wire:key="pix-expired">
                    <h1 class="k-title">O tempo do QR acabou</h1>
                    <p class="k-sub">{{ $notice ?: 'Se você já pagou, o valor será devolvido automaticamente.' }}</p>
                    @if ($error)<div class="k-error" role="alert">{{ $error }}</div>@endif
                    <div class="k-row">
                        <button type="button" class="k-btn primary" wire:click="newQr">Gerar novo QR</button>
                        <button type="button" class="k-btn" wire:click="payPixInstead">Pagar de outra forma</button>
                    </div>
                </div>
                @break

            {{-- T10 Recusado / falha --}}
            @case('failed')
                @php($methods = $this->config['methods'])
                <div class="k-center" wire:key="failed" wire:poll.4s="poll">
                    <h1 class="k-title">Pagamento não aprovado</h1>
                    <div class="k-error" role="alert">{{ $error ?: 'Não foi possível concluir o pagamento.' }}</div>
                    <div class="k-row">
                        @if (in_array('card', $methods))
                            <button type="button" class="k-btn primary" wire:click="retryCard('credit')">Tentar de novo no crédito</button>
                            <button type="button" class="k-btn primary" wire:click="retryCard('debit')">Tentar no débito</button>
                        @endif
                        @if (in_array('pix', $methods))<button type="button" class="k-btn" wire:click="payPixInstead">Pagar com Pix</button>@endif
                        @if (in_array('counter', $methods))<button type="button" class="k-btn" wire:click="switchToCounter">Pagar no caixa</button>@endif
                        <button type="button" class="k-btn ghost" wire:click="cancelPayment">Recomeçar</button>
                    </div>
                </div>
                @break

            @case('no_reply')
                <div class="k-center" wire:key="no-reply" x-data="kioskCountdown(30, () => $wire.restart())">
                    <h1 class="k-title">Não conseguimos confirmar</h1>
                    <p class="k-sub">Procure um atendente e informe o código</p>
                    <div class="k-code" style="font-size:calc(var(--u)*9)">T{{ $kiosk->id }}-{{ $pickupCode }}</div>
                    <button type="button" class="k-btn primary" wire:click="restart">Entendi</button>
                </div>
                @break

            {{-- T11 Sucesso / T11b Caixa --}}
            @case('done')
            @case('counter_done')
                @php($atCounter = $step === 'counter_done')
                <div class="k-center" wire:key="{{ $step }}" x-data="kioskCountdown(20, () => $wire.restart())">
                    <svg class="k-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
                    <h1 class="k-title">{{ $atCounter ? 'Pague no caixa' : ($kiosk->success_message ?: 'Pedido confirmado!') }}</h1>
                    <p class="k-sub" style="{{ $atCounter ? '' : 'color:inherit' }}">Sua senha</p>
                    <div class="k-code" aria-label="Senha {{ $pickupCode }}">{{ $pickupCode }}</div>
                    <p class="k-sub" style="{{ $atCounter ? '' : 'color:inherit' }}">
                        @if ($atCounter)
                            Informe a senha {{ $pickupCode }} ao atendente para pagar. Seu pedido só será preparado depois do pagamento.
                        @else
                            {{ $consumption === 'to_go' ? 'Para levar' : 'Comer aqui' }} · Anote sua senha e retire no balcão quando chamarmos.
                        @endif
                    </p>
                    <button type="button" class="k-btn primary" wire:click="restart">Novo pedido</button>
                    <p class="k-why" style="color:inherit">Voltando ao início em <span x-text="left"></span> s</p>
                </div>
                @break
        @endswitch
    </main>

    {{-- T12 Aviso de inatividade (alerta visual; o som fica por conta do aparelho) --}}
    <div class="k-idle" x-show="warning" x-cloak style="display:none" x-bind:style="warning ? '' : 'display:none'" role="alertdialog" aria-label="Ainda está aí?">
        <div class="box">
            <h2 class="k-title">Ainda está aí?</h2>
            <p class="k-sub">Vamos reiniciar em <strong x-text="remaining()"></strong> s para proteger seus dados.</p>
            <button type="button" class="k-btn primary" @click="keepGoing()">Continuar pedido</button>
        </div>
    </div>
</div>
