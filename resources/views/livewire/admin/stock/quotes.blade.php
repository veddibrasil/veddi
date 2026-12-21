<div class="space-y-6">
    <x-admin.page-header
        title="Cotações de compra"
        subtitle="Envie a mesma lista para 2 ou 3 fornecedores, compare preços e converta os vencedores em entradas de estoque."
    />

    <x-admin.stock-nav current="shopping" />

    @if (session('status'))
        <x-admin.alert type="success">{{ session('status') }}</x-admin.alert>
    @endif

    @if ($canReceive)
        <form wire:submit="createQuote" class="rounded-xl border border-zinc-200 bg-white p-5 space-y-4 dark:border-zinc-700 dark:bg-zinc-900">
            <h2 class="text-base font-semibold">Nova cotação</h2>
            <div class="grid gap-3 sm:grid-cols-3">
                @if ($branches->count() > 1)
                    <flux:select wire:model.live="branchId" label="Filial">
                        @foreach ($branches as $b)
                            <option value="{{ $b->id }}">{{ $b->name }}</option>
                        @endforeach
                    </flux:select>
                @endif
                <flux:input wire:model="title" label="Título" required />
                <flux:input wire:model="expiresInDays" type="number" min="1" max="30" label="Validade (dias)" required />
            </div>

            <div>
                <p class="mb-2 text-sm font-medium">Fornecedores convidados</p>
                <div class="flex flex-wrap gap-3">
                    @foreach ($suppliers as $s)
                        <label class="inline-flex items-center gap-1.5 text-sm">
                            <input type="checkbox" wire:model="selectedSupplierIds" value="{{ $s->id }}" class="rounded border-zinc-300 text-brand-600" />
                            <span>{{ $s->name }}</span>
                        </label>
                    @endforeach
                </div>
            </div>

            <div class="space-y-2">
                <p class="text-sm font-medium">Itens</p>
                @foreach ($quoteLines as $idx => $line)
                    <div class="grid gap-2 sm:grid-cols-4" wire:key="qline-{{ $idx }}">
                        <div class="sm:col-span-2">
                            <flux:select wire:model="quoteLines.{{ $idx }}.stock_item_id">
                                <option value="">Escolha o insumo...</option>
                                @foreach ($stockItems as $si)
                                    <option value="{{ $si->id }}">{{ $si->name }} ({{ $si->unit }})</option>
                                @endforeach
                            </flux:select>
                        </div>
                        <flux:input wire:model="quoteLines.{{ $idx }}.quantity" type="number" step="0.001" min="0.001" placeholder="Qtd" />
                        <flux:button type="button" variant="ghost" wire:click="removeLine({{ $idx }})">Remover</flux:button>
                    </div>
                @endforeach
                <flux:button type="button" size="sm" variant="ghost" wire:click="addLine">+ Adicionar item</flux:button>
            </div>

            <flux:button type="submit" variant="primary">Gerar cotação e links</flux:button>
        </form>
    @endif

    @if ($activeQuote)
        <div class="rounded-xl border border-zinc-200 bg-white p-5 space-y-4 dark:border-zinc-700 dark:bg-zinc-900">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-base font-semibold">{{ $activeQuote->title }}</h2>
                    <p class="text-xs text-zinc-500">Status: {{ $activeQuote->status }} · Expira em {{ $activeQuote->expires_at?->format('d/m/Y H:i') }}</p>
                </div>
                @if ($canReceive && $activeQuote->status !== 'converted')
                    <flux:button variant="primary" size="sm" wire:click="convertBestToEntries({{ $activeQuote->id }})">
                        Gerar entradas dos menores preços
                    </flux:button>
                @endif
            </div>

            <div class="space-y-2">
                <p class="text-xs font-semibold uppercase text-zinc-500">Links individuais dos fornecedores</p>
                <div class="grid gap-2 sm:grid-cols-2">
                    @foreach ($activeQuote->invites as $invite)
                        @php $url = $invite->publicUrl(); @endphp
                        <div class="flex items-center justify-between gap-2 rounded-lg border border-zinc-200 px-3 py-2 text-sm dark:border-zinc-700">
                            <div>
                                <div class="font-medium">{{ $invite->supplier?->name }}</div>
                                <div class="text-xs text-zinc-500">
                                    {{ $invite->responded_at ? 'Respondido em '.$invite->responded_at->format('d/m H:i') : 'Aguardando resposta' }}
                                </div>
                            </div>
                            @if ($url)
                                <a href="{{ $url }}" target="_blank" class="text-xs font-medium text-brand-600 hover:underline">Abrir link</a>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="table-stack w-full text-left text-sm">
                    <thead class="border-b bg-zinc-50 text-xs uppercase text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800/50">
                        <tr>
                            <th class="px-3 py-2">Item</th>
                            <th class="px-3 py-2">Qtd</th>
                            @foreach ($activeQuote->invites as $inv)
                                <th class="px-3 py-2">{{ $inv->supplier?->name }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                        @foreach ($activeQuote->items as $item)
                            @php $bestInvId = $comparison['best_price_by_item'][$item->id]['invite_id'] ?? null; @endphp
                            <tr>
                                <td class="px-3 py-2 font-medium" data-label="Item">{{ $item->stockItem?->name }}</td>
                                <td class="px-3 py-2 num" data-label="Qtd">{{ number_format((float) $item->quantity, 2, ',', '.') }} {{ $item->unit_name }}</td>
                                @foreach ($activeQuote->invites as $inv)
                                    @php $resp = $inv->responses->firstWhere('quote_item_id', $item->id); @endphp
                                    <td class="px-3 py-2 num {{ $bestInvId === $inv->id ? 'font-bold text-emerald-600' : '' }}" data-label="{{ $inv->supplier?->name }}">
                                        @if ($resp && $resp->available)
                                            R$ {{ number_format($resp->unit_price_cents / 100, 2, ',', '.') }}
                                        @elseif ($resp)
                                            Indisponível
                                        @else
                                            —
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
