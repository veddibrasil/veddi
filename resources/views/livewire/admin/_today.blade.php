<section class="space-y-4 tabular-nums" wire:poll.visible.60s>
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
        <h2 class="mr-auto text-lg font-semibold">Hoje, {{ now()->translatedFormat('D d/m') }}</h2>
        <div class="flex flex-wrap items-center gap-2">
            @if (\App\Support\CompanyFeature::enabled('manager', $companyId) && auth()->user()->hasPermission('orders.view', app('current.company')))
                <flux:button size="sm" variant="ghost" class="max-sm:min-h-11" icon="device-phone-mobile" href="{{ route('manager.home') }}">App do gestor</flux:button>
            @endif
            @if (\App\Support\CompanyFeature::enabled('ai', $companyId) && auth()->user()->hasPermission('orders.view', app('current.company')))
                <livewire:admin.assistant :initial-branch="$branchId" :key="'veddi-ia-'.($branchId ?: 'all')" />
            @endif
            @if ($units->count() > 1)
                <div class="w-full min-w-0 sm:w-56">
                    <flux:select wire:model.live="branchFilter" size="sm" aria-label="Filial do painel">
                        <option value="">Todas as filiais</option>
                        @foreach ($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach
                    </flux:select>
                </div>
            @endif
        </div>
        <div class="flex w-full flex-wrap items-center gap-2 text-sm">
            @foreach ($units->when($branchId,fn($all)=>$all->where('id',$branchId)) as $unit)
                @php($status = $unit->isPaused() ? ['Pausada','bg-amber-500'] : ($unit->isOpenNow() ? ['Aberta','bg-emerald-500'] : ['Fechada','bg-neutral-400']))
                <span class="inline-flex max-w-full items-center gap-2 rounded-full border bg-white px-3 py-1 text-xs text-neutral-700 dark:border-zinc-700 dark:bg-zinc-800 dark:text-neutral-200">
                    <span class="size-2 shrink-0 rounded-full {{ $status[1] }}" aria-hidden="true"></span>
                    <span class="truncate">{{ $unit->name }}</span>
                    <span class="shrink-0 font-medium"><span aria-hidden="true" class="text-neutral-400">·</span> {{ $status[0] }}</span>
                </span>
            @endforeach
            @if($canViewBranches)<a href="{{ route('admin.branches.index') }}" wire:navigate class="tap inline-flex items-center gap-1 text-sm font-medium text-brand-600 hover:underline dark:text-brand-400">Ver filiais <flux:icon.arrow-right class="size-4" aria-hidden="true" /></a>@endif
        </div>
    </div>
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        @foreach ([
            ['Vendas hoje','R$ '.number_format($shift['revenue'],2,',','.'), $shift['previous'] ? sprintf('%+.1f%% vs. semana passada',100*($shift['revenue']/$shift['previous']-1)) : 'Sem vendas na semana anterior'],
            ['Pedidos hoje',$todayOrders->count(),$shift['pending']->sum().' aguardando aceite'],
            ['Ticket médio','R$ '.number_format($shift['ticket'],2,',','.'),'Pedidos confirmados'],
            ['Preparo / entrega', (isset($shift['minutes']) ? round($shift['minutes']).' min' : '—').' / '.(isset($shift['travel']) ? round($shift['travel']).' min' : '—'),$shift['delayed'].' atrasados']
        ] as [$label,$value,$detail])
            <x-admin.stat-card :label="$label" :value="$value" :hint="$detail" class="min-w-0 break-words"
                :value-class="$loop->last && $shift['delayed'] ? 'text-red-700 dark:text-red-300' : 'text-neutral-800 dark:text-neutral-100'" />
        @endforeach
    </div>
    @if($alerts)
        <div class="rounded-xl border bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-800">
            <h2 class="flex items-center gap-2 text-base font-semibold text-neutral-800 dark:text-neutral-100">
                <flux:icon.exclamation-circle class="size-5 text-amber-600 dark:text-amber-400" aria-hidden="true" />
                Precisa de você agora
            </h2>
            <div class="mt-2 divide-y divide-neutral-100 dark:divide-zinc-700">
                @foreach($alerts as $alert)
                    @php([$text, $route, $params] = [$alert[0], $alert[1], $alert[2] ?? []])
                    <a href="{{ route($route, $params) }}" wire:navigate
                       class="-mx-2 flex min-h-11 items-center justify-between gap-3 rounded-lg px-2 py-2 text-sm text-neutral-700 transition-colors hover:bg-neutral-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-600 dark:text-neutral-200 dark:hover:bg-zinc-700/50">
                        <span class="min-w-0">{{ $text }}</span>
                        <span class="inline-flex shrink-0 items-center gap-1 font-semibold text-brand-600 dark:text-brand-400">Abrir <flux:icon.arrow-right class="size-4" aria-hidden="true" /></span>
                    </a>
                @endforeach
            </div>
        </div>
    @endif
    <div class="grid gap-4 lg:grid-cols-2">
        <div class="min-w-0 rounded-xl border bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-800">
            <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                <h2 class="text-base font-semibold text-neutral-800 dark:text-neutral-100">Vendas por hora</h2>
                <p class="flex items-center gap-3 text-xs text-neutral-500 dark:text-neutral-400">
                    <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-brand-600 dark:bg-brand-400" aria-hidden="true"></span>Hoje</span>
                    <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-neutral-500 dark:bg-neutral-400" aria-hidden="true"></span>Mesmo dia da semana anterior</span>
                </p>
            </div>
            @if ($shift['hours']->sum() > 0 || $shift['comparison']->sum() > 0)
                @php($peak = max(1,$shift['hours']->max(),$shift['comparison']->max()))
                <div class="mt-4 flex h-32 gap-0.5 border-b border-neutral-200 dark:border-zinc-700">
                    @foreach(range(0,23) as $h)
                        @php($a = $shift['hours']->get($h,0))
                        @php($b = $shift['comparison']->get($h,0))
                        <div class="flex flex-1 items-end gap-px" title="{{ $h }}h · R$ {{ number_format($a,2,',','.') }} vs. R$ {{ number_format($b,2,',','.') }}">
                            <span class="sr-only">{{ $h }}h, hoje R$ {{ number_format($a,2,',','.') }}, semana passada R$ {{ number_format($b,2,',','.') }}</span>
                            <div class="w-1/2 rounded-t-sm bg-brand-600 dark:bg-brand-400" style="height:{{ 100*$a/$peak }}%"></div>
                            <div class="w-1/2 rounded-t-sm bg-neutral-500 dark:bg-neutral-400" style="height:{{ 100*$b/$peak }}%"></div>
                        </div>
                    @endforeach
                </div>
                <div class="mt-1 flex justify-between text-xs text-neutral-500 num dark:text-neutral-400"><span>0h</span><span>6h</span><span>12h</span><span>18h</span><span>23h</span></div>
            @else
                <x-admin.empty-state icon="chart-bar" title="Ainda sem vendas por hora">As barras aparecem assim que o primeiro pedido for confirmado hoje.</x-admin.empty-state>
            @endif
        </div>
        <div class="min-w-0 rounded-xl border bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-800">
            <h2 class="text-base font-semibold text-neutral-800 dark:text-neutral-100">Vendas por canal</h2>
            @forelse ($shift['mix'] as $channel=>$value)
                @php($share = round(100*$value/max(0.01,$shift['revenue']),1))
                @if ($loop->first)<ul class="mt-3 space-y-3">@endif
                    <li>
                        <div class="flex items-baseline justify-between gap-2 text-sm">
                            <span class="min-w-0 truncate font-medium text-neutral-700 dark:text-neutral-200">{{ $channel }}</span>
                            <span class="shrink-0 num text-neutral-600 dark:text-neutral-300">R$ {{ number_format($value,2,',','.') }} <span class="text-xs text-neutral-500 dark:text-neutral-400">· {{ $share }}%</span></span>
                        </div>
                        <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-neutral-100 dark:bg-zinc-700"><div class="h-full rounded-full bg-brand-600 dark:bg-brand-400" style="width: {{ max(2, min(100, $share)) }}%"></div></div>
                    </li>
                @if ($loop->last)</ul>@endif
            @empty
                <x-admin.empty-state icon="shopping-bag" title="Sem vendas confirmadas hoje">Quando entrar o primeiro pedido, o canal aparece aqui.</x-admin.empty-state>
            @endforelse
        </div>
    </div>
</section>
