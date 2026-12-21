@php
    use App\Support\Money;

    $statusLabels = [
        'draft' => ['Rascunho', 'bg-neutral-100 text-neutral-700 dark:bg-zinc-700 dark:text-neutral-200'],
        'sending' => ['Enviando', 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300'],
        'sent' => ['Enviada', 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300'],
        'active' => ['Ligada', 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300'],
        'paused' => ['Pausada', 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300'],
        'cancelled' => ['Cancelada', 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300'],
    ];
@endphp

<div class="space-y-6" @if($campaigns->contains('status', 'sending')) wire:poll.5s.visible @endif>
    <x-admin.page-header
        title="Campanhas"
        description="E-mails para os clientes que autorizaram receber novidades da loja."
        :back-route="route('admin.crm.customers')"
        back-label="Voltar para Clientes"
    >
        <x-slot:actions>
            <x-admin.button :href="route('admin.crm.campaigns.create')" wire:navigate icon="plus">Nova campanha</x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.flash-status />
    <x-admin.flash-error />

    <section class="space-y-3">
        <h2 class="text-sm font-semibold uppercase tracking-wide text-neutral-600 dark:text-neutral-300">Automações</h2>
        <div class="grid gap-3 md:grid-cols-2">
            @foreach($automations as $automation)
                <div wire:key="crm-auto-{{ $automation->id }}" class="space-y-3 rounded-xl border bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-800">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="font-semibold text-neutral-800 dark:text-neutral-100">{{ $triggers[$automation->automation_trigger] ?? $automation->name }}</p>
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                @if($automation->automation_trigger === 'winback')
                                    Uma vez por cliente, quando ele passa a "Em risco" (sem pedir há {{ config('crm.rfm.at_risk_after_days') }} dias).
                                @else
                                    Um a três dias depois do primeiro pedido do cliente.
                                @endif
                            </p>
                        </div>
                        <span class="inline-flex shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold {{ $statusLabels[$automation->status][1] ?? '' }}">{{ $statusLabels[$automation->status][0] ?? $automation->status }}</span>
                    </div>
                    <p class="text-xs text-neutral-500 dark:text-neutral-400 num">
                        {{ $automation->sent_count }} enviados · {{ $automation->attributed_orders_count }} pedidos · {{ Money::format((int) $automation->attributed_revenue_cents) }}
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <flux:button size="sm" :href="route('admin.crm.campaigns.edit', $automation->id)" wire:navigate>Editar texto</flux:button>
                        <flux:button size="sm" wire:click="toggleAutomation({{ $automation->id }})" wire:loading.attr="disabled" wire:target="toggleAutomation({{ $automation->id }})" :variant="$automation->status === 'active' ? 'ghost' : 'primary'">
                            {{ $automation->status === 'active' ? 'Pausar' : 'Ligar' }}
                        </flux:button>
                    </div>
                </div>
            @endforeach
        </div>
    </section>

    <section class="space-y-3">
        <h2 class="text-sm font-semibold uppercase tracking-wide text-neutral-600 dark:text-neutral-300">Campanhas</h2>

        @if($campaigns->isEmpty())
            <x-admin.empty-state title="Nenhuma campanha ainda" icon="envelope">
                Escolha um segmento (por exemplo "Em risco") e mande uma novidade ou promoção.
                <x-slot:action>
                    <x-admin.button :href="route('admin.crm.campaigns.create')" wire:navigate icon="plus">Nova campanha</x-admin.button>
                </x-slot:action>
            </x-admin.empty-state>
        @else
            <div class="overflow-x-auto rounded-xl border bg-white dark:border-zinc-700 dark:bg-zinc-800">
                <table class="table-stack min-w-full divide-y divide-neutral-200 text-sm dark:divide-zinc-700">
                    <thead>
                        <tr class="bg-neutral-50 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:bg-zinc-900/40 dark:text-neutral-400">
                            <th class="px-3 py-3">Campanha</th>
                            <th class="px-3 py-3">Status</th>
                            <th class="px-3 py-3 text-right">Enviados</th>
                            <th class="px-3 py-3 text-right">Falhas</th>
                            <th class="px-3 py-3 text-right">Pedidos (7 dias)</th>
                            <th class="px-3 py-3 text-right">Receita</th>
                            <th class="px-3 py-3"><span class="sr-only">Ações</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-200 dark:divide-zinc-700">
                        @foreach($campaigns as $campaign)
                            <tr wire:key="crm-camp-{{ $campaign->id }}">
                                <td data-label="Campanha" class="px-3 py-2">
                                    <p class="font-medium text-neutral-800 dark:text-neutral-100">{{ $campaign->name }}</p>
                                    <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ $campaign->sent_at?->format('d/m/Y H:i') ?? 'Não enviada' }}</p>
                                </td>
                                <td data-label="Status" class="px-3 py-2">
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold {{ $statusLabels[$campaign->status][1] ?? '' }}">{{ $statusLabels[$campaign->status][0] ?? $campaign->status }}</span>
                                </td>
                                <td data-label="Enviados" class="px-3 py-2 text-right num">{{ $campaign->sent_count }} / {{ $campaign->recipients_count }}</td>
                                <td data-label="Falhas" class="px-3 py-2 text-right num">{{ $campaign->failed_count }}</td>
                                <td data-label="Pedidos (7 dias)" class="px-3 py-2 text-right num">{{ $campaign->attributed_orders_count }}</td>
                                <td data-label="Receita" class="px-3 py-2 text-right num">{{ Money::format((int) $campaign->attributed_revenue_cents) }}</td>
                                <td data-label="Ações" class="px-3 py-2 text-right">
                                    <div class="flex justify-end gap-2">
                                        <flux:button size="sm" :href="route('admin.crm.campaigns.edit', $campaign->id)" wire:navigate>{{ $campaign->status === 'draft' ? 'Editar' : 'Ver' }}</flux:button>
                                        @if($campaign->status === 'draft')
                                            <flux:button size="sm" variant="ghost" wire:click="deleteDraft({{ $campaign->id }})" wire:confirm="Excluir este rascunho?">Excluir</flux:button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</div>
