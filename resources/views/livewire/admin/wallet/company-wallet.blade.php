<div class="w-full space-y-6">

    <x-admin.page-header title="Carteira" description="Histórico dos pagamentos online. Saque e antecipação são feitos no portal Vindi.">
        <x-slot:actions>
            <x-admin.button icon="arrow-top-right-on-square" :href="config('payments.vindi_portal_url')" target="_blank" rel="noopener noreferrer">
                Ver saldo
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    {{--
    <div class="bg-white border rounded-xl shadow-sm p-6 dark:bg-zinc-800 dark:border-zinc-700">
        <h2 class="font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300">Disponível para Saque</h2>

        <p class="text-3xl font-bold text-neutral-900 dark:text-white mt-3">
            R$ {{ number_format($availableBalance, 2, ',', '.') }}
        </p>
        <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-1">Já liberado e pronto para saque</p>

        <a
            href="{{ config('payments.vindi_portal_url') }}"
            target="_blank"
            rel="noopener noreferrer"
            class="mt-4 w-full inline-flex items-center justify-center gap-2 px-4 py-2 bg-brand-500 text-white text-sm font-semibold rounded-lg hover:bg-brand-600 transition"
        >
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/>
            </svg>
            Acessar Painel Yapay
        </a>
    </div>
    --}}

    {{--
    <div class="bg-white border rounded-xl shadow-sm p-6 dark:bg-zinc-800 dark:border-zinc-700">
        <h2 class="font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300">Total a Receber</h2>
        <p class="text-3xl font-bold text-brand-600 dark:text-brand-400 mt-3">
            R$ {{ number_format($pendingBalance, 2, ',', '.') }}
        </p>
        <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-1">Em carência, liberado em breve</p>
    </div>
    --}}

    {{-- Histórico de movimentações (créditos, saques e estornos) --}}
    <div class="bg-white border rounded-xl shadow-sm p-6 dark:bg-zinc-800 dark:border-zinc-700">
        <h2 class="font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300 mb-4">Histórico de Movimentações</h2>

        @if($transactions->isEmpty())
            <p class="text-sm text-neutral-500 dark:text-neutral-400 text-center py-8">Nenhuma movimentação ainda. Os pedidos pagos online (Pix ou cartão pelo chat) aparecem aqui; dinheiro e maquininha vão direto para você.</p>
        @else
            <div class="space-y-2">
                @foreach($transactions as $transaction)
                    @php
                        $refunded = $transaction->status === 'refunded';
                        $fees = max(0.0, (float) $transaction->value - (float) $transaction->net_value);
                        $releasing = ! $refunded && $transaction->release_date && $transaction->release_date->isFuture();
                    @endphp
                    <div class="flex items-center justify-between gap-3 py-2 border-b border-neutral-100 dark:border-zinc-700 last:border-0">
                        <div class="min-w-0">
                            <p class="text-sm text-neutral-800 dark:text-neutral-200">{{ $transaction->description }}</p>
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                {{ $transaction->created_at->format('d/m/Y H:i') }}
                                @if($refunded)
                                    · Estornado
                                @elseif($releasing)
                                    · Libera em {{ $transaction->release_date->format('d/m/Y') }}
                                @endif
                            </p>
                        </div>
                        <div class="text-right shrink-0">
                            <span @class([
                                'text-sm font-semibold',
                                'text-green-700 dark:text-green-400' => ! $refunded,
                                'text-red-500 dark:text-red-400 line-through' => $refunded,
                            ])>
                                {{ $refunded ? '-' : '+' }} R$ {{ number_format((float) $transaction->value, 2, ',', '.') }}
                            </span>
                            @if($fees > 0 && ! $refunded)
                                <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                    Taxas R$ {{ number_format($fees, 2, ',', '.') }} · líquido R$ {{ number_format((float) $transaction->net_value, 2, ',', '.') }}
                                </p>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>

            @if($transactions->hasPages())
                <div class="mt-4">
                    {{ $transactions->links() }}
                </div>
            @endif
        @endif
    </div>

    {{-- Broadcast: atualiza saldo quando WalletBalanceUpdated disparar --}}
    <div
        wire:ignore
        x-data
        x-init="
            if (window.Echo) {
                window.Echo.private('wallet.{{ $companyId }}')
                    .listen('WalletBalanceUpdated', () => {
                        $wire.refreshWallet();
                    });
            }
        "
    ></div>

</div>
