@php
    use App\Support\Money;

    $segmentStyles = [
        'champion' => 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300',
        'returning' => 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300',
        'new' => 'bg-violet-100 text-violet-800 dark:bg-violet-900/40 dark:text-violet-300',
        'at_risk' => 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
        'lost' => 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300',
    ];
@endphp

<div class="space-y-6">
    <x-admin.page-header
        title="Clientes"
        description="Quem compra na sua loja (chat, PDV, totem e API), separado por frequência e recência."
    >
        <x-slot:actions>
            @if($canManage)
                <flux:button wire:click="refreshSegments" icon="arrow-path" wire:loading.attr="disabled" wire:target="refreshSegments">Atualizar segmentos</flux:button>
            @endif
            @if($canCampaigns)
                <flux:button :href="route('admin.crm.campaigns')" wire:navigate variant="primary" icon="envelope">Campanhas</flux:button>
            @endif
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.flash-status />
    <x-admin.flash-error />

    <x-admin.alert variant="info" icon="information-circle" heading="Clientes de iFood, 99Food e Keeta ficam de fora">
        O cliente do marketplace é da plataforma, e o contrato não permite usar os dados dele para marketing da loja. E-mail só vai para quem autorizou ({{ $consentCount }} {{ $consentCount === 1 ? 'cliente' : 'clientes' }} hoje).
    </x-admin.alert>

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
        @foreach($segments as $key => $label)
            <button
                type="button"
                wire:click="toggleSegment('{{ $key }}')"
                aria-pressed="{{ $segment === $key ? 'true' : 'false' }}"
                class="rounded-xl border bg-white p-4 text-left shadow-sm transition-colors hover:border-brand-300 focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand-500 dark:border-zinc-700 dark:bg-zinc-800 {{ $segment === $key ? 'border-brand-500 ring-1 ring-brand-500' : '' }}"
            >
                <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold {{ $segmentStyles[$key] }}">{{ $label }}</span>
                <p class="mt-2 text-2xl font-bold num text-neutral-800 dark:text-neutral-100">{{ number_format($segmentCounts[$key] ?? 0, 0, ',', '.') }}</p>
            </button>
        @endforeach
    </div>

    <x-admin.filter-card cols="sm:grid-cols-2 lg:grid-cols-3" :count="$customers->total()">
        <flux:input wire:model.live.debounce.400ms="search" label="Buscar" placeholder="Nome, e-mail ou telefone" icon="magnifying-glass" />
        <flux:select wire:model.live="segment" label="Segmento">
            <option value="">Todos</option>
            @foreach($segments as $key => $label)
                <option value="{{ $key }}">{{ $label }}</option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="consent" label="E-mail marketing">
            @foreach(\App\Livewire\Admin\Crm\Customers::CONSENT_FILTERS as $value => $label)
                <option value="{{ $value }}">{{ $label }}</option>
            @endforeach
        </flux:select>
    </x-admin.filter-card>

    @if($customers->isEmpty())
        <x-admin.empty-state title="Nenhum cliente encontrado" icon="users">
            Clientes aparecem aqui depois do primeiro pedido pelo chat, PDV (com cliente identificado), totem ou API. Use "Atualizar segmentos" para recalcular agora.
        </x-admin.empty-state>
    @else
        <div class="overflow-x-auto rounded-xl border bg-white dark:border-zinc-700 dark:bg-zinc-800">
            <table class="table-stack min-w-full divide-y divide-neutral-200 text-sm dark:divide-zinc-700">
                <thead>
                    <tr class="bg-neutral-50 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:bg-zinc-900/40 dark:text-neutral-400">
                        <th class="px-3 py-3">Cliente</th>
                        <th class="px-3 py-3">Segmento</th>
                        <th class="px-3 py-3 text-right">Pedidos</th>
                        <th class="px-3 py-3 text-right">Total gasto</th>
                        <th class="px-3 py-3">Último pedido</th>
                        <th class="px-3 py-3">E-mail</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-200 dark:divide-zinc-700">
                    @foreach($customers as $customer)
                        <tr wire:key="crm-c-{{ $customer->id }}">
                            <td data-label="Cliente" class="px-3 py-2">
                                <a href="{{ route('admin.crm.customers.show', $customer->id) }}" wire:navigate class="inline-flex min-h-8 max-sm:min-h-11 items-center font-medium text-neutral-800 hover:text-brand-600 hover:underline dark:text-neutral-100">
                                    {{ $customer->name ?: 'Sem nome' }}
                                </a>
                                <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ $customer->phone }}</p>
                            </td>
                            <td data-label="Segmento" class="px-3 py-2">
                                @if($customer->rfm_segment && isset($segments[$customer->rfm_segment]))
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold {{ $segmentStyles[$customer->rfm_segment] }}">{{ $segments[$customer->rfm_segment] }}</span>
                                @else
                                    <span class="text-xs text-neutral-400">Sem pedido próprio</span>
                                @endif
                            </td>
                            <td data-label="Pedidos" class="px-3 py-2 text-right num">{{ (int) $customer->orders_count_cached }}</td>
                            <td data-label="Total gasto" class="px-3 py-2 text-right num">{{ Money::format((int) $customer->total_spent_cents_cached) }}</td>
                            <td data-label="Último pedido" class="px-3 py-2">{{ $customer->last_order_at?->format('d/m/Y') ?? '—' }}</td>
                            <td data-label="E-mail" class="px-3 py-2">
                                @if($customer->canReceiveEmailMarketing())
                                    <span class="inline-flex rounded-full bg-green-100 px-2 py-0.5 text-xs font-semibold text-green-800 dark:bg-green-900/40 dark:text-green-300">Aceita</span>
                                @elseif($customer->email_marketing_opt_out_at)
                                    <span class="inline-flex rounded-full bg-neutral-100 px-2 py-0.5 text-xs font-semibold text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300">Saiu</span>
                                @else
                                    <span class="text-xs text-neutral-400">—</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div>{{ $customers->links() }}</div>
    @endif
</div>
