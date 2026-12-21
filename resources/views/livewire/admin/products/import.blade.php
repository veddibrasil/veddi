@php
    $statusLabels = [
        'queued' => ['Na fila', 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300'],
        'extracting' => ['Lendo o cardápio...', 'bg-sky-100 text-sky-800 dark:bg-sky-900/40 dark:text-sky-200'],
        'ready_for_review' => ['Pronta para revisar', 'bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-200'],
        'applied' => ['Importada', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200'],
        'failed' => ['Não deu certo', 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-200'],
    ];
    $typeLabels = ['url' => 'Link', 'image' => 'Foto', 'pdf' => 'PDF', 'text' => 'Texto'];
    $selectedCount = collect($reviewRows)->filter(fn ($r) => ! empty($r['selected']))->count();
@endphp
<div class="space-y-6" @if ($hasPending) wire:poll.3s @endif>
    <x-admin.page-header
        title="Importar cardápio"
        description="Envie o link, uma foto ou um PDF do cardápio. Você confere cada item antes de salvar; nada entra no cardápio sem a sua revisão."
        :back-route="route('admin.products.index')"
        backLabel="Produtos"
    />

    @if (session('status'))
        <x-admin.alert variant="success">
            {{ session('status') }}
            @if (session('products_link'))
                <a href="{{ route('admin.products.index') }}" wire:navigate class="font-medium underline">Ver produtos</a>
            @endif
        </x-admin.alert>
    @endif

    @if (! $aiConfigured)
        <x-admin.alert variant="info">A leitura automática funciona melhor com links de página com texto e arquivos .txt. Para foto ou PDF, o resultado depende da IA da plataforma e pode vir vazio: confira sempre a revisão.</x-admin.alert>
    @endif

    <form wire:submit="startExtraction" class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex gap-2" role="group" aria-label="Origem do cardápio">
                <flux:button type="button" size="sm" class="max-sm:min-h-11" :variant="$sourceType === 'url' ? 'primary' : 'ghost'" aria-pressed="{{ $sourceType === 'url' ? 'true' : 'false' }}" wire:click="setSource('url')">Link (URL)</flux:button>
                <flux:button type="button" size="sm" class="max-sm:min-h-11" :variant="$sourceType !== 'url' ? 'primary' : 'ghost'" aria-pressed="{{ $sourceType !== 'url' ? 'true' : 'false' }}" wire:click="setSource('file')">Foto ou PDF</flux:button>
            </div>
            <span class="text-xs {{ $usedToday >= $dailyLimit ? 'text-red-600 dark:text-red-400' : 'text-zinc-500 dark:text-zinc-400' }}">{{ $usedToday }} de {{ $dailyLimit }} importações hoje</span>
        </div>

        @if ($sourceType === 'url')
            <div wire:key="source-url">
            <flux:input wire:model="sourceUrl" type="url" inputmode="url" label="Endereço do cardápio" description="Link público da página (https). Endereços internos ou privados são recusados." placeholder="https://..." />
            </div>
        @else
            <div wire:key="source-file">
                <flux:input wire:model="file" type="file" accept=".jpg,.jpeg,.png,.webp,.pdf,.txt" label="Arquivo do cardápio" description="JPG, PNG, WEBP, PDF ou TXT, até 10 MB." />
                <div wire:loading wire:target="file" class="mt-1 text-xs text-zinc-500">Enviando arquivo...</div>
            </div>
        @endif

        @error('source')
            <x-admin.alert variant="danger">{{ $message }}</x-admin.alert>
        @enderror

        <div class="flex items-center gap-3">
            <flux:button type="submit" variant="primary" class="max-sm:w-full max-sm:min-h-11" :disabled="$usedToday >= $dailyLimit" wire:loading.attr="disabled" wire:target="startExtraction,file">
                <span wire:loading.remove wire:target="startExtraction">Extrair cardápio para revisão</span>
                <span wire:loading wire:target="startExtraction">Lendo o cardápio...</span>
            </flux:button>
        </div>
    </form>

    @if ($activeJob && in_array($activeJob->status, ['queued', 'extracting'], true))
        <x-admin.alert variant="info">Estamos lendo o cardápio. Esta tela atualiza sozinha quando terminar.</x-admin.alert>
    @elseif ($activeJob && $activeJob->status === 'failed')
        <x-admin.alert variant="danger">{{ $activeJob->error_message ?: 'Não foi possível ler esse cardápio.' }}</x-admin.alert>
    @endif

    @if ($activeJob && $reviewRows !== [])
        <div class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-base font-semibold">Revise os itens extraídos</h2>
                    <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ $selectedCount }} de {{ count($reviewRows) }} itens marcados. Corrija nome, categoria e preço; desmarque o que não quiser.</p>
                </div>
                <flux:button variant="primary" class="max-sm:w-full max-sm:min-h-11" wire:click="applyImport" wire:loading.attr="disabled" wire:target="applyImport" :disabled="$selectedCount === 0">
                    <span wire:loading.remove wire:target="applyImport">Importar {{ $selectedCount }} {{ $selectedCount === 1 ? 'item' : 'itens' }}</span>
                    <span wire:loading wire:target="applyImport">Importando...</span>
                </flux:button>
            </div>

            @error('rows')
                <x-admin.alert variant="danger">{{ $message }}</x-admin.alert>
            @enderror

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
                                <input type="checkbox" wire:model.live="reviewRows.{{ $idx }}.selected" aria-label="Incluir {{ $row['name'] }}" class="size-5 rounded border-zinc-300 text-brand-600" />
                            </td>
                            <td class="px-3 py-2" data-label="Categoria">
                                <flux:input wire:model="reviewRows.{{ $idx }}.category" aria-label="Categoria" />
                            </td>
                            <td class="px-3 py-2" data-label="Produto">
                                <flux:input wire:model="reviewRows.{{ $idx }}.name" aria-label="Produto" />
                            </td>
                            <td class="px-3 py-2" data-label="Preço">
                                <flux:input wire:model="reviewRows.{{ $idx }}.price" type="number" step="0.01" min="0" inputmode="decimal" aria-label="Preço" />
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
                        <th class="px-4 py-2">Origem</th>
                        <th class="px-4 py-2">Situação</th>
                        <th class="px-4 py-2">Data</th>
                        <th class="px-4 py-2 text-right">Ação</th>
                    </tr>
                </thead>
                <tbody class="divide-y dark:divide-zinc-800">
                    @foreach ($jobs as $j)
                        @php [$stLabel, $stClass] = $statusLabels[$j->status] ?? [$j->status, 'bg-zinc-100 text-zinc-700']; @endphp
                        <tr wire:key="job-{{ $j->id }}">
                            <td class="px-4 py-2" data-label="Origem">{{ $typeLabels[$j->source_type] ?? $j->source_type }}</td>
                            <td class="px-4 py-2" data-label="Situação">
                                <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium {{ $stClass }}">{{ $stLabel }}</span>
                                @if ($j->error_message)
                                    <div class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $j->error_message }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-2 num" data-label="Data">{{ $j->created_at?->format('d/m H:i') }}</td>
                            <td class="px-4 py-2 text-right" data-label="Ação">
                                @if ($j->status === 'ready_for_review')
                                    <flux:button size="sm" variant="ghost" class="max-sm:min-h-11" wire:click="selectJob({{ $j->id }})">Revisar</flux:button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <div class="rounded-xl border border-dashed border-zinc-300 p-6 text-center text-sm text-zinc-500 dark:border-zinc-700 dark:text-zinc-400">
            Nenhuma importação ainda. Envie o link do seu cardápio atual para começar.
        </div>
    @endif
</div>
