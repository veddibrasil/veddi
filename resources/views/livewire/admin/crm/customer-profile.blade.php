@php
    use App\Support\Money;
@endphp

<div class="space-y-6">
    <x-admin.page-header
        :title="$customer->name ?: 'Cliente sem nome'"
        :description="$customer->phone"
        :back-route="route('admin.crm.customers')"
        back-label="Voltar para Clientes"
    >
        <x-slot:badge>
            @if($customer->rfm_segment && isset($segments[$customer->rfm_segment]))
                <span class="inline-flex rounded-full bg-brand-100 px-2 py-0.5 text-xs font-semibold text-brand-800 dark:bg-brand-900/40 dark:text-brand-300">{{ $segments[$customer->rfm_segment] }}</span>
            @endif
        </x-slot:badge>
    </x-admin.page-header>

    <x-admin.flash-status />
    <x-admin.flash-error />

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <x-admin.stat-card label="Pedidos" :value="(int) $customer->orders_count_cached" />
        <x-admin.stat-card label="Total gasto" :value="Money::format((int) $customer->total_spent_cents_cached)" />
        <x-admin.stat-card label="Ticket médio" :value="Money::format(Money::toCents($profile['avg_ticket']))" />
        <x-admin.stat-card
            label="Último pedido"
            :value="$customer->last_order_at?->format('d/m/Y') ?? '—'"
            :hint="$customer->first_order_at ? 'Cliente desde '.$customer->first_order_at->format('d/m/Y') : null"
        />
    </div>

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <x-admin.form-card title="Últimos pedidos" padding="p-0">
                @if($profile['orders']->isEmpty())
                    <p class="px-6 pb-6 text-sm text-neutral-500 dark:text-neutral-400">Nenhum pedido ainda.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="table-stack min-w-full divide-y divide-neutral-200 text-sm dark:divide-zinc-700">
                            <thead>
                                <tr class="bg-neutral-50 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:bg-zinc-900/40 dark:text-neutral-400">
                                    <th class="px-3 py-3">Pedido</th>
                                    <th class="px-3 py-3">Data</th>
                                    <th class="px-3 py-3">Canal</th>
                                    <th class="px-3 py-3">Status</th>
                                    <th class="px-3 py-3 text-right">Total</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-neutral-200 dark:divide-zinc-700">
                                @foreach($profile['orders'] as $order)
                                    <tr wire:key="crm-o-{{ $order->id }}">
                                        <td data-label="Pedido" class="px-3 py-2">
                                            <a href="{{ route('admin.orders.show', $order->id) }}" wire:navigate class="inline-flex min-h-8 max-sm:min-h-11 items-center font-medium text-brand-600 hover:underline dark:text-brand-300">#{{ $order->order_number ?? $order->id }}</a>
                                        </td>
                                        <td data-label="Data" class="px-3 py-2">{{ $order->created_at?->format('d/m/Y H:i') }}</td>
                                        <td data-label="Canal" class="px-3 py-2">{{ $order->channel instanceof \App\Enums\OrderChannel ? $order->channel->label() : (\App\Enums\OrderChannel::tryFrom((string) $order->channel)?->label() ?? '—') }}</td>
                                        <td data-label="Status" class="px-3 py-2"><x-admin.order-status :order="$order" /></td>
                                        <td data-label="Total" class="px-3 py-2 text-right num">{{ Money::format(Money::toCents($order->total)) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-admin.form-card>
        </div>

        <div class="space-y-6">
            <x-admin.form-card title="Preferidos">
                @forelse($profile['favorites'] as $favorite)
                    <div class="flex items-center justify-between gap-3 text-sm">
                        <span class="text-neutral-700 dark:text-neutral-200">{{ $favorite->name }}</span>
                        <span class="num text-neutral-500 dark:text-neutral-400">{{ rtrim(rtrim(number_format((float) $favorite->qty, 2, ',', '.'), '0'), ',') }}×</span>
                    </div>
                @empty
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">Sem itens ainda.</p>
                @endforelse
            </x-admin.form-card>

            <x-admin.form-card title="E-mail marketing">
                @if($customer->canReceiveEmailMarketing() && ! $suppressed && $suppressionReason !== 'manual')
                    <p class="text-sm text-green-700 dark:text-green-400">
                        Aceita receber e-mails desde {{ $customer->email_marketing_opt_in_at->format('d/m/Y') }}
                        @if($customer->email_marketing_opt_in_source === 'manual') (registrado no painel) @endif.
                    </p>
                @elseif($suppressed)
                    <p class="text-sm text-neutral-600 dark:text-neutral-300">
                        {{ $suppressionReason === 'unsubscribe' ? 'O cliente pediu para sair. Só ele pode voltar, pelo link do último e-mail.' : 'Este e-mail foi bloqueado por falha de entrega ou reclamação.' }}
                    </p>
                @else
                    <p class="text-sm text-neutral-600 dark:text-neutral-300">Sem consentimento: não recebe campanhas.</p>
                @endif

                @if($canManage)
                    <form wire:submit="saveEmail" class="flex flex-wrap items-end gap-2">
                        <div class="min-w-44 flex-1">
                            <flux:input wire:model="email" type="email" label="E-mail do cliente" autocomplete="off" />
                        </div>
                        <x-admin.button type="submit" variant="outline" wire:loading.attr="disabled" wire:target="saveEmail">Salvar e-mail</x-admin.button>
                    </form>

                    @if($customer->canReceiveEmailMarketing() && ! $suppressed && $suppressionReason !== 'manual')
                        <flux:button wire:click="revokeConsent" wire:confirm="O cliente não vai mais receber e-mails da loja. Continuar?" variant="danger" size="sm">Remover consentimento</flux:button>
                    @elseif(filled($customer->email) && ! $suppressed)
                        <div class="space-y-2">
                            <flux:checkbox wire:model="consentConfirmed" label="O cliente autorizou receber novidades e promoções da loja por e-mail." />
                            @error('consentConfirmed') <p role="alert" class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                            <x-admin.button wire:click="registerConsent" wire:loading.attr="disabled" wire:target="registerConsent" size="sm">Registrar consentimento</x-admin.button>
                        </div>
                    @elseif(blank($customer->email))
                        <p class="text-xs text-neutral-600 dark:text-neutral-400">Informe e salve um e-mail acima para registrar o consentimento de envio.</p>
                    @endif
                @endif
            </x-admin.form-card>
        </div>
    </div>
</div>
