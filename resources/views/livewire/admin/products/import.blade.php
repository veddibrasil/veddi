<div class="space-y-6">
    <x-admin.page-header
        title="Importar cardápio"
        subtitle="Envie foto, PDF ou link do cardápio para extrair categorias e produtos com revisão antes de salvar."
    />

    @if (session('status'))
        <x-admin.alert type="success">{{ session('status') }}</x-admin.alert>
    @endif

    <form wire:submit="startExtraction" class="rounded-xl border border-zinc-200 bg-white p-5 space-y-4 dark:border-zinc-700 dark:bg-zinc-900">
        <div class="flex gap-2">
            <flux:button type="button" size="sm" :variant="$sourceType === 'url' ? 'primary' : 'ghost'" wire:click="$set('sourceType', 'url')">Link (URL)</flux:button>
            <flux:button type="button" size="sm" :variant="$sourceType !== 'url' ? 'primary' : 'ghost'" wire:click="$set('sourceType', 'image')">Foto ou PDF</flux:button>
        </div>

        @if ($sourceType === 'url')
            <flux:input wire:model="sourceUrl" type="url" label="URL pública do cardápio (https)" placeholder="https://..." />
        @else
            <flux:input wire:model="file" type="file" label="Arquivo (JPG, PNG, WEBP ou PDF até 10 MB)" />
        @endif

        @error('source') <p class="text-xs text-red-600">{{ $message }}</p> @enderror

        <flux:button type="submit" variant="primary">Extrair cardápio para revisão</flux:button>
    </form>

    @if ($activeJob && $reviewRows !== [])
        <div class="rounded-xl border border-zinc-200 bg-white p-5 space-y-4 dark:border-zinc-700 dark:bg-zinc-900">
            <div class="flex items-center justify-between gap-3">
                <h2 class="text-base font-semibold">Revisão dos itens extraídos</h2>
                <flux:button variant="primary" wire:click="applyImport">Importar itens selecionados</flux:button>
            </div>

            <table class="table-stack w-full text-left text-sm">
                <thead class="border-b bg-zinc-50 text-xs uppercase text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800/50">
                    <tr>
                        <th class="px-3 py-2">Incluir</th>
                        <th class="px-3 py-2">Categoria</th>
                        <th class="px-3 py-2">Produto</th>
                        <th class="px-3 py-2">Preço (R$)</th>
                    </tr>
                </thead>
                <tbody class="divide-y dark:divide-zinc-800">
                    @foreach ($reviewRows as $idx => $row)
                        <tr wire:key="rev-{{ $idx }}">
                            <td class="px-3 py-2" data-label="Incluir">
                                <input type="checkbox" wire:model="reviewRows.{{ $idx }}.selected" class="rounded border-zinc-300 text-brand-600" />
                            </td>
                            <td class="px-3 py-2" data-label="Categoria">
                                <flux:input wire:model="reviewRows.{{ $idx }}.category" />
                            </td>
                            <td class="px-3 py-2" data-label="Produto">
                                <flux:input wire:model="reviewRows.{{ $idx }}.name" />
                            </td>
                            <td class="px-3 py-2" data-label="Preço">
                                <flux:input wire:model="reviewRows.{{ $idx }}.price" type="number" step="0.01" min="0" />
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($jobs->isNotEmpty())
        <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
            <div class="border-b border-zinc-200 px-4 py-3 font-semibold dark:border-zinc-700">Importações recentes</div>
            <table class="table-stack w-full text-left text-sm">
                <thead class="bg-zinc-50 text-xs uppercase text-zinc-500 dark:bg-zinc-800/50">
                    <tr>
                        <th class="px-4 py-2">Tipo</th>
                        <th class="px-4 py-2">Status</th>
                        <th class="px-4 py-2">Data</th>
                        <th class="px-4 py-2 text-right">Ação</th>
                    </tr>
                </thead>
                <tbody class="divide-y dark:divide-zinc-800">
                    @foreach ($jobs as $j)
                        <tr>
                            <td class="px-4 py-2 uppercase" data-label="Tipo">{{ $j->source_type }}</td>
                            <td class="px-4 py-2" data-label="Status">
                                {{ $j->status }}
                                @if ($j->error_message)
                                    <div class="text-xs text-red-600">{{ $j->error_message }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-2 num" data-label="Data">{{ $j->created_at?->format('d/m H:i') }}</td>
                            <td class="px-4 py-2 text-right" data-label="Ação">
                                @if ($j->status === 'ready_for_review')
                                    <flux:button size="xs" variant="ghost" wire:click="selectJob({{ $j->id }})">Revisar</flux:button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
