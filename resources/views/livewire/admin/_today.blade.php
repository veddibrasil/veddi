<section class="space-y-4 tabular-nums" wire:poll.visible.60s>
    <div class="flex flex-wrap items-center gap-3">
        <h2 class="text-lg font-semibold">Hoje, {{ now()->translatedFormat('D d/m') }}</h2>
        @if (\App\Support\CompanyFeature::enabled('manager', $companyId) && auth()->user()->hasPermission('orders.view', app('current.company')))
            <flux:button size="sm" variant="ghost" icon="device-phone-mobile" href="{{ route('manager.home') }}">App do gestor</flux:button>
        @endif
        @if (\App\Support\CompanyFeature::enabled('ai', $companyId) && auth()->user()->hasPermission('orders.view', app('current.company')))
            <livewire:admin.assistant :key="'veddi-ia'" />
        @endif
        @if ($units->count() > 1)
            <select wire:model.live="branchFilter" aria-label="Filial do painel" class="min-w-0 max-w-full rounded-lg border p-2 text-sm dark:bg-zinc-800">
                <option value="">Todas as filiais</option>
                @foreach ($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }}</option>@endforeach
            </select>
        @endif
        @foreach ($units->when($branchId,fn($all)=>$all->where('id',$branchId)) as $unit)
            <span class="text-sm">{{ $unit->name }} · {{ $unit->isPaused() ? 'Pausada' : ($unit->isOpenNow() ? 'Aberta' : 'Fechada') }}</span>
        @endforeach
        @if($canViewBranches)<a href="{{ route('admin.branches.index') }}" class="tap inline-flex items-center text-sm underline">Ver filiais</a>@endif
    </div>
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        @foreach ([
            ['Vendas hoje','R$ '.number_format($shift['revenue'],2,',','.'), $shift['previous'] ? sprintf('%+.1f%% vs. semana passada',100*($shift['revenue']/$shift['previous']-1)) : 'Sem vendas na semana anterior'],
            ['Pedidos hoje',$todayOrders->count(),$shift['pending']->sum().' aguardando aceite'],
            ['Ticket médio','R$ '.number_format($shift['ticket'],2,',','.'),'Pedidos confirmados'],
            ['Preparo / entrega', (isset($shift['minutes']) ? round($shift['minutes']).' min' : '—').' / '.(isset($shift['travel']) ? round($shift['travel']).' min' : '—'),$shift['delayed'].' atrasados']
        ] as [$label,$value,$detail])
            <div class="rounded-xl border p-4">
                <p class="text-sm">{{ $label }}</p><p class="my-1 break-words text-xl font-bold">{{ $value }}</p>
                <p @class(['text-xs','text-red-700 dark:text-red-300'=>$loop->last && $shift['delayed']])>{{ $detail }}</p>
            </div>
        @endforeach
    </div>
    @if($alerts)
        <div class="rounded-xl border p-4">
            <h2 class="font-semibold">Precisa de você agora</h2>
            @foreach($alerts as [$text,$route])
                <a class="flex justify-between gap-3 py-2 text-sm" href="{{ route($route) }}">{{ $text }}<span class="underline">Abrir</span></a>
            @endforeach
        </div>
    @endif
    <div class="grid gap-4 lg:grid-cols-2">
        <div class="min-w-0 rounded-xl border p-4">
            <h2 class="font-semibold">Vendas por hora</h2>
            <p class="mb-3 text-xs"><span class="text-brand-700 dark:text-brand-300">Hoje</span> · Mesmo dia da semana anterior em cinza</p>
            @php($peak = max(1,$shift['hours']->max(),$shift['comparison']->max()))
            <div class="flex h-24 gap-0.5">
                @foreach(range(0,23) as $h)
                    @php($a = $shift['hours']->get($h,0))
                    @php($b = $shift['comparison']->get($h,0))
                    <div class="flex flex-1 items-end" title="{{ $h }}h · R$ {{ number_format($a,2,',','.') }} vs. R$ {{ number_format($b,2,',','.') }}">
                        <span class="sr-only">{{ $h }}h, hoje {{ $a }}, antes {{ $b }}</span>
                        <div class="w-1/2 bg-brand-600" style="height:{{ 100*$a/$peak }}%"></div>
                        <div class="w-1/2 bg-neutral-400" style="height:{{ 100*$b/$peak }}%"></div>
                    </div>
                @endforeach
            </div>
            <div class="flex justify-between border-t text-xs"><span>0h</span><span>6h</span><span>12h</span><span>18h</span><span>23h</span></div>
        </div>
        <div class="rounded-xl border p-4">
            <h2 class="font-semibold">Vendas por canal</h2>
            @forelse ($shift['mix'] as $channel=>$value)
                <div class="mt-2 flex justify-between gap-2 text-sm"><span>{{ $channel }}</span>
                    <span>R$ {{ number_format($value,2,',','.') }} · {{ round(100*$value/max(0.01,$shift['revenue']),1) }}%</span>
                </div>
            @empty<p class="mt-2 text-sm">Sem vendas confirmadas hoje.</p>@endforelse
        </div>
    </div>
</section>
