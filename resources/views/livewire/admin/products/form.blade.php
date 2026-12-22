<div class="w-full space-y-6" x-enter-next="$wire.save()">
    <x-admin.unsaved-guard :dirty-on="['addOptionGroup', 'attachExistingGroup', 'importProductAsOption', 'unlinkSourceProduct', 'removeOptionGroup', 'addOption', 'removeOption', 'clearGroupImage', 'clearOptionImage', 'moveOptionUp', 'moveOptionDown', 'moveOptionGroupUp', 'moveOptionGroupDown', 'selectAllBranches', 'deselectAllBranches', 'confirmTax', 'fillIbscbsFromNcm']" :ignore="['productSearch']" />
    <x-admin.page-header
        :back-route="route('admin.products.index', $listFilters)"
        back-label="Voltar para produtos"
        :title="$isEditing ? 'Editar produto' : 'Novo produto'"
        description="Nome, preço, fotos, variações e onde o produto é vendido."
    >
        @if ($isEditing && $product && app()->bound('current.company') && app('current.company')->canUseSupplyStock() && app('current.company')->stock_module_enabled && (auth()->user()?->isSuperAdmin() || auth()->user()?->hasPermission('supplies.manage', app('current.company'))))
            <x-slot:actions>
                <flux:button variant="ghost" icon="clipboard-document-check" :href="route('admin.products.recipe', $product)" wire:navigate>
                    Ficha técnica
                </flux:button>
            </x-slot:actions>
        @endif
    </x-admin.page-header>

    <div data-setup-hide>
        <x-admin.menu-guide context="form" :expanded="! $isEditing" />
    </div>

    @if ($isEditing && $product)
        <x-admin.sales-suggestions context="products" :product-id="$product->id" />
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 items-start">

        {{-- Coluna principal --}}
        <div class="lg:col-span-2 space-y-6">
            <div id="menu-product-info" tabindex="-1" class="scroll-mt-6 bg-white border rounded-xl shadow-sm p-6 space-y-4 dark:bg-zinc-800 dark:border-zinc-700">
                <h2 class="font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300">Informações do produto</h2>

                @if($isSuperAdmin)
                <div>
                    <flux:select wire:model.live="company_id" label="Empresa" placeholder="Selecione uma empresa...">
                        @foreach($companies as $company)
                            <flux:select.option value="{{ $company->id }}">{{ $company->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
                @endif

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <flux:input wire:model="name" label="Nome do produto" placeholder="Ex: Coxinha de Frango" description:trailing="Nome que o cliente verá no cardápio. Obrigatório." />
                    </div>

                    @if (!$isVariant)
                    <div>
                        <flux:input wire:model="price" type="number" step="0.01" min="0.01" label="Preço base (R$)" placeholder="0,00"
                            description:trailing="Valor cobrado do cliente, antes de acréscimos das opções."
                            x-on:input="$dispatch('base-price-changed', { price: parseFloat($event.target.value) || 0 })" />
                    </div>
                    @endif
                </div>

                {{-- Modo variante --}}
                <div class="flex items-start gap-2">
                    <flux:checkbox wire:model.live="isVariant" id="is-variant" aria-label="Preço definido pelas variações" class="mt-0.5" />
                    <div>
                        <label for="is-variant" class="text-sm text-neutral-700 dark:text-neutral-300 cursor-pointer select-none font-medium">
                            Preço definido pelas variações
                        </label>
                        <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">
                            Ative quando o produto não tem preço único — cada opção define o valor (ex: tamanhos P / M / G com preços distintos). Ativar zera o preço base atual.
                        </p>
                    </div>
                </div>

                @if ($isVariant)
                <div class="rounded-lg border border-blue-200 bg-blue-50 dark:border-blue-800 dark:bg-blue-950/20 px-4 py-3 text-sm text-blue-700 dark:text-blue-300 space-y-1">
                    <p class="font-medium">Como funciona o modo variações</p>
                    <ul class="list-disc list-inside space-y-0.5 text-xs text-blue-600 dark:text-blue-400">
                        <li>O produto não tem preço base — as opções definem o valor final.</li>
                        <li>Adicione um grupo de opções com as variações (ex: Pequeno, Médio, Grande).</li>
                        <li>Informe o <strong>Preço (R$)</strong> de cada opção — esse será o preço cobrado.</li>
                        <li>Outros grupos adicionais (ex: recheios) continuam funcionando como acréscimos normais.</li>
                    </ul>
                </div>
                @endif

                @if (!$isVariant)
                <div class="space-y-3">
                    <div class="flex items-center gap-2">
                        <flux:checkbox wire:model.live="promo_price_enabled" id="promo-price-enabled" aria-label="Preço promocional" />
                        <label for="promo-price-enabled" class="text-sm text-neutral-700 dark:text-neutral-300 cursor-pointer select-none">
                            Preço promocional
                            <span class="text-xs text-neutral-500 dark:text-neutral-400 ml-1">(por valor ou %)</span>
                        </label>
                    </div>

                    @if ($promoFromSuggestion && $promo_price_enabled)
                        <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-900/30 dark:text-amber-200">
                            Desconto de {{ $promo_price_value }}% pré-preenchido por uma sugestão de vendas. Nada muda até você salvar.
                            @if ($this->ifoodEnabled && $available_in_ifood)
                                Ao salvar, o preço promocional também vai para o iFood.
                            @endif
                        </div>
                    @endif

                    @if($promo_price_enabled)
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <flux:select wire:model.live="promo_price_type" label="Tipo">
                                    <flux:select.option value="fixed">Valor fixo (R$)</flux:select.option>
                                    <flux:select.option value="percentage">Porcentagem (%)</flux:select.option>
                                </flux:select>
                            </div>
                            <div>
                                <flux:input
                                    wire:model="promo_price_value"
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    label="{{ $promo_price_type === 'percentage' ? 'Desconto (%)' : 'Preço promocional (R$)' }}"
                                    placeholder="{{ $promo_price_type === 'percentage' ? 'Ex: 20' : '0,00' }}"
                                    description:trailing="{{ $promo_price_type === 'percentage' ? 'Percentual descontado do preço base.' : 'Preço que o cliente paga no lugar do preço base.' }}"
                                />
                            </div>
                        </div>
                    @endif
                </div>
                @endif
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div x-data="{}"
                         x-init="$watch(() => $wire.showCategoryModal, val => val ? $flux.modal('create-category').show() : $flux.modal('create-category').close())">
                        <label for="menu-product-category" class="block mb-1 text-sm font-medium text-neutral-700 dark:text-neutral-200">Categoria</label>
                        <div class="relative">
                            <flux:select id="menu-product-category" aria-label="Categoria" wire:model="product_category_id" aria-describedby="menu-category-help">
                                <flux:select.option value="0">Selecione...</flux:select.option>
                                @foreach ($categories as $cat)
                                    <flux:select.option value="{{ $cat->id }}">{{ $cat->name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            @if ($canSave && (auth()->user()?->isSuperAdmin() || (app()->bound('current.company') && auth()->user()?->hasPermission('categories.create', app('current.company')))))
                            <button type="button" wire:click="openCategoryModal"
                                title="Nova categoria"
                                class="absolute inset-y-0 right-10 flex items-center justify-center w-8 border-l border-neutral-200 dark:border-zinc-600 text-neutral-400 hover:text-neutral-600 dark:text-neutral-500 dark:hover:text-neutral-300 transition-colors bg-transparent">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                                </svg>
                            </button>
                            @endif
                        </div>
                        <p id="menu-category-help" class="mt-1 text-xs text-neutral-600 dark:text-neutral-300">Escolha a seção do cardápio. Obrigatório. O botão + cria uma nova categoria.</p>
                        @error('product_category_id') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror

                        <flux:modal name="create-category" class="w-full max-w-sm"
                            x-on:close="$wire.showCategoryModal = false">
                            <div class="space-y-4 p-1">
                                <div>
                                    <h3 class="text-base font-semibold text-neutral-800 dark:text-neutral-100">Nova categoria</h3>
                                    <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-0.5">A categoria será criada e selecionada automaticamente.</p>
                                </div>
                                <div>
                                    <flux:input wire:model="newCategoryName" wire:keydown.enter.prevent="saveCategory" label="Nome da categoria" placeholder="Ex: Salgados" autofocus />
                                </div>
                                <div class="flex justify-end gap-2 pt-1">
                                    <flux:button type="button" variant="ghost" x-on:click="$flux.modal('create-category').close()">
                                        Cancelar
                                    </flux:button>
                                    <flux:button type="button" wire:click="saveCategory" variant="primary">
                                        Criar categoria
                                    </flux:button>
                                </div>
                            </div>
                        </flux:modal>
                    </div>
                    <div class="space-y-4">
                        <flux:input wire:model="prep_time_minutes" type="number" min="1" max="1440" label="Preparo (min)" placeholder="Padrão da filial" description="Opcional: sobrescreve o tempo padrão da filial no Kanban e na previsão do cliente." />
                        <flux:input wire:model="sort_order" type="number" min="0" label="Ordem de exibição" description="Menor número aparece primeiro no cardápio." />
                    </div>
                </div>
                <div class="max-w-md">
                    <flux:input wire:model="barcode" label="Código de barras (opcional)" placeholder="EAN-13, EAN-8 (para leitor no PDV e estoque de revenda)" />
                    @error('barcode') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <flux:textarea wire:model="description" label="Descrição (opcional)" description:trailing="Conte os ingredientes, o tamanho e o que acompanha o produto." placeholder="Descrição do produto. Aceita HTML simples (b, i, u, br, p, ul, ol, li, a)." rows="10" />
                </div>

                 <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 items-end">

                    <div class="pb-1">
                        <flux:checkbox wire:model="active" label="Produto ativo" description="Desmarcado, o produto não pode ser vendido em nenhum canal." />
                    </div>
                </div>

                <fieldset class="space-y-3">
                    <legend id="menu-product-availability" tabindex="-1" class="scroll-mt-6 text-sm font-medium text-neutral-700 dark:text-neutral-200">Onde vender</legend>
                    <div class="grid grid-cols-1 sm:grid-cols-2 items-start gap-3">
                        @if ($this->pdvEnabled)
                            <flux:checkbox wire:model="available_in_pdv" label="Disponível no PDV" />
                        @endif
                        <flux:checkbox wire:model="available_in_delivery" label="Disponível no Delivery" description="Aparece no chat de pedidos da loja." />
                        @if ($this->ifoodEnabled)
                            <flux:checkbox wire:model.live="available_in_ifood" label="Disponível no iFood"
                                description="O iFood aceita nome com até 100 caracteres e foto JPG ou PNG." />
                        @endif
                        @if ($this->food99Enabled)
                            <flux:checkbox wire:model="available_in_99food" label="Disponível na 99Food"
                                description="A 99Food aceita nome com até 180 caracteres e foto JPG ou PNG." />
                        @endif
                        @if ($this->totemEnabled)
                            <flux:checkbox wire:model.live="available_in_totem" label="Disponível no Totem"
                                description="Libere só produtos com foto boa e nome curto: o cliente escolhe sozinho, sem atendente." />
                            @if ($available_in_totem)
                                <flux:checkbox wire:model="suggest_in_totem" label="Sugerir no Totem antes de finalizar"
                                    description="Aparece em &quot;Que tal completar seu pedido?&quot; (bebida, sobremesa)." />
                            @endif
                        @endif
                        @if ($this->keetaEnabled)
                            <flux:checkbox wire:model.live="available_in_keeta" label="Disponível na Keeta"
                                description="Entra no cardápio publicado da Keeta. Desmarcar tira o produto do cardápio. Foto só com endereço HTTPS público." />
                        @endif
                    </div>
                    @if ($this->keetaEnabled)
                        <div class="space-y-3 rounded-lg border border-neutral-200 p-3 dark:border-neutral-700">
                            <flux:checkbox wire:model.live="keeta_schedule_enabled" label="Definir horário deste produto na Keeta"
                                description="Use o horário local da loja. Sem restrição, o produto segue o funcionamento da filial." />
                            @if ($keeta_schedule_enabled)
                                <fieldset class="space-y-2">
                                    <legend class="text-sm font-medium">Dias disponíveis na Keeta</legend>
                                    <div class="flex flex-wrap gap-3">
                                        @foreach (['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'] as $day => $label)
                                            <flux:checkbox wire:model="keeta_available_days" value="{{ $day }}" label="{{ $label }}" />
                                        @endforeach
                                    </div>
                                    <flux:error name="keeta_available_days" />
                                </fieldset>
                                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <flux:input type="time" wire:model="keeta_available_start" label="Disponível a partir de" />
                                    <flux:input type="time" wire:model="keeta_available_end" label="Disponível até" />
                                </div>
                                <p class="text-xs text-neutral-500">Se o horário final for anterior ao inicial, a disponibilidade termina no dia seguinte.</p>
                            @endif
                        </div>
                    @endif
                    @foreach ($this->food99SyncStatus as $sync)
                        @if ($sync['error'] || in_array($sync['status'], ['failed', 'invalid'], true))
                            <x-admin.alert variant="warning" icon="exclamation-triangle">
                                <strong>99Food ({{ $sync['branch'] }}):</strong> {{ $sync['error'] ?? 'Não foi aceito no último envio.' }}
                            </x-admin.alert>
                        @endif
                    @endforeach
                    @foreach ($this->ifoodSyncErrors as $syncError)
                        <x-admin.alert variant="warning" icon="exclamation-triangle">
                            <strong>iFood ({{ $syncError['branch'] }}):</strong> {{ $syncError['error'] }} Corrija e salve para enviar de novo.
                        </x-admin.alert>
                    @endforeach
                </fieldset>
            </div>

            {{-- Filiais --}}
            <div class="bg-white border rounded-xl shadow-sm p-6 space-y-3 dark:bg-zinc-800 dark:border-zinc-700">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between sm:gap-4">
                    <div class="min-w-0">
                        <h2 class="font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300">Disponível nas filiais</h2>
                        <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-1">
                            Define em quais filiais este produto aparece no cardápio.
                            A disponibilidade individual pode ser ajustada depois em <strong>Estoque</strong>.
                        </p>
                    </div>
                    <div class="flex gap-2 shrink-0 pt-0.5">
                        <button type="button" wire:click="selectAllBranches"
                            class="tap text-xs text-brand-600 hover:underline dark:text-brand-400">
                            Selecionar todas
                        </button>
                        <span class="text-neutral-500 dark:text-neutral-400">|</span>
                        <button type="button" wire:click="deselectAllBranches"
                            class="tap text-xs text-neutral-500 hover:underline dark:text-neutral-400">
                            Remover todas
                        </button>
                    </div>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-3 gap-2">
                    @foreach ($branches as $branch)
                        <label class="flex items-center gap-2 text-sm cursor-pointer dark:text-neutral-200 p-2 rounded-lg hover:bg-neutral-50 dark:hover:bg-zinc-700">
                            <flux:checkbox wire:model="selectedBranches" value="{{ $branch->id }}" aria-label="{{ $branch->name }}"
                                class="rounded border-neutral-300 text-brand-500 focus:ring-brand-400 dark:border-zinc-600 dark:bg-zinc-700" />
                            {{ $branch->name }}
                        </label>
                    @endforeach
                </div>
                @error('selectedBranches') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
            </div>

            {{-- Grupos de Opções --}}
            <div class="bg-white border rounded-xl shadow-sm p-6 space-y-4 dark:bg-zinc-800 dark:border-zinc-700">
                <div class="flex items-center justify-between gap-2 flex-wrap">
                    <h2 id="menu-product-options" tabindex="-1" class="scroll-mt-6 font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300">Grupos de opções</h2>
                    <div class="flex items-center gap-2">
                        @if ($availableGroups->isNotEmpty())
                            <flux:button type="button" wire:click="$set('showGroupPicker', true)" size="sm" variant="ghost">
                                Usar existente
                            </flux:button>
                        @endif
                        <flux:button type="button" wire:click="addOptionGroup" size="sm" variant="ghost" icon="plus">
                            Novo grupo
                        </flux:button>
                    </div>
                </div>

                <p class="text-sm text-neutral-600 dark:text-neutral-300">Opcional para produtos de preço único. Crie perguntas como “Quer adicionais?” e inclua as escolhas. Para variações, o primeiro grupo define o preço.</p>

                {{-- Picker de grupos existentes --}}
                @if ($showGroupPicker)
                    <div class="border border-amber-200 rounded-lg p-3 bg-amber-50 dark:bg-amber-950/20 dark:border-amber-800 space-y-2">
                        <div class="flex items-center justify-between">
                            <p class="text-xs font-medium text-amber-700 dark:text-amber-400">
                                Selecione um grupo para adicionar a este produto. Alterações no grupo afetarão todos os produtos que o utilizam.
                            </p>
                            <button type="button" wire:click="$set('showGroupPicker', false)"
                                class="text-neutral-400 hover:text-neutral-600 dark:hover:text-neutral-300 ml-2 shrink-0">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                            @foreach ($availableGroups as $ag)
                                <button type="button" wire:click="attachExistingGroup({{ $ag->id }})"
                                    class="text-left px-3 py-2 rounded-lg border border-neutral-200 bg-white hover:border-brand-400 hover:bg-brand-50 dark:bg-zinc-700 dark:border-zinc-600 dark:hover:border-brand-500 transition-colors">
                                    <p class="text-sm font-medium text-neutral-700 dark:text-neutral-200">{{ $ag->name }}</p>
                                    <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                        {{ $ag->options_count ?? $ag->options->count() }} opções · qtd {{ $ag->total_qty }}
                                        @if($ag->fixed) · fixo @endif
                                    </p>
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if (count($optionGroups) === 0)
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">
                        @if ($isVariant)
                            Adicione um grupo com as variações do produto (ex: Pequeno, Médio, Grande) e informe o preço de cada uma.
                        @else
                            Nenhum grupo de opções. Use quando o cliente precisar distribuir quantidades entre sabores, tamanhos etc. (ex: cento de salgados).
                        @endif
                    </p>
                @endif

                @foreach ($optionGroups as $gi => $group)
                    <div class="border rounded-lg p-4 space-y-3 dark:border-zinc-600" wire:key="group-{{ $gi }}">

                        {{-- Cabeçalho do grupo --}}
                        <div class="flex items-start gap-3">
                            {{-- Imagem do grupo --}}
                            <div x-data="{
                                    preview: null,
                                    existingUrl: '{{ $group['image_url'] ?? '' }}',
                                    handleChange(e) {
                                        const f = e.target.files[0];
                                        if (!f) return;
                                        const r = new FileReader();
                                        r.onload = ev => { this.preview = ev.target.result; this.existingUrl = ''; };
                                        r.readAsDataURL(f);
                                    },
                                    clear() {
                                        this.preview = null;
                                        this.existingUrl = '';
                                        this.$refs.ginput.value = '';
                                        $wire.clearGroupImage('{{ $group['key'] }}');
                                    }
                                }" class="shrink-0">
                                <div role="button" tabindex="0" aria-label="Escolher imagem do grupo"
                                     class="relative w-14 h-14 rounded-lg border-2 border-dashed border-neutral-300 dark:border-zinc-600 hover:border-brand-400 dark:hover:border-brand-500 cursor-pointer overflow-hidden transition-colors flex items-center justify-center bg-neutral-50 dark:bg-zinc-700/50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand-500"
                                     @click="$refs.ginput.click()"
                                     @keydown.enter.prevent="$refs.ginput.click()"
                                     @keydown.space.prevent="$refs.ginput.click()">
                                    <input x-ref="ginput" type="file" accept="image/*"
                                           wire:model="groupImages.{{ $group['key'] }}"
                                           @change="handleChange($event)" class="hidden" />
                                    <template x-if="preview || existingUrl">
                                        <img :src="preview || existingUrl" alt="Pré-visualização da imagem" class="w-full h-full object-cover" />
                                    </template>
                                    <template x-if="!preview && !existingUrl">
                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 text-neutral-400 dark:text-zinc-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                        </svg>
                                    </template>
                                    <div wire:loading wire:target="groupImages.{{ $group['key'] }}"
                                         class="absolute inset-0 flex items-center justify-center bg-white/70 dark:bg-zinc-800/70">
                                        <svg class="animate-spin h-4 w-4 text-amber-500" fill="none" viewBox="0 0 24 24">
                                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8z"></path>
                                        </svg>
                                    </div>
                                </div>
                                <button type="button" x-show="preview || existingUrl" x-cloak
                                        @click.stop="clear()"
                                        class="mt-1 w-full text-center text-xs text-red-600 hover:text-red-700 dark:text-red-400 dark:hover:text-red-300">
                                    remover
                                </button>
                            </div>

                            <div class="flex-1 grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <div class="flex items-center gap-2 mb-1">
                                        <span class="text-sm font-medium text-neutral-700 dark:text-neutral-300">Nome do grupo</span>
                                        @if (!empty($group['group_id']))
                                            <span class="inline-flex items-center gap-1 text-[10px] font-semibold px-1.5 py-0.5 rounded-full bg-blue-100 text-blue-600 dark:bg-blue-900/40 dark:text-blue-400">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-2.5 w-2.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M13.19 8.688a4.5 4.5 0 0 1 1.242 7.244l-4.5 4.5a4.5 4.5 0 0 1-6.364-6.364l1.757-1.757m13.35-.622 1.757-1.757a4.5 4.5 0 0 0-6.364-6.364l-4.5 4.5a4.5 4.5 0 0 0 1.242 7.244" />
                                                </svg>
                                                Compartilhado
                                            </span>
                                        @endif
                                    </div>
                                    <flux:input wire:model="optionGroups.{{ $gi }}.name"
                                        aria-label="Nome do grupo"
                                        placeholder="Ex: Sabores do Cento" />
                                    @error("optionGroups.{$gi}.name")
                                        <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                                    @enderror
                                </div>
                                <div>
                                    <flux:input wire:model="optionGroups.{{ $gi }}.total_qty"
                                        type="number" min="1"
                                        label="Quantidade máxima"
                                        description:trailing="Total que o cliente pode escolher neste grupo."
                                        placeholder="Ex: 100"
                                        x-on:input="$dispatch('fixedqtytotal{{ $gi }}', { qty: parseInt($event.target.value) || 0 })" />
                                    @error("optionGroups.{$gi}.total_qty")
                                        <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                                    @enderror
                                </div>
                                @if (empty($group['fixed']))
                                <div>
                                    <flux:input wire:model="optionGroups.{{ $gi }}.min_qty"
                                        type="number" min="0"
                                        label="Quantidade mínima" description:trailing="Use 0 para opcional ou 1 para exigir uma escolha."
                                        placeholder="Ex: 0" />
                                    @error("optionGroups.{$gi}.min_qty")
                                        <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                                    @enderror
                                    <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-1">
                                        O cliente pode distribuir livremente entre as opções, contanto que a soma fique entre o mínimo e o máximo.
                                    </p>
                                </div>
                                @endif
                                <div class="sm:col-span-2 flex items-start gap-2 pt-1">
                                    <flux:checkbox wire:model.live="optionGroups.{{ $gi }}.fixed" aria-label="Quantidades fixas"
                                        id="fixed-{{ $gi }}" class="mt-0.5" />
                                    <div>
                                        <label for="fixed-{{ $gi }}" class="text-sm text-neutral-600 dark:text-neutral-300 cursor-pointer select-none">
                                            Quantidades fixas
                                            <span class="text-xs text-neutral-500 dark:text-neutral-400 ml-1">(o cliente não pode alterar)</span>
                                        </label>
                                        @if (!empty($group['fixed']))
                                        <p class="text-xs text-blue-600 dark:text-blue-400 mt-0.5">
                                            O preço cobrado por opção = preço base do produto × qtd. fixa da opção.
                                        </p>
                                        @endif
                                    </div>
                                </div>
                                @if (empty($group['fixed']))
                                <div class="sm:col-span-2 flex items-start gap-2">
                                    <flux:checkbox wire:model="optionGroups.{{ $gi }}.allow_skip" aria-label="Permitir pular este grupo"
                                        id="allow-skip-{{ $gi }}" class="mt-0.5" />
                                    <label for="allow-skip-{{ $gi }}" class="text-sm text-neutral-600 dark:text-neutral-300 cursor-pointer select-none">
                                        Permitir "Não quero"
                                        <span class="text-xs text-neutral-500 dark:text-neutral-400 ml-1">(mostra opção de pular este grupo no chat do cliente)</span>
                                    </label>
                                </div>
                                @endif
                            </div>
                            <div class="mt-6 flex items-center gap-1">
                                <button type="button" wire:click="moveOptionGroupUp({{ $gi }})"
                                    title="Subir grupo"
                                    @if ($gi === 0) disabled @endif
                                    class="text-neutral-400 hover:text-neutral-700 disabled:opacity-30 disabled:hover:text-neutral-400 dark:text-neutral-500 dark:hover:text-neutral-300 transition-colors">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M5 15l7-7 7 7" />
                                    </svg>
                                </button>
                                <button type="button" wire:click="moveOptionGroupDown({{ $gi }})"
                                    title="Descer grupo"
                                    @if ($gi === count($optionGroups) - 1) disabled @endif
                                    class="text-neutral-400 hover:text-neutral-700 disabled:opacity-30 disabled:hover:text-neutral-400 dark:text-neutral-500 dark:hover:text-neutral-300 transition-colors">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                                    </svg>
                                </button>
                                <button type="button" wire:click="removeOptionGroup({{ $gi }})"
                                    title="Remover grupo"
                                    class="text-neutral-400 hover:text-red-500 dark:text-neutral-500 dark:hover:text-red-400 transition-colors">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                                    </svg>
                                </button>
                            </div>
                        </div>

                        {{-- Aviso grupo compartilhado --}}
                        @if (!empty($group['group_id']))
                            <p class="text-[11px] text-blue-500 dark:text-blue-400 -mt-1">
                                Alterações neste grupo serão refletidas em todos os produtos que o utilizam.
                            </p>
                        @endif

                        {{-- Opções do grupo --}}
                        <div class="space-y-2">
                            <div class="flex items-center justify-between gap-2 flex-wrap">
                                <p class="text-xs font-medium text-neutral-500 uppercase tracking-wide dark:text-neutral-400">Opções</p>
                                <button type="button" wire:click="openProductPicker({{ $gi }})"
                                    class="text-xs text-blue-600 hover:text-blue-700 dark:text-blue-400 dark:hover:text-blue-300 font-medium">
                                    Converter produto existente
                                </button>
                            </div>

                            @if ($showProductPicker && $productPickerGroupIndex === $gi)
                                <div class="border border-blue-200 rounded-lg p-3 bg-blue-50 dark:bg-blue-950/20 dark:border-blue-800 space-y-2">
                                    <div class="flex items-center justify-between">
                                        <p class="text-xs font-medium text-blue-700 dark:text-blue-400">
                                            Selecione um produto para importar como opção deste grupo. O produto original não é alterado.
                                        </p>
                                        <button type="button" wire:click="closeProductPicker"
                                            class="text-neutral-400 hover:text-neutral-600 dark:hover:text-neutral-300 ml-2 shrink-0">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                                            </svg>
                                        </button>
                                    </div>
                                    <flux:input
                                        wire:model.live.debounce.300ms="productSearch" data-unsaved-ignore
                                        placeholder="Digite o nome do produto..."
                                        icon="magnifying-glass"
                                        autofocus
                                    />
                                    @if (filled($productSearch))
                                        <div class="border rounded-lg overflow-hidden dark:border-zinc-600 max-h-56 overflow-y-auto">
                                            @forelse ($importableProducts as $ip)
                                                <button type="button" wire:click="importProductAsOption({{ $ip->id }})"
                                                    class="w-full flex items-center justify-between gap-2 px-3 py-2 text-left border-b last:border-b-0 dark:border-zinc-600 hover:bg-blue-50 dark:hover:bg-blue-900/20 transition-colors">
                                                    <span class="text-sm font-medium text-neutral-700 dark:text-neutral-200">{{ $ip->name }}</span>
                                                    <span class="text-xs text-neutral-500 dark:text-neutral-400 shrink-0">R$ {{ number_format((float) $ip->price, 2, ',', '.') }}</span>
                                                </button>
                                            @empty
                                                <p class="text-xs text-neutral-500 dark:text-neutral-400 px-3 py-2">Nenhum produto encontrado.</p>
                                            @endforelse
                                        </div>
                                    @endif
                                </div>
                            @endif

                            @if (!empty($group['fixed']))
                            @php $optsQtyJson = collect($group['options'])->mapWithKeys(fn($o, $oi) => [(string)$oi => (int)($o['default_qty'] ?? 0)])->toJson(); @endphp
                            <div
                                x-data="{
                                    opts: {{ $optsQtyJson }},
                                    total: {{ (int)($group['total_qty'] ?? 0) }},
                                    get used() { return Object.values(this.opts).reduce((s, v) => s + (parseInt(v) || 0), 0); },
                                    get remaining() { return this.total - this.used; }
                                }"
                                x-on:fixedqtyopt{{ $gi }}.window="opts[$event.detail.oi] = $event.detail.qty"
                                x-on:fixedqtytotal{{ $gi }}.window="total = $event.detail.qty"
                                class="flex items-center gap-3 py-1"
                            >
                                <div class="flex-1 bg-gray-200 rounded-full h-2 dark:bg-zinc-600 overflow-hidden">
                                    <div class="h-2 rounded-full transition-all duration-200"
                                        :style="`width: ${total > 0 ? Math.min(100, used / total * 100) : 0}%`"
                                        :class="used > total ? 'bg-red-500' : used === total ? 'bg-green-500' : 'bg-brand-400'">
                                    </div>
                                </div>
                                <span class="text-xs font-medium whitespace-nowrap"
                                    :class="used > total ? 'text-red-600 dark:text-red-400' : used === total ? 'text-green-600 dark:text-green-400' : 'text-brand-600 dark:text-brand-400'">
                                    <span x-text="used"></span>/<span x-text="total"></span>
                                    <span x-show="used > total"> — excede em <span x-text="used - total"></span></span>
                                    <span x-show="used < total"> — faltam <span x-text="total - used"></span></span>
                                    <span x-show="used === total"> ✓</span>
                                </span>
                            </div>
                            @endif

                            <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                {{ $isVariant && $gi === 0 ? '"Preço" é o valor total da variação.' : '"Acréscimo" soma ao preço do produto; deixe 0 se a opção não muda o valor.' }}
                            </p>

                            @foreach ($group['options'] as $oi => $option)
                                @php
                                    $paused = empty($option['active']);
                                    $optBasePrice = !empty($group['fixed'])
                                        ? (($isVariant && $gi === 0) ? (float)($option['additional_price'] ?? 0) : (float)($price ?? 0))
                                        : 0;
                                @endphp
                                <div class="rounded-lg border {{ $paused ? 'border-amber-300 bg-amber-50 dark:border-amber-700 dark:bg-amber-950/20' : 'border-neutral-200 bg-neutral-50 dark:border-zinc-600 dark:bg-zinc-700/40' }} p-3 space-y-2"
                                    wire:key="group-{{ $gi }}-option-{{ $oi }}"
                                    @if (!empty($group['fixed'])) x-data="{ qty: {{ (int)($option['default_qty'] ?? 0) }}, basePrice: {{ $optBasePrice }} }" @endif
                                    @if (!empty($group['fixed']) && !($isVariant && $gi === 0)) x-on:base-price-changed.window="basePrice = $event.detail.price" @endif>

                                    @if (!empty($option['source_product_id']))
                                        <div class="flex items-center justify-between gap-2 rounded bg-blue-50 dark:bg-blue-950/20 px-2 py-1">
                                            <span class="text-[11px] text-blue-600 dark:text-blue-400">
                                                Importado de "{{ $option['source_product_name'] }}".
                                            </span>
                                            <button type="button" wire:click="unlinkSourceProduct({{ $gi }}, {{ $oi }})"
                                                class="text-[11px] text-blue-500 hover:underline shrink-0">
                                                desvincular
                                            </button>
                                        </div>
                                    @endif

                                    {{-- Linha 1: imagem + nome + ações --}}
                                    <div class="flex items-center gap-2">
                                        {{-- Imagem da opção --}}
                                        @php $optImgKey = $group['key'].'_'.$option['key']; @endphp
                                        <div x-data="{
                                                preview: null,
                                                existingUrl: '{{ $option['image_url'] ?? '' }}',
                                                handleChange(e) {
                                                    const f = e.target.files[0];
                                                    if (!f) return;
                                                    const r = new FileReader();
                                                    r.onload = ev => { this.preview = ev.target.result; this.existingUrl = ''; };
                                                    r.readAsDataURL(f);
                                                },
                                                clear() {
                                                    this.preview = null;
                                                    this.existingUrl = '';
                                                    this.$refs.oinput.value = '';
                                                    $wire.clearOptionImage('{{ $group['key'] }}', '{{ $option['key'] }}');
                                                }
                                            }" class="shrink-0 relative group/optimg">
                                            <div class="relative w-10 h-10 rounded-lg border border-dashed border-neutral-300 dark:border-zinc-500 hover:border-brand-400 dark:hover:border-brand-500 cursor-pointer overflow-hidden bg-neutral-50 dark:bg-zinc-700/50 flex items-center justify-center transition-colors"
                                                 @click="$refs.oinput.click()">
                                                <input x-ref="oinput" type="file" accept="image/*"
                                                       wire:model="optionImages.{{ $optImgKey }}"
                                                       @change="handleChange($event)" class="hidden" />
                                                <template x-if="preview || existingUrl">
                                                    <img :src="preview || existingUrl" alt="Pré-visualização da imagem" class="w-full h-full object-cover" />
                                                </template>
                                                <template x-if="!preview && !existingUrl">
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5 text-neutral-400 dark:text-zinc-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                                    </svg>
                                                </template>
                                                <div wire:loading wire:target="optionImages.{{ $optImgKey }}"
                                                     class="absolute inset-0 flex items-center justify-center bg-white/70 dark:bg-zinc-800/70">
                                                    <svg class="animate-spin h-3 w-3 text-amber-500" fill="none" viewBox="0 0 24 24">
                                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8z"></path>
                                                    </svg>
                                                </div>
                                                <button type="button" x-show="preview || existingUrl" x-cloak
                                                        @click.stop="clear()"
                                                        class="absolute inset-0 flex items-center justify-center bg-black/40 opacity-0 group-hover/optimg:opacity-100 transition-opacity rounded-lg">
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                                    </svg>
                                                </button>
                                            </div>
                                        </div>

                                        <div class="flex-1">
                                            <flux:input wire:model="optionGroups.{{ $gi }}.options.{{ $oi }}.name"
                                                placeholder="Nome da opção (ex: Coxinha de Frango)" />
                                            @error("optionGroups.{$gi}.options.{$oi}.name")
                                                <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                                            @enderror
                                        </div>
                                        <div class="flex items-center gap-1 shrink-0">
                                            {{-- Pause / Reativar --}}
                                            <button type="button"
                                                wire:click="$set('optionGroups.{{ $gi }}.options.{{ $oi }}.active', {{ $paused ? 'true' : 'false' }})"
                                                title="{{ $paused ? 'Reativar (disponível novamente)' : 'Pausar (em falta)' }}"
                                                class="inline-flex items-center gap-1 px-2 py-1 rounded text-xs font-medium transition-colors
                                                    {{ $paused
                                                        ? 'bg-amber-100 text-amber-700 hover:bg-amber-200 dark:bg-amber-900/40 dark:text-amber-400 dark:hover:bg-amber-800/60'
                                                        : 'text-neutral-500 hover:text-brand-600 hover:bg-brand-50 dark:text-neutral-400 dark:hover:text-brand-400 dark:hover:bg-brand-950/30' }}">
                                                @if ($paused)
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M5.25 5.653c0-.856.917-1.398 1.667-.986l11.54 6.347a1.125 1.125 0 0 1 0 1.972l-11.54 6.347c-.75.412-1.667-.13-1.667-.986V5.653Z" />
                                                    </svg>
                                                    Em falta
                                                @else
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 5.25v13.5m-7.5-13.5v13.5" />
                                                    </svg>
                                                    Pausar
                                                @endif
                                            </button>
                                            <button type="button" wire:click="moveOptionUp({{ $gi }}, {{ $oi }})"
                                                title="Subir"
                                                @if ($oi === 0) disabled @endif
                                                class="p-1 text-neutral-400 hover:text-neutral-700 disabled:opacity-30 disabled:hover:text-neutral-400 dark:text-neutral-500 dark:hover:text-neutral-300 transition-colors">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M5 15l7-7 7 7" />
                                                </svg>
                                            </button>
                                            <button type="button" wire:click="moveOptionDown({{ $gi }}, {{ $oi }})"
                                                title="Descer"
                                                @if ($oi === count($group['options']) - 1) disabled @endif
                                                class="p-1 text-neutral-400 hover:text-neutral-700 disabled:opacity-30 disabled:hover:text-neutral-400 dark:text-neutral-500 dark:hover:text-neutral-300 transition-colors">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                                                </svg>
                                            </button>
                                            <button type="button" wire:click="removeOption({{ $gi }}, {{ $oi }})"
                                                title="Remover"
                                                class="p-1 text-neutral-400 hover:text-red-500 dark:text-neutral-500 dark:hover:text-red-400 transition-colors">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                                                </svg>
                                            </button>
                                        </div>
                                    </div>

                                    {{-- Linha 2: descrição + campos numéricos --}}
                                    <div class="flex items-start gap-2">
                                        <div class="flex-1">
                                            <flux:textarea wire:model="optionGroups.{{ $gi }}.options.{{ $oi }}.description"
                                                placeholder="Descrição (opcional). Aceita HTML simples."
                                                rows="3"
                                                class="text-xs text-neutral-500" />
                                        </div>
                                        @if (($isVariant && $gi === 0) || empty($group['fixed']))
                                        <div class="w-28 shrink-0"
                                             @if ($isVariant && $gi === 0 && !empty($group['fixed'])) x-on:input="basePrice = parseFloat($event.target.value) || 0" @endif>
                                            <flux:input wire:model="optionGroups.{{ $gi }}.options.{{ $oi }}.additional_price"
                                                type="number" step="0.01" min="0"
                                                label="{{ $isVariant && $gi === 0 ? 'Preço (R$)' : 'Acréscimo (R$)' }}"
                                                placeholder="0,00" />
                                            @error("optionGroups.{$gi}.options.{$oi}.additional_price")
                                                <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                                            @enderror
                                        </div>
                                        @endif
                                        @if (empty($group['fixed']))
                                        <div class="w-20 shrink-0">
                                            <flux:input wire:model="optionGroups.{{ $gi }}.options.{{ $oi }}.max_qty"
                                                type="number" min="1"
                                                label="Máx. opção"
                                                placeholder="Livre" />
                                            @error("optionGroups.{$gi}.options.{$oi}.max_qty")
                                                <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                                            @enderror
                                        </div>
                                        @endif
                                        @if (!empty($group['fixed']))
                                        <div class="w-20 shrink-0">
                                            <flux:input wire:model="optionGroups.{{ $gi }}.options.{{ $oi }}.default_qty"
                                                type="number" min="0"
                                                label="Qtd. fixa"
                                                placeholder="0"
                                                x-on:input="qty = parseInt($event.target.value) || 0; $dispatch('fixedqtyopt{{ $gi }}', { oi: '{{ $oi }}', qty: qty })" />
                                            @error("optionGroups.{$gi}.options.{$oi}.default_qty")
                                                <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                                            @enderror
                                            <p class="text-xs text-blue-600 dark:text-blue-400 mt-1"
                                               x-show="qty > 0 && basePrice > 0"
                                               x-cloak
                                               x-text="'= R$ ' + (basePrice * qty).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })">
                                            </p>
                                        </div>
                                        @endif
                                    </div>
                                </div>
                            @endforeach

                            <button type="button" wire:click="addOption({{ $gi }})"
                                class="inline-flex min-h-8 items-center text-xs text-brand-600 hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300 font-medium">
                                Adicionar opção
                            </button>
                        </div>
                    </div>
                @endforeach
            </div>

            {{-- Estoque inicial (apenas na criação) --}}
            @if (! $isEditing)
            <div class="bg-white border rounded-xl shadow-sm p-6 space-y-4 dark:bg-zinc-800 dark:border-zinc-700">
                <div class="flex items-center justify-between">
                    <h2 class="font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300">Estoque</h2>
                    <flux:checkbox wire:model.live="trackStock" label="Controlar estoque" />
                </div>

                @if ($trackStock)
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <flux:input wire:model="initialQuantity" type="number" min="0" label="Quantidade inicial" placeholder="0"
                            description:trailing="{{ $isEditing ? 'Só vale no cadastro. Para mudar o saldo, use a tela Estoque.' : 'Saldo de partida em cada filial marcada.' }}" />
                    </div>
                    <div>
                        <flux:input wire:model="minQuantity" type="number" min="0" label="Quantidade mínima (alerta)" placeholder="0" />
                        <p class="text-xs text-neutral-500 mt-1 dark:text-neutral-400">Alerta quando estoque ficar abaixo deste valor.</p>
                    </div>
                </div>
                @endif
            </div>
            @else
                @php
                    $stockRoute = app()->bound('current.company') && app('current.company')->canUseSupplyStock() && app('current.company')->stock_module_enabled
                        ? route('admin.stock.products', ['search' => $product?->name])
                        : route('admin.stock.index', ['search' => $product?->name]);
                @endphp
                <div class="bg-white border rounded-xl shadow-sm p-5 flex flex-wrap items-center justify-between gap-3 dark:bg-zinc-800 dark:border-zinc-700">
                    <div>
                        <h2 class="font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300">Estoque (Revenda)</h2>
                        <p class="text-xs text-neutral-600 dark:text-neutral-400 mt-0.5">
                            Gerencie saldo, estoque mínimo e controle por filial na tela de Estoque.
                        </p>
                    </div>
                    <flux:button size="sm" variant="ghost" icon="archive-box" :href="$stockRoute" wire:navigate>
                        Gerenciar estoque
                    </flux:button>
                </div>
            @endif
        </div>

        {{-- Coluna lateral - Imagem --}}
        <div class="bg-white border rounded-xl shadow-sm p-6 space-y-3 dark:bg-zinc-800 dark:border-zinc-700">
            <h2 class="font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300">Imagem</h2>
            <p class="text-sm text-neutral-600 dark:text-neutral-300">Foto que aparece no cardápio. Envie até 2 MB; para iFood, use JPG ou PNG.</p>
            <x-image-upload
                model="image"
                :current-url="$isEditing && $product->image_path ? $product->image_url : null"
                label=""
            />
        </div>
    </div>

    @php
        $fiscalFieldLabels = \App\Support\Fiscal\ProductFiscalProfile::FIELDS;
        $fiscalFieldLabels['origin'] = 'Origem (0 a 8)';
        $fiscalBranches = collect($branches)->filter(fn ($b) => in_array((string) $b->id, array_map('strval', $selectedBranches), true));
        $fiscalExceptions = $fiscalBranches->filter(fn ($b) => $branchFiscalProfiles[$b->id]['enabled'] ?? false);
    @endphp
    @if($this->showsFiscalData)
    <details id="dados-fiscais" class="group bg-white border rounded-xl p-4 dark:bg-zinc-800 dark:border-zinc-700" @if($returnTo) open @endif wire:ignore.self>
        <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-2 rounded-lg font-semibold focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500">
            <h2 class="inline text-sm font-semibold uppercase tracking-wide text-neutral-800 dark:text-neutral-200">Dados fiscais do produto</h2>
            <svg aria-hidden="true" class="size-5 shrink-0 text-neutral-500 transition-transform group-open:rotate-180 dark:text-neutral-400" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.168l3.71-3.938a.75.75 0 1 1 1.08 1.04l-4.25 4.5a.75.75 0 0 1-1.08 0l-4.25-4.5a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
        </summary>
        @if($returnTo)
            <p class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-900/30 dark:text-amber-200">Corrigindo pendência de nota fiscal. Ao salvar, você volta para a tela anterior; a nota não é emitida automaticamente.</p>
        @endif
        <h3 class="mt-3 font-semibold">Cadastro geral <span class="text-sm font-normal text-neutral-500 dark:text-neutral-400">· vale para todas as filiais</span></h3>
        <p class="text-xs text-neutral-500 dark:text-neutral-400 mb-3">
            Preencha conforme a classificação definida pela contabilidade. A NF-e e a NFC-e com CNPJ exigem NCM, CFOP interno, CST/CSOSN, origem, CST PIS e CST COFINS.
            @if($fiscalExceptions->isNotEmpty())
                <span class="font-medium text-neutral-700 dark:text-neutral-200">Com exceção própria: {{ $fiscalExceptions->pluck('name')->implode(', ') }}</span> (veja abaixo o que muda em cada uma).
            @endif
        </p>
        @if($canSave && app()->bound('current.company') && \App\Support\CompanyFeature::enabled('tax_suggestions', app('current.company')->id))
            <div class="mb-4 rounded-lg border border-neutral-200 bg-neutral-50/70 p-3 dark:border-zinc-700 dark:bg-zinc-900/40">
                @include('livewire.admin.fiscal.suggestions', ['batch' => false])
            </div>
        @endif
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            @foreach($fiscalFieldLabels as $field => $label)
                <div>
                    <flux:input wire:model="fiscalData.{{ $field }}" :label="$label" />
                    @error('fiscalData.'.$field) <p role="alert" class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
            @endforeach
        </div>
        @if($canSave)
            <div class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2 text-xs dark:border-zinc-700 dark:bg-zinc-900/40">
                <span class="text-neutral-600 dark:text-neutral-300">
                    {{ $fiscalIbscbsHint ?? 'IBS/CBS (NT 2025.002): obrigatório para Simples e MEI a partir de 04/01/2027.' }}
                </span>
                <flux:button type="button" size="sm" variant="ghost" wire:click="fillIbscbsFromNcm" wire:loading.attr="disabled" wire:target="fillIbscbsFromNcm">Preencher IBS/CBS pelo NCM</flux:button>
            </div>
        @endif
        <div class="mt-3">
            <flux:textarea wire:model="fiscalTaxes" label="Campos tributários adicionais (JSON Focus NFe)" rows="3" />
        </div>
        <div class="mt-5 space-y-4">
            <h3 class="font-semibold">Exceções por filial</h3>
            <p class="text-xs text-neutral-500 dark:text-neutral-400">
                Use só quando uma filial tributa este produto de forma diferente. Preencha apenas o que muda nela: campo vazio usa o cadastro geral (o valor aparece em cinza).
                Se a filial for de outro regime (CST no lugar de CSOSN, ou o contrário), o perfil dela não usa o cadastro geral e precisa de todos os campos.
            </p>
            @error('branchFiscalProfiles') <p role="alert" class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            @foreach($fiscalBranches as $fiscalBranch)
                @php
                    $branchProfileData = $branchFiscalProfiles[$fiscalBranch->id]['data'] ?? [];
                    $branchStandalone = \App\Support\Fiscal\ProductFiscalProfile::isStandalone($fiscalData, $branchProfileData);
                    $branchOverrides = \App\Support\Fiscal\ProductFiscalProfile::overrides($fiscalData, $branchProfileData);
                @endphp
                <div wire:key="fiscal-branch-{{ $fiscalBranch->id }}" id="fiscal-filial-{{ $fiscalBranch->id }}" class="border rounded-lg p-4 space-y-3 dark:border-zinc-700">
                    <flux:switch wire:model.live="branchFiscalProfiles.{{ $fiscalBranch->id }}.enabled" label="{{ $fiscalBranch->name }} — tem tributação diferente do cadastro geral" />
                    @if($branchFiscalProfiles[$fiscalBranch->id]['enabled'] ?? false)
                        <p class="text-xs {{ $branchStandalone ? 'text-amber-700 dark:text-amber-300' : 'text-neutral-600 dark:text-neutral-300' }}">
                            @if($branchStandalone)
                                Regime diferente do cadastro geral: esta filial não usa o cadastro geral. Preencha todos os campos.
                            @elseif($branchOverrides === [])
                                Sem diferença do cadastro geral. Ao salvar, a filial passa a usar só o cadastro geral.
                            @else
                                Muda nesta filial: {{ implode(', ', \App\Support\Fiscal\ProductFiscalProfile::labels(array_keys($branchOverrides))) }}. O resto vem do cadastro geral.
                            @endif
                        </p>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            @foreach($fiscalFieldLabels as $field => $label)
                                @php
                                    $inherited = ! $branchStandalone && \App\Support\Fiscal\ProductFiscalProfile::filled($fiscalData[$field] ?? null) ? 'Geral: '.$fiscalData[$field] : null;
                                @endphp
                                <div>
                                    <flux:input wire:model="branchFiscalProfiles.{{ $fiscalBranch->id }}.data.{{ $field }}" :label="$label" :placeholder="$inherited" />
                                    @error('branchFiscalProfiles.'.$fiscalBranch->id.'.data.'.$field) <p role="alert" class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                                </div>
                            @endforeach
                        </div>
                        @if($canSave)
                            <div class="flex justify-end">
                                <flux:button type="button" size="sm" variant="ghost" wire:click="fillIbscbsFromNcm({{ $fiscalBranch->id }})" wire:loading.attr="disabled" wire:target="fillIbscbsFromNcm({{ $fiscalBranch->id }})">Preencher IBS/CBS pelo NCM</flux:button>
                            </div>
                        @endif
                        <flux:textarea wire:model="branchFiscalProfiles.{{ $fiscalBranch->id }}.taxes" label="Campos tributários adicionais desta filial (JSON Focus NFe)" rows="3" />
                        @error('branchFiscalProfiles.'.$fiscalBranch->id.'.taxes') <p role="alert" class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    @else
                        <p class="text-xs text-neutral-500 dark:text-neutral-400">Usa o cadastro geral.</p>
                    @endif
                </div>
            @endforeach
        </div>
    </details>
    @endif

    <div id="menu-product-save" tabindex="-1" class="scroll-mt-6 space-y-3 pb-8 lg:sticky lg:bottom-0 lg:z-20 lg:bg-white lg:p-3 lg:dark:bg-zinc-900">
        <p class="text-sm text-neutral-600 dark:text-neutral-300">
            @if ($setupStep !== null)
                Antes de salvar, confira o preço, a categoria e a filial marcada. Você pode cadastrar mais produtos em seguida ou avançar no guia.
            @else
                Antes de salvar, confira o preço, as opções, os canais e as filiais. Depois, abra o link da loja e confira como cliente.
            @endif
        </p>
        <div class="flex flex-wrap gap-3">
        @if ($canSave)
        <x-admin.button wire:click="save"
            wire:loading.attr="disabled">
            <span wire:loading.remove wire:target="save">
                {{ $isEditing ? 'Salvar alterações' : 'Criar produto' }}
            </span>
            <span wire:loading wire:target="save">Salvando...</span>
        </x-admin.button>
        @endif
        <a data-setup-hide href="{{ $returnTo ?: route('admin.products.index', $listFilters) }}"
            class="inline-flex items-center gap-2 rounded-lg border border-neutral-300 bg-white px-4 py-2 text-sm font-medium text-neutral-700 hover:bg-neutral-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand-500 dark:border-zinc-600 dark:bg-zinc-700 dark:text-neutral-100 dark:hover:bg-zinc-600">
            {{ $canSave ? ($returnTo ? 'Voltar sem salvar' : 'Cancelar') : 'Voltar' }}
        </a>
        </div>
    </div>
</div>
