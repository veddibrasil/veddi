@php
    $statusLabels = [
        'queued' => ['Na fila', 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300'],
        'extracting' => ['Lendo o cardápio...', 'bg-sky-100 text-sky-800 dark:bg-sky-900/40 dark:text-sky-200'],
        'ready_for_review' => ['Pronta para revisar', 'bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-200'],
        'applied' => ['Importada', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200'],
        'failed' => ['Não deu certo', 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-200'],
    ];
    $recipeStatusLabels = [
        'queued' => ['Fichas na fila', 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300'],
        'generating' => ['Gerando fichas...', 'bg-sky-100 text-sky-800 dark:bg-sky-900/40 dark:text-sky-200'],
        'ready_for_review' => ['Fichas prontas', 'bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-200'],
        'applied' => ['Fichas salvas', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200'],
        'failed' => ['Erro nas fichas', 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-200'],
    ];
    $typeLabels = ['url' => 'Link', 'image' => 'Foto', 'pdf' => 'PDF', 'text' => 'Texto'];
    $selectedCount = collect($reviewRows)->filter(fn ($r) => ! empty($r['selected']))->count();
    $selectedRecipeCount = collect($recipeRows)->filter(fn ($r) => ! empty($r['selected']))->count();
@endphp
<div class="space-y-6" @if ($hasPending) wire:poll.3s @endif>
    <x-admin.page-header
        title="Importar cardápio"
        description="Envie o link, uma foto ou um PDF do cardápio. Você confere cada item antes de salvar; nada entra no cardápio sem a sua revisão."
        :back-route="$setupBranchId ? null : route('admin.products.index')"
        backLabel="Produtos"
    />

    @if ($setupBranchId)
        <x-admin.alert variant="info">
            Os produtos serão vinculados à filial <strong>{{ $setupBranchName }}</strong>. Após importar, você volta ao passo Produtos.
        </x-admin.alert>
    @endif

    @if (session('status'))
        <x-admin.alert variant="success">
            {{ session('status') }}
            @if (session('products_link') && $setupStep === null)
                <a href="{{ route('admin.products.index') }}" wire:navigate class="font-medium underline">Ver produtos</a>
            @endif
        </x-admin.alert>
    @endif

    @if (! $aiConfigured)
        <x-admin.alert variant="info">A leitura automática funciona com links, PDFs com texto e arquivos .txt. Para fotos ou PDFs escaneados, o resultado depende da IA da plataforma: confira sempre a revisão.</x-admin.alert>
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
            <div wire:key="source-file" class="grid min-w-0 grid-cols-1 [&_ui-field]:max-w-full [&_[data-flux-input-file]]:flex-wrap [&_[data-flux-input-file]>div]:max-w-full">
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

    <p role="status" class="text-sm" wire:loading.delay wire:target="selectJob,rereadFile">Conferindo produtos, opções e imagens…</p>
    @if ($activeJob && $reviewRows !== [])
        <div class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-base font-semibold">Revise os itens extraídos</h2>
                    <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ $selectedCount }} de {{ count($reviewRows) }} itens marcados. Abra os detalhes para revisar complementos e canais. Só os itens marcados serão cadastrados {{ $setupBranchId ? 'na filial '.$setupBranchName : 'nas filiais ativas às quais você tem acesso' }}.</p>
                </div>
                <flux:button variant="primary" class="max-sm:w-full max-sm:min-h-11" wire:click="applyImport" wire:loading.attr="disabled" wire:target="applyImport" :disabled="$selectedCount === 0">
                    <span wire:loading.remove wire:target="applyImport">Importar {{ $selectedCount }} {{ $selectedCount === 1 ? 'item' : 'itens' }}</span>
                    <span wire:loading wire:target="applyImport">Importando...</span>
                </flux:button>
            </div>

            <div class="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm">
                <span>{{ collect($reviewRows)->filter(fn ($row) => filled($row['description']))->count() }} com descrição</span>
                <span>{{ collect($reviewRows)->filter(fn ($row) => !empty($row['option_groups']))->count() }} com opções</span>
                @if ($photos = collect($reviewRows)->whereNotNull('photo_url')->count())
                    <span>{{ $photos }} com foto</span>
                @endif
                @if ($activeJob->source_type === 'url' && \App\Services\Catalog\JotaJaMenu::supports($activeJob->source_ref))
                    <flux:button variant="ghost" icon="arrow-path" wire:click="rereadFile" wire:loading.attr="disabled"
                        wire:confirm="Buscar os dados atuais do cardápio? A nova prévia substituirá as edições desta tela.">Reler link</flux:button>
                @elseif (in_array($activeJob->source_type, ['pdf', 'text'], true))
                    <flux:button variant="ghost" icon="arrow-path" wire:click="rereadFile" wire:loading.attr="disabled"
                        wire:confirm="Reler o texto do arquivo sem usar a cota diária? A nova prévia substituirá suas edições nesta tela.">Reler arquivo</flux:button>
                @endif
            </div>

            @if ($photos)
                <p class="text-sm">As fotos marcadas serão copiadas em segundo plano após a importação.</p>
            @elseif ($activeJob->source_type === 'pdf')
                <p class="text-sm">Abra os detalhes de um produto para escolher entre as imagens disponíveis no PDF.</p>
            @endif
            @if (collect($reviewRows)->contains('missing_groups', true))
                <x-admin.alert variant="warning">Alguns complementos não carregaram. Esses itens foram desmarcados. Use “Reler link” para tentar novamente.</x-admin.alert>
            @endif
            @if (collect($reviewRows)->contains(fn ($row) => $row['price'] === null && !empty($row['option_groups']) && !$row['is_variant']))
                <x-admin.alert variant="warning">Há itens sem preço base com opções cobradas à parte. Confira os valores antes de marcar esses itens.</x-admin.alert>
            @endif

            @error('rows')
                <x-admin.alert variant="danger">{{ $message }}</x-admin.alert>
            @enderror

            @include('livewire.admin.products.import-review')
        </div>
    @endif

    @if ($canManageRecipes && $activeRecipeJob && $activeRecipeJob->status === 'applied')
        <div class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-base font-semibold">Etapa 2 (opcional) — Ficha técnica com IA</h2>
                    <p class="text-sm text-zinc-500 dark:text-zinc-400">
                        Sugere insumos e quantidades iniciais para os produtos recém-importados. Você revisa tudo antes de salvar; insumos novos são criados automaticamente e insumos já cadastrados são reaproveitados.
                    </p>
                </div>
                <flux:button variant="ghost" size="sm" wire:click="dismissRecipeStep">Fechar etapa</flux:button>
            </div>

            @error('recipeRows')
                <x-admin.alert variant="danger">{{ $message }}</x-admin.alert>
            @enderror

            @if (in_array($activeRecipeJob->recipe_status, ['queued', 'generating'], true))
                <x-admin.alert variant="info">Estamos montando sugestões de ficha técnica para os produtos importados. Esta tela atualiza sozinha quando terminar.</x-admin.alert>
            @elseif ($activeRecipeJob->recipe_status === 'ready_for_review' && $recipeRows !== [])
                @include('livewire.admin.products.import-recipe-review')
            @elseif ($activeRecipeJob->recipe_status === 'applied')
                <x-admin.alert variant="success">As fichas técnicas desta importação já foram aplicadas.</x-admin.alert>
            @else
                @if ($activeRecipeJob->recipe_status === 'failed')
                    <x-admin.alert variant="danger">{{ $activeRecipeJob->recipe_error_message ?: 'Não foi possível gerar sugestões de ficha técnica.' }}</x-admin.alert>
                @endif

                @if (! $aiConfigured)
                    <x-admin.alert variant="warning">A IA da plataforma precisa estar configurada para sugerir fichas técnicas automaticamente.</x-admin.alert>
                @endif

                <div class="flex flex-wrap items-center gap-3">
                    <flux:button variant="primary" icon="sparkles" class="max-sm:w-full max-sm:min-h-11"
                        wire:click="startRecipeSuggestion({{ $activeRecipeJob->id }})"
                        wire:loading.attr="disabled" wire:target="startRecipeSuggestion"
                        :disabled="! $aiConfigured || empty($activeRecipeJob->imported_product_ids)">
                        <span wire:loading.remove wire:target="startRecipeSuggestion">
                            {{ $activeRecipeJob->recipe_status === 'failed' ? 'Tentar gerar fichas técnicas novamente' : 'Gerar sugestões de ficha técnica' }}
                        </span>
                        <span wire:loading wire:target="startRecipeSuggestion">Gerando sugestões...</span>
                    </flux:button>
                    <flux:button variant="ghost" wire:click="dismissRecipeStep">Pular por enquanto</flux:button>
                </div>
            @endif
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
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium {{ $stClass }}">{{ $stLabel }}</span>
                                    @if ($canManageRecipes && $j->status === 'applied' && $j->recipe_status && isset($recipeStatusLabels[$j->recipe_status]))
                                        @php [$rLabel, $rClass] = $recipeStatusLabels[$j->recipe_status]; @endphp
                                        <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium {{ $rClass }}">{{ $rLabel }}</span>
                                    @endif
                                </div>
                                @if ($j->error_message)
                                    <div class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $j->error_message }}</div>
                                @endif
                                @if ($canManageRecipes && $j->recipe_error_message)
                                    <div class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $j->recipe_error_message }}</div>
                                @endif
                            </td>
                            <td class="px-4 py-2 num" data-label="Data">{{ $j->created_at?->format('d/m H:i') }}</td>
                            <td class="px-4 py-2 text-right" data-label="Ação">
                                @if ($j->status === 'ready_for_review')
                                    <flux:button size="sm" variant="ghost" class="max-sm:min-h-11" wire:click="selectJob({{ $j->id }})">Revisar</flux:button>
                                @elseif ($canManageRecipes && $j->status === 'applied' && ! empty($j->imported_product_ids))
                                    @if ($j->recipe_status === 'ready_for_review')
                                        <flux:button size="sm" variant="ghost" class="max-sm:min-h-11" wire:click="selectRecipeJob({{ $j->id }})">Revisar fichas</flux:button>
                                    @elseif ($j->recipe_status === null || $j->recipe_status === 'failed')
                                        <flux:button size="sm" variant="ghost" class="max-sm:min-h-11" wire:click="selectRecipeJob({{ $j->id }})">Ficha técnica</flux:button>
                                    @endif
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
