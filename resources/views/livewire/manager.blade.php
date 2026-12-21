<main class="mx-auto max-w-xl space-y-6 p-5 tabular-nums" wire:poll.visible.60s>
    <header class="flex items-center justify-between">
        <h1 class="text-3xl font-bold">Hoje</h1>
        <a class="inline-flex min-h-12 items-center gap-2 rounded-xl border border-slate-600 px-4 font-medium text-brand-100 hover:bg-slate-800" href="{{ url('/') }}">Abrir o painel</a>
    </header>

    @if (session('status'))
        <p role="status" class="rounded-xl border border-green-500/40 bg-green-500/15 p-3 text-sm text-green-100">{{ session('status') }}</p>
    @endif
    @if ($errors->any())
        <p role="alert" class="rounded-xl border border-red-500/40 bg-red-500/15 p-3 text-sm text-red-100">{{ $errors->first() }}</p>
    @endif

    <div class="grid grid-cols-2 gap-3">
        @foreach ([
            'Vendas' => \App\Support\Money::format(\App\Support\Money::toCents($shift['revenue'])),
            'Pedidos' => $count,
            'Ticket médio' => \App\Support\Money::format(\App\Support\Money::toCents($shift['ticket'])),
            'Atrasados' => $shift['delayed'],
        ] as $label => $value)
            <div class="rounded-2xl border border-slate-800 bg-slate-900 p-4">
                <p class="text-xs uppercase tracking-wide text-slate-300">{{ $label }}</p>
                <strong class="mt-1 block text-2xl {{ $label === 'Atrasados' && $value > 0 ? 'text-red-400' : '' }}">{{ $value }}</strong>
            </div>
        @endforeach
    </div>

    <section aria-labelledby="now-title">
        <h2 id="now-title" class="mb-3 text-xl font-semibold">Precisa de você agora</h2>
        <div class="space-y-2">
            @forelse ($alerts as [$title, $route])
                <a href="{{ route($route) }}" class="flex min-h-14 items-center justify-between rounded-xl border border-brand-300/50 bg-brand-900/60 p-4 font-medium text-brand-50">
                    <span>{{ $title }}</span><span aria-hidden="true" class="text-xl text-brand-200">›</span>
                </a>
            @empty
                <p class="rounded-xl bg-slate-900 p-4 text-slate-300">Sem pendências agora.</p>
            @endforelse
        </div>
    </section>

    @if (config('manager.public_key'))
        <section class="space-y-2 rounded-2xl bg-slate-900 p-4" aria-labelledby="push-title" x-data="{
            msg: '',
            supported: 'serviceWorker' in navigator && 'PushManager' in window,
            async toggle(enable) {
                try {
                    if (enable && (await Notification.requestPermission()) !== 'granted') { this.msg = 'Permita as notificações deste site nas configurações do aparelho.'; return }
                    const reg = await navigator.serviceWorker.ready
                    let sub = await reg.pushManager.getSubscription()
                    if (enable) {
                        sub ??= await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: '{{ config('manager.public_key') }}' })
                        await $wire.subscribe(sub.toJSON())
                    } else if (sub) {
                        await $wire.unsubscribe(sub.endpoint)
                        await sub.unsubscribe()
                    }
                    this.msg = enable ? 'Alertas ativados neste aparelho.' : 'Alertas desativados neste aparelho.'
                } catch (e) { this.msg = 'Não foi possível. Confira as permissões de notificação deste aparelho.' }
            },
        }">
            <h2 id="push-title" class="font-semibold">Alertas no celular</h2>
            <p class="text-sm text-slate-300">{{ $devices }} {{ $devices === 1 ? 'aparelho inscrito' : 'aparelhos inscritos' }}. No iPhone, adicione o app à Tela de Início antes de ativar.</p>
            <template x-if="supported">
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="min-h-12 rounded-xl bg-brand-500 px-5 font-semibold hover:bg-brand-400" @click="toggle(true)">Ativar neste aparelho</button>
                    <button type="button" class="min-h-12 rounded-xl border border-slate-600 px-4" @click="toggle(false)">Desativar</button>
                </div>
            </template>
            <p x-show="! supported" class="text-sm text-slate-400">Este navegador não recebe notificações.</p>
            <p aria-live="polite" class="text-sm text-slate-200" x-text="msg"></p>
        </section>
    @endif

    <details class="rounded-2xl bg-slate-900 p-4" wire:ignore.self>
        <summary class="flex min-h-12 cursor-pointer items-center font-semibold">Preferências de alertas</summary>
        <form wire:submit="save" class="mt-3 grid gap-4">
            <label class="text-sm">Pedido esperando aceite há (minutos)
                <input type="number" min="1" max="180" class="mt-1 block w-full rounded-xl bg-slate-800 p-3" wire:model="prefs.order_waiting_minutes">
            </label>
            <label class="text-sm">Diferença no fechamento de caixa a partir de (R$)
                <input type="text" inputmode="decimal" class="mt-1 block w-full rounded-xl bg-slate-800 p-3" wire:model="cashDiscrepancy">
            </label>
            <label class="text-sm">Queda de vendas frente à semana passada (%)
                <input type="number" min="1" max="100" class="mt-1 block w-full rounded-xl bg-slate-800 p-3" wire:model="prefs.sales_drop_pct">
            </label>
            <div class="grid grid-cols-2 gap-3">
                <label class="text-sm">Silêncio a partir de
                    <input type="time" class="mt-1 block w-full rounded-xl bg-slate-800 p-3" wire:model="prefs.quiet_hours_start">
                </label>
                <label class="text-sm">Silêncio até
                    <input type="time" class="mt-1 block w-full rounded-xl bg-slate-800 p-3" wire:model="prefs.quiet_hours_end">
                </label>
            </div>
            <label class="flex items-center gap-3 text-sm"><input type="checkbox" class="size-5" wire:model="prefs.critical_stock_enabled"> Estoque crítico</label>
            <label class="flex items-center gap-3 text-sm"><input type="checkbox" class="size-5" wire:model="prefs.fiscal_rejected_enabled"> Rejeição de nota fiscal</label>
            <button type="submit" class="min-h-12 rounded-xl bg-brand-500 font-semibold hover:bg-brand-400">Salvar preferências</button>
        </form>
    </details>

    <section aria-labelledby="history-title">
        <h2 id="history-title" class="mb-2 text-xl font-semibold">Histórico de alertas</h2>
        @forelse ($history as $alert)
            <a class="flex justify-between gap-3 border-b border-slate-800 py-4" href="{{ $alert->url }}">
                <span>{{ $alert->title }}</span>
                <span class="shrink-0 text-sm text-slate-400">{{ $alert->created_at->format('d/m H:i') }}</span>
            </a>
        @empty
            <p class="text-slate-400">Nenhum alerta registrado.</p>
        @endforelse
    </section>
</main>
