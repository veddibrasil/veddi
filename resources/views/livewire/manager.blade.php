<main class="mx-auto min-h-screen max-w-xl space-y-6 bg-slate-950 p-5 pb-[calc(1.5rem+env(safe-area-inset-bottom))] tabular-nums" wire:poll.visible.60s>
    <header class="flex items-center justify-between gap-3">
        <h1 class="text-3xl font-bold">Hoje</h1>
        <a class="inline-flex min-h-12 items-center gap-2 rounded-xl border border-slate-500 px-4 font-medium text-brand-100 hover:bg-slate-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300" href="{{ url('/') }}">Abrir o painel</a>
    </header>

    <div wire:offline role="alert" class="rounded-xl border border-amber-400/50 bg-amber-500/20 p-3 text-sm text-amber-100">Sem conexão — os números atualizam sozinhos quando a internet voltar.</div>

    {{-- Erro de preferência aparece junto ao campo. --}}
    @if ($errors->any() && ! $errors->hasAny(['cashDiscrepancy', 'prefs.order_waiting_minutes', 'prefs.sales_drop_pct', 'prefs.quiet_hours_start', 'prefs.quiet_hours_end']))
        <p role="alert" class="rounded-xl border border-red-500/40 bg-red-500/15 p-3 text-sm text-red-100">{{ $errors->first() }}</p>
    @endif

    <div class="grid grid-cols-2 gap-3">
        @foreach ([
            'Vendas' => \App\Support\Money::format(\App\Support\Money::toCents($shift['revenue'])),
            'Pedidos' => $count,
            'Ticket médio' => \App\Support\Money::format(\App\Support\Money::toCents($shift['ticket'])),
            'Atrasados' => $shift['delayed'],
        ] as $label => $value)
            <div class="min-w-0 rounded-2xl border border-slate-800 bg-slate-900 p-4">
                <p class="text-xs uppercase tracking-wide text-slate-300">{{ $label }}</p>
                <strong class="mt-1 block break-words text-xl sm:text-2xl {{ $label === 'Atrasados' && $value > 0 ? 'text-red-400' : '' }}">{{ $value }}</strong>
            </div>
        @endforeach
    </div>

    <section aria-labelledby="now-title">
        <h2 id="now-title" class="mb-3 text-xl font-semibold">Precisa de você agora</h2>
        <div class="space-y-2">
            @forelse ($alerts as $alert)
                @php
                    $title = $alert[0];
                    $route = $alert[1];
                    $params = $alert[2] ?? [];
                @endphp
                <a wire:key="manager-alert-{{ $route }}-{{ $loop->index }}" href="{{ route($route, $params) }}" class="flex min-h-14 items-center justify-between rounded-xl border border-brand-300/50 bg-brand-900/60 p-4 font-medium text-brand-50 hover:bg-brand-900/80 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-200">
                    <span>{{ $title }}</span><span aria-hidden="true" class="text-xl text-brand-200">›</span>
                </a>
            @empty
                <p class="rounded-xl border border-slate-800 bg-slate-900 p-4 text-slate-300">Sem pendências agora.</p>
            @endforelse
        </div>
    </section>

    @if ($pushConfigured)
        <section class="space-y-2.5 rounded-2xl border border-slate-800 bg-slate-900 p-4" aria-labelledby="push-title" x-data="{
            msg: '',
            busy: false,
            subscribed: false,
            supported: 'serviceWorker' in navigator && 'PushManager' in window,
            async getReg() {
                let reg = await navigator.serviceWorker.getRegistration('/gestor')
                if (! reg) {
                    reg = await navigator.serviceWorker.register('/gestor/sw.js', { scope: '/gestor' })
                }
                const ready = new Promise((resolve, reject) => {
                    const timer = setTimeout(() => reject(new Error('timeout')), 8000)
                    navigator.serviceWorker.ready.then(r => { clearTimeout(timer); resolve(r) }, err => { clearTimeout(timer); reject(err) })
                })
                return await ready
            },
            async init() {
                if (! this.supported) return
                try {
                    const reg = await navigator.serviceWorker.getRegistration('/gestor')
                    this.subscribed = Boolean(reg && await reg.pushManager.getSubscription())
                } catch {}
            },
            async toggle(enable) {
                if (this.busy) return
                this.busy = true
                this.msg = ''
                try {
                    if (enable && (await Notification.requestPermission()) !== 'granted') {
                        this.msg = 'Permita as notificações deste site nas configurações do aparelho.'
                        return
                    }
                    const reg = await this.getReg()
                    let sub = await reg.pushManager.getSubscription()
                    if (enable) {
                        if (sub && {{ $devices }} === 0) {
                            await sub.unsubscribe().catch(() => {})
                            sub = null
                        }
                        sub ??= await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: '{{ config('manager.public_key') }}' })
                        try {
                            await $wire.subscribe(sub.toJSON())
                        } catch {
                            await sub.unsubscribe().catch(() => {})
                            sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: '{{ config('manager.public_key') }}' })
                            await $wire.subscribe(sub.toJSON())
                        }
                        this.subscribed = true
                    } else if (sub) {
                        await $wire.unsubscribe(sub.endpoint)
                        await sub.unsubscribe()
                        this.subscribed = false
                    }
                    this.msg = enable ? 'Alertas ativados neste aparelho.' : 'Alertas desativados neste aparelho.'
                } catch (e) {
                    this.msg = 'Não foi possível ativar agora. Confira a conexão e as permissões de notificação do aparelho.'
                } finally {
                    this.busy = false
                }
            },
        }">
            <h2 id="push-title" class="font-semibold">Alertas no celular</h2>
            <p class="text-sm text-slate-300">{{ $devices }} {{ $devices === 1 ? 'aparelho inscrito' : 'aparelhos inscritos' }}. No iPhone, adicione o app à Tela de Início antes de ativar.</p>
            <template x-if="supported">
                <div class="flex flex-wrap gap-2">
                    <button type="button" :disabled="busy" class="min-h-12 rounded-xl bg-brand-500 px-5 font-semibold text-white hover:bg-brand-400 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-200 disabled:opacity-50" @click="toggle(true)" x-text="busy ? 'Aguarde...' : (subscribed ? 'Atualizar neste aparelho' : 'Ativar neste aparelho')"></button>
                    <button type="button" :disabled="busy" x-show="subscribed" x-cloak class="min-h-12 rounded-xl border border-slate-500 px-4 hover:bg-slate-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300 disabled:opacity-50" @click="toggle(false)">Desativar</button>
                </div>
            </template>
            <p x-show="! supported" x-cloak class="text-sm text-slate-300">Este navegador não recebe notificações.</p>
            <div aria-live="polite">
                <p x-show="msg" x-cloak class="text-sm text-slate-200" x-text="msg"></p>
            </div>
        </section>
    @endif

    <details class="group rounded-2xl border border-slate-800 bg-slate-900 p-4" wire:ignore.self>
        <summary class="flex min-h-12 cursor-pointer list-none items-center justify-between gap-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300">
            <h2 class="inline font-semibold">Preferências de alertas</h2>
            <svg aria-hidden="true" class="size-5 shrink-0 text-slate-300 transition-transform group-open:rotate-180" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.168l3.71-3.938a.75.75 0 1 1 1.08 1.04l-4.25 4.5a.75.75 0 0 1-1.08 0l-4.25-4.5a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
        </summary>
        <form wire:submit="save" class="mt-3 grid gap-4">
            <label class="text-sm">Pedido esperando aceite há (minutos)
                <input type="number" min="1" max="180" class="mt-1 block min-h-12 w-full rounded-xl border border-slate-500 bg-slate-800 p-3 text-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300" wire:model="prefs.order_waiting_minutes">
                @error('prefs.order_waiting_minutes')<span role="alert" class="mt-1 block text-xs text-red-300">{{ $message }}</span>@enderror
            </label>
            <label class="text-sm">Diferença no fechamento de caixa a partir de (R$)
                <input type="text" inputmode="decimal" class="mt-1 block min-h-12 w-full rounded-xl border border-slate-500 bg-slate-800 p-3 text-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300" wire:model="cashDiscrepancy">
                @error('cashDiscrepancy')<span role="alert" class="mt-1 block text-xs text-red-300">{{ $message }}</span>@enderror
            </label>
            <label class="text-sm">Queda de vendas frente à semana passada (%)
                <input type="number" min="1" max="100" class="mt-1 block min-h-12 w-full rounded-xl border border-slate-500 bg-slate-800 p-3 text-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300" wire:model="prefs.sales_drop_pct">
                @error('prefs.sales_drop_pct')<span role="alert" class="mt-1 block text-xs text-red-300">{{ $message }}</span>@enderror
            </label>
            <div class="grid grid-cols-2 items-end gap-3">
                <label class="text-sm">Silêncio a partir de
                    <input type="time" class="mt-1 block min-h-12 w-full rounded-xl border border-slate-500 bg-slate-800 p-3 text-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300" wire:model="prefs.quiet_hours_start">
                </label>
                <label class="text-sm">Silêncio até
                    <input type="time" class="mt-1 block min-h-12 w-full rounded-xl border border-slate-500 bg-slate-800 p-3 text-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300" wire:model="prefs.quiet_hours_end">
                </label>
            </div>
            @error('prefs.quiet_hours_start')<p role="alert" class="text-xs text-red-300">{{ $message }}</p>@enderror
            @error('prefs.quiet_hours_end')<p role="alert" class="text-xs text-red-300">{{ $message }}</p>@enderror
            <label class="flex min-h-11 cursor-pointer items-center gap-3 py-2 text-sm"><input type="checkbox" class="size-5 rounded border-slate-500 bg-slate-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300" wire:model="prefs.critical_stock_enabled"> Estoque crítico</label>
            <label class="flex min-h-11 cursor-pointer items-center gap-3 py-2 text-sm"><input type="checkbox" class="size-5 rounded border-slate-500 bg-slate-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300" wire:model="prefs.fiscal_rejected_enabled"> Rejeição de nota fiscal</label>
            <button type="submit" wire:loading.attr="disabled" wire:target="save" class="min-h-12 rounded-xl bg-brand-500 font-semibold text-white hover:bg-brand-400 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-200 disabled:opacity-50">
                <span wire:loading.remove wire:target="save">Salvar preferências</span>
                <span wire:loading wire:target="save">Salvando...</span>
            </button>
            @if (session('status'))
                <p role="status" class="text-center text-sm font-medium text-emerald-300">{{ session('status') }}</p>
            @endif
        </form>
    </details>

    <section aria-labelledby="history-title">
        <h2 id="history-title" class="mb-2 text-xl font-semibold">Histórico de alertas</h2>
        @forelse ($history as $alert)
            <a wire:key="history-alert-{{ $alert->id }}" class="flex min-h-12 items-start justify-between gap-3 border-b border-slate-800 py-3 hover:text-brand-200 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-300" href="{{ $alert->url }}">
                <span class="min-w-0">
                    <span class="block font-medium">{{ $alert->title }}</span>
                    @if (filled($alert->body))
                        <span class="mt-0.5 block text-sm text-slate-300">{{ $alert->body }}</span>
                    @endif
                </span>
                <span class="shrink-0 text-sm text-slate-400">{{ $alert->created_at->format('d/m H:i') }}</span>
            </a>
        @empty
            <p class="text-slate-300">Nenhum alerta registrado.</p>
        @endforelse
    </section>
</main>
