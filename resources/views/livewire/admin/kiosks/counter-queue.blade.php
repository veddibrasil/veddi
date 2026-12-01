<div class="w-full min-w-0 space-y-6" wire:poll.10s>
    <x-admin.page-header title="Totem — aguardando pagamento no caixa" />
    <p class="text-sm text-neutral-600 dark:text-neutral-400">Quem opera o caixa recebe a senha no <a href="{{ route('admin.pdv.tabs') }}" class="font-semibold underline">PDV › Comandas</a>, na mesma tela das comandas. Aqui é a visão da fila; abrir o pedido também permite <strong>Confirmar pagamento</strong> (caixa aberto). O pedido só vai para a cozinha depois do pagamento.</p>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @forelse ($this->orders as $order)
            <a href="{{ route('admin.orders.show', $order) }}" wire:key="q-{{ $order->id }}" wire:navigate
               class="flex items-center justify-between gap-4 rounded-xl border border-neutral-200 bg-white p-5 shadow-sm hover:border-amber-400 dark:border-zinc-700 dark:bg-zinc-800">
                <div>
                    <p class="text-xs uppercase tracking-wide text-neutral-500">Senha</p>
                    <p class="text-4xl font-bold text-neutral-900 dark:text-neutral-100">{{ str_pad((string) $order->pickup_code, 3, '0', STR_PAD_LEFT) }}</p>
                </div>
                <div class="text-right text-sm">
                    <p class="text-lg font-semibold">R$ {{ number_format((float) $order->total, 2, ',', '.') }}</p>
                    <p class="text-neutral-500">{{ $order->consumption === 'to_go' ? 'Para levar' : ($order->consumption === 'here' ? 'Comer aqui' : '') }}</p>
                    <p class="text-neutral-500">{{ $order->created_at->diffForHumans() }} · {{ $order->branch?->name }}</p>
                </div>
            </a>
        @empty
            <p class="text-sm text-neutral-600 dark:text-neutral-400">Nenhum pedido aguardando pagamento no caixa.</p>
        @endforelse
    </div>
</div>
