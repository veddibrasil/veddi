@php
    $company = app()->bound('current.company') ? app('current.company') : null;
    $user = auth()->user();
    $canOpenTabs = $company && $company->pdv_module_enabled && ($user?->isSuperAdmin() || $user?->hasPermission('pdv.operate', $company) || ($company->waiter_module_enabled && $user?->hasPermission('pdv.waiter_operate', $company)));
    $canViewOrders = $user?->isSuperAdmin() || ($company && $user?->hasPermission('orders.view', $company));
@endphp
<div class="w-full min-w-0 space-y-6" wire:poll.10s>
    <x-admin.page-header :back-route="route(auth()->user()->isCompanyAdmin(app('current.company')) ? 'admin.kiosks.index' : 'admin.pdv')" title="Fila do caixa" description="Pedidos feitos no totem que aguardam pagamento no caixa." />
    <p class="text-sm text-neutral-600 dark:text-neutral-400">Quem opera o caixa recebe a senha no @if($canOpenTabs)<a href="{{ route('admin.pdv.tabs') }}" class="font-semibold underline">PDV › Comandas</a>@else<strong>PDV › Comandas</strong>@endif, na mesma tela das comandas. Aqui é a visão da fila; abrir o pedido também permite <strong>Confirmar pagamento</strong> (caixa aberto). O pedido só vai para a cozinha depois do pagamento.</p>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @forelse ($this->orders as $order)
            @if ($canViewOrders)
                <a href="{{ route('admin.orders.show', $order) }}" wire:key="q-{{ $order->id }}" wire:navigate
                   class="flex items-center justify-between gap-4 rounded-xl border border-neutral-200 bg-white p-5 shadow-sm hover:border-amber-400 dark:border-zinc-700 dark:bg-zinc-800">
            @else
                <div wire:key="q-{{ $order->id }}"
                     class="flex items-center justify-between gap-4 rounded-xl border border-neutral-200 bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-800">
            @endif
                <div>
                    <p class="text-xs uppercase tracking-wide text-neutral-500">Senha</p>
                    <p class="text-4xl font-bold text-neutral-900 dark:text-neutral-100">{{ str_pad((string) $order->pickup_code, 3, '0', STR_PAD_LEFT) }}</p>
                </div>
                <div class="text-right text-sm">
                    <p class="text-lg font-semibold">R$ {{ number_format((float) $order->total, 2, ',', '.') }}</p>
                    <p class="text-neutral-500">{{ $order->consumption === 'to_go' ? 'Para levar' : ($order->consumption === 'here' ? 'Comer aqui' : '') }}</p>
                    <p class="text-neutral-500">{{ $order->created_at->diffForHumans() }} · {{ $order->branch?->name }}</p>
                </div>
            @if ($canViewOrders)
                </a>
            @else
                </div>
            @endif
        @empty
            <x-admin.empty-state class="col-span-full" icon="banknotes" title="Nenhum pedido aguardando pagamento no caixa">
                Quando o cliente escolher pagar no caixa pelo totem, a senha aparece aqui sozinha.
            </x-admin.empty-state>
        @endforelse
    </div>
</div>
