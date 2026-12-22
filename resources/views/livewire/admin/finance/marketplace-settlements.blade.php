@php
    use App\Support\Money;
    $statusLabel = ['matched' => 'Bateu', 'adjusted' => 'Ajustado', 'unmatched' => 'Sem pedido'];
@endphp
<div class="space-y-4">
    <x-admin.page-header title="Repasse dos marketplaces" description="Compare a comissão que o marketplace cobrou de fato com a prevista nas vendas e corrija a diferença." />

    <x-admin.finance-nav current="marketplace-settlements" />

    <x-admin.form-card padding="p-4 space-y-3" aria-label="Importar relatório">
        <div class="grid gap-3 sm:grid-cols-3">
            <flux:select wire:model.live="channel" label="Marketplace">
                @foreach ($channels as $c)
                    <flux:select.option value="{{ $c->value }}">{{ $c->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            <div class="min-w-0 sm:col-span-2" wire:key="report-{{ $channel }}">
                <flux:input type="file" class="w-full min-w-0 max-w-full" wire:model="upload" accept=".csv,.txt" label="Relatório de repasse (CSV do portal, até 5 MB)" />
                @error('upload') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>
        </div>

        @if ($needsMap)
            <div class="rounded-lg border border-zinc-200 p-3 space-y-3 dark:border-zinc-700">
                <p class="text-sm font-medium">Qual coluna é cada informação?</p>
                <div class="grid gap-3 sm:grid-cols-3">
                    @foreach (['order' => 'Número do pedido *', 'commission' => 'Comissão cobrada', 'gross' => 'Valor bruto', 'net' => 'Valor líquido repassado', 'ref' => 'Código do repasse (opcional)'] as $key => $label)
                        <flux:select wire:model.live="map.{{ $key }}" :label="$label">
                            <flux:select.option value="">-</flux:select.option>
                            @foreach ($header as $i => $name)
                                <flux:select.option value="{{ $i + 1 }}">{{ $name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endforeach
                    <flux:select wire:model.live="map.has_header" label="Primeira linha">
                        <flux:select.option value="1">É cabeçalho</flux:select.option>
                        <flux:select.option value="0">Já é pedido</flux:select.option>
                    </flux:select>
                </div>
                <x-admin.finance-csv-preview :rows="$this->previewRows" />
                <p class="text-xs text-zinc-600 dark:text-zinc-300">Sem a coluna de comissão, ela sai de bruto menos líquido. O número do pedido é o do marketplace (o mesmo que aparece no pedido importado).</p>
                @error('map') <p role="alert" class="text-sm text-red-600">{{ $message }}</p> @enderror
            </div>
        @endif

        <flux:button variant="primary" icon="arrow-up-tray" wire:click="import" wire:loading.attr="disabled" wire:target="import" :disabled="! $upload">
            {{ $needsMap ? 'Conciliar repasse' : 'Ler arquivo' }}
        </flux:button>
    </x-admin.form-card>

    @if ($result)
        <x-admin.alert :variant="$result['unmatched'] ? 'warning' : 'success'" icon="check-circle">
            
                {{ $result['matched'] }} bateram, {{ $result['adjusted'] }} ajustados, {{ $result['unmatched'] }} sem pedido, {{ $result['skipped'] }} já conciliados antes.
                Diferença total na comissão: {{ Money::format($result['difference']) }} {{ $result['difference'] > 0 ? '(cobrou a mais)' : ($result['difference'] < 0 ? '(cobrou a menos)' : '') }}.
            
        </x-admin.alert>
    @endif

    <div class="bg-white border rounded-xl shadow-sm overflow-x-auto dark:bg-zinc-800 dark:border-zinc-700">
        <div class="p-3 border-b dark:border-zinc-700 max-w-xs">
            <flux:select wire:model.live="statusFilter" label="Situação">
                <flux:select.option value="">Todas</flux:select.option>
                <flux:select.option value="adjusted">Ajustados</flux:select.option>
                <flux:select.option value="unmatched">Sem pedido</flux:select.option>
                <flux:select.option value="matched">Bateram</flux:select.option>
            </flux:select>
        </div>
        <table aria-label="Repasses do marketplace" class="min-w-full text-sm table-stack">
            <thead>
                <tr class="text-xs uppercase tracking-wide text-neutral-500">
                    <th scope="col" class="px-4 py-2 text-left font-medium">Pedido</th>
                    <th scope="col" class="px-4 py-2 text-right font-medium">Previsto</th>
                    <th scope="col" class="px-4 py-2 text-right font-medium">Cobrado</th>
                    <th scope="col" class="px-4 py-2 text-right font-medium">Diferença</th>
                    <th scope="col" class="px-4 py-2 text-left font-medium">Situação</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr wire:key="ms-{{ $row->id }}" class="border-t border-neutral-100 dark:border-zinc-700">
                        <td data-label="Pedido" class="px-4 py-2">{{ $row->order_ref }}</td>
                        <td data-label="Previsto" class="px-4 py-2 text-right whitespace-nowrap">{{ Money::format(Money::toCents($row->expected_fee)) }}</td>
                        <td data-label="Cobrado" class="px-4 py-2 text-right whitespace-nowrap">{{ Money::format(Money::toCents($row->commission)) }}</td>
                        <td data-label="Diferença" class="px-4 py-2 text-right whitespace-nowrap {{ Money::toCents($row->difference) > 0 ? 'text-red-600 dark:text-red-400' : '' }}">{{ Money::format(Money::toCents($row->difference)) }}</td>
                        <td data-label="Situação" class="px-4 py-2">
                            <span class="font-medium">{{ $statusLabel[$row->status] ?? $row->status }}</span>
                            @if ($row->reason)<span class="block text-xs text-neutral-500">{{ $row->reason }}</span>@endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-4 py-6 text-center text-neutral-500">Nenhum repasse conciliado ainda.</td></tr>
                @endforelse
            </tbody>
        </table>
        <div class="p-3">{{ $rows->links() }}</div>
    </div>
</div>
