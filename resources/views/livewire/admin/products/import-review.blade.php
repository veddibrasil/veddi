@php
    $channelPrice = str_starts_with($bulkField, 'channel_prices.');
    $fieldClass = 'mt-1 block min-h-11 w-full min-w-0 rounded-lg border border-zinc-300 bg-white px-3 py-2 text-base font-normal text-zinc-900 shadow-xs placeholder:text-zinc-500 focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none sm:text-sm dark:placeholder:text-zinc-400 dark:focus:ring-brand-400 dark:border-zinc-600 dark:bg-zinc-800 dark:text-white';
    $checkClass = 'size-5 shrink-0 cursor-pointer rounded border-zinc-300 accent-brand-600 text-brand-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-400';
@endphp
<div class="space-y-3 rounded-xl bg-zinc-50 p-4 dark:bg-zinc-800/60">
    <div class="flex flex-wrap items-center gap-2">
        <h3 class="mr-auto font-semibold">Edição em massa</h3>
        <flux:button variant="ghost" wire:click="markAll(true)">Marcar todos</flux:button>
        <flux:button variant="ghost" wire:click="markAll(false)">Desmarcar todos</flux:button>
    </div>
    <div class="grid items-end gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <flux:select wire:model.live="bulkField" label="Alterar nos itens marcados">
            <option value="category">Categoria</option>
            <option value="active">Produto ativo</option>
            <option value="price">Preço base</option>
            <option value="promo_price">Preço promocional</option>
            @foreach ($availability as $key => $label)
                <option value="availability.{{ $key }}">Disponibilidade · {{ $label }}</option>
            @endforeach
            @foreach ($priceChannels as $key => $label)
                <option value="channel_prices.{{ $key }}">Preço · {{ $label }}</option>
            @endforeach
        </flux:select>
        @if ($bulkField === 'category')
            <flux:input wire:model="bulkValue" label="Nova categoria" maxlength="80" />
        @elseif ($bulkField === 'active' || str_starts_with($bulkField, 'availability.'))
            <flux:select wire:model="bulkValue" label="Situação">
                <option value="">Escolha</option>
                <option value="1">Ativar</option>
                <option value="0">Desativar</option>
            </flux:select>
        @else
            <flux:select wire:model.live="bulkMode" label="Ação">
                <option value="set">Definir preço</option>
                @if ($bulkField !== 'promo_price')
                    <option value="percent_up">Aumentar em %</option>
                    <option value="percent_down">Reduzir em %</option>
                    <option value="fixed_up">Aumentar em R$</option>
                    <option value="fixed_down">Reduzir em R$</option>
                @else
                    <option value="percentage">Desconto em %</option>
                @endif
                @if ($bulkField !== 'price')
                    <option value="clear">Remover preço</option>
                @endif
            </flux:select>
            @if ($bulkMode !== 'clear')
                <flux:input type="number" min="0.01" step="0.01" wire:model="bulkValue" :label="str_starts_with($bulkMode, 'percent') ? 'Percentual (%)' : 'Valor (R$)'" />
            @endif
        @endif
        <flux:button wire:click="applyBulk" :disabled="!$selectedCount">Aplicar aos marcados ({{ $selectedCount }})</flux:button>
    </div>
    @if ($channelPrice)
        <p class="text-sm">O reajuste usa o preço do canal ou, se estiver em branco, o preço base.</p>
    @endif
    @if ($bulkNotice)
        <p role="status" class="text-sm">{{ $bulkNotice }}</p>
    @endif
</div>

@foreach ($reviewRows as $idx => $row)
    @php
        $path = "reviewRows.$idx";
        $combo = \App\Services\Catalog\MenuImportReview::comboPricing($row);
    @endphp
    <article wire:key="review-{{ $activeJob->id }}-{{ $idx }}" aria-label="Item {{ $idx + 1 }}"
        class="@container overflow-hidden rounded-xl border border-zinc-200 bg-white text-sm text-zinc-800 shadow-xs dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100">
        <header class="flex flex-wrap items-center justify-between gap-x-3 border-b border-zinc-200 bg-zinc-50 px-3 py-1 @md:px-5 dark:border-zinc-700 dark:bg-zinc-800/60">
            <label class="flex min-h-11 cursor-pointer items-center gap-2 font-semibold">
                <input type="checkbox" wire:model.live="{{ $path }}.selected" class="{{ $checkClass }}"> Incluir item {{ $idx + 1 }}
            </label>
            <label class="flex min-h-11 cursor-pointer items-center gap-2 font-medium">
                <input type="checkbox" wire:model="{{ $path }}.active" class="{{ $checkClass }}"> Ativo
            </label>
        </header>
        <div class="space-y-3 p-3 @md:p-5">
            <div class="grid grid-cols-1 gap-3 font-medium @md:grid-cols-2 @4xl:grid-cols-12">
                <label class="min-w-0 @4xl:col-span-4">Produto<textarea rows="1" class="{{ $fieldClass }} field-sizing-content resize-y leading-6" placeholder="Nome do produto" maxlength="150" wire:model="{{ $path }}.name" x-on:keydown.enter.prevent></textarea></label>
                <label class="min-w-0 @4xl:col-span-3">Categoria<input class="{{ $fieldClass }}" placeholder="Nome da categoria" maxlength="80" wire:model="{{ $path }}.category"></label>
                <label class="min-w-0 @4xl:col-span-2">{{ $combo && !$combo['variable'] ? 'Total do combo' : 'Preço base' }} (R$)
                    <input class="{{ $fieldClass }} tabular-nums" type="number" inputmode="decimal" min="0" step="0.01" placeholder="0,00" wire:model.blur="{{ $path }}.price">
                    @if (blank($row['price']) && !$row['is_variant'])
                        <span class="mt-1 block text-xs text-amber-800 dark:text-amber-300">{{ $combo ? 'Cobrado por unidade' : 'Informe o preço base' }}</span>
                    @endif
                </label>
                <div class="min-w-0 @4xl:col-span-3">
                    <label for="promo-{{ $idx }}">Promoção</label>
                    <div class="mt-1 flex min-h-11 rounded-lg border border-zinc-300 shadow-xs focus-within:border-brand-500 focus-within:ring-2 focus-within:ring-brand-200 dark:border-zinc-600 dark:bg-zinc-800 dark:focus-within:ring-brand-400">
                        <select class="w-16 shrink-0 cursor-pointer rounded-l-lg border-0 border-r border-zinc-300 bg-zinc-50 px-2 text-sm focus-visible:outline-2 focus-visible:-outline-offset-2 dark:border-zinc-600 dark:bg-zinc-700" aria-label="Tipo de promoção do item {{ $idx + 1 }}" wire:model="{{ $path }}.promo_type">
                            <option value="fixed" aria-label="Preço promocional em reais">R$</option>
                            <option value="percentage" aria-label="Desconto percentual">%</option>
                        </select>
                        <input id="promo-{{ $idx }}" aria-label="Valor da promoção do item {{ $idx + 1 }}" class="min-w-0 flex-1 rounded-r-lg border-0 bg-transparent px-2 text-base font-normal tabular-nums placeholder:text-zinc-500 focus:outline-none sm:text-sm dark:placeholder:text-zinc-400" type="number" inputmode="decimal" min="0.01" step="0.01" placeholder="Opcional" wire:model="{{ $path }}.promo_price">
                    </div>
                </div>
            </div>
            @if ($combo)
                <p class="text-sm font-medium tabular-nums {{ $combo['variable'] ? 'text-amber-800 dark:text-amber-300' : 'text-zinc-600 dark:text-zinc-300' }}">{{ $combo['note'] }}</p>
            @endif
            @if (!empty($row['photo_url']) && \App\Jobs\ImportMenuPhoto::allowed($row['photo_url']))
                <label class="flex min-h-11 cursor-pointer items-center gap-3">
                    <img src="{{ $row['photo_url'] }}" loading="lazy" referrerpolicy="no-referrer" alt="Foto do item {{ $idx + 1 }}" class="size-16 rounded-lg border border-zinc-200 object-cover dark:border-zinc-700">
                    <input type="checkbox" class="{{ $checkClass }}" wire:model="{{ $path }}.import_photo"> Importar foto
                </label>
            @elseif (!empty($row['pdf_photo']))
                <p class="text-sm font-medium">Imagem do PDF selecionada</p>
            @endif
            @if (!empty($row['missing_groups']))
                <p class="text-amber-800 dark:text-amber-300">Não foi possível consultar os complementos deste produto.</p>
            @endif
            @if (!empty($row['unavailable_prices']))
                <p class="text-amber-800 dark:text-amber-300">
                    Estes preços foram lidos, mas a edição nesses canais está indisponível. Eles ficarão fora da importação.
                    @foreach ($row['unavailable_prices'] as $key => $amount)
                        {{ \App\Services\Catalog\ProductPriceResolver::channelLabel($key) }} R$ {{ number_format($amount, 2, ',', '.') }}{{ $loop->last ? '.' : ',' }}
                    @endforeach
                </p>
            @endif
            @if ($expandedRow !== $idx)
                @if (filled($row['description']))
                    <p class="line-clamp-2 break-words text-zinc-600 dark:text-zinc-300">{{ $row['description'] }}</p>
                @else
                    <p class="text-zinc-500 dark:text-zinc-400">Sem descrição</p>
                @endif
                @foreach ($row['option_groups'] as $group)
                    <div class="rounded-lg bg-zinc-50 px-3 py-2 dark:bg-zinc-800">
                        <p class="break-words font-medium">{{ $group['name'] }} · {{ count($group['options']) }} {{ count($group['options']) === 1 ? 'opção' : 'opções' }}</p>
                        <p class="line-clamp-2 break-words text-zinc-600 dark:text-zinc-300">
                            {{ collect($group['options'])->take(3)->pluck('name')->join(' · ') }}{{ count($group['options']) > 3 ? '…' : '' }}
                        </p>
                    </div>
                @endforeach
            @endif
            <button type="button" class="flex min-h-11 w-full cursor-pointer items-center justify-between gap-2 border-t border-zinc-200 pt-2 text-left font-semibold text-brand-600 hover:text-brand-500 focus-visible:outline-2 dark:border-zinc-700 dark:text-brand-200"
                wire:click="$set('expandedRow', {{ $expandedRow === $idx ? 'null' : $idx }})"
                aria-expanded="{{ $expandedRow === $idx ? 'true' : 'false' }}">
                {{ $expandedRow === $idx ? 'Fechar detalhes' : 'Editar detalhes, opções e canais' }}
                <svg aria-hidden="true" class="size-5 shrink-0 {{ $expandedRow === $idx ? 'rotate-180' : '' }}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m6 9 6 6 6-6"/></svg>
            </button>
            @if ($expandedRow === $idx)
                <div wire:key="details-{{ $activeJob->id }}-{{ $idx }}" class="space-y-4 pb-3">
                    @if ($activeJob->source_type === 'pdf')
                        <fieldset class="min-w-0">
                            <legend class="font-medium">Foto do produto</legend>
                            @if ($this->pdfPhotos)
                                <p class="text-sm text-zinc-600 dark:text-zinc-300">O PDF pode incluir logotipos. Selecione apenas a foto deste produto.</p>
                                <div class="mt-2 flex max-h-64 flex-wrap gap-2 overflow-y-auto">
                                    <label class="flex min-h-11 cursor-pointer items-center gap-2 rounded-lg border border-zinc-300 p-2">
                                        <input type="radio" class="{{ $checkClass }}" wire:model="{{ $path }}.pdf_photo" value=""> Sem foto
                                    </label>
                                    @foreach ($this->pdfPhotos as $key => $preview)
                                        <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-zinc-300 p-2">
                                            <input type="radio" class="{{ $checkClass }}" wire:model="{{ $path }}.pdf_photo" value="{{ $key }}">
                                            <img src="{{ $preview }}" alt="Imagem {{ $loop->iteration }} do PDF" class="size-20 object-contain">
                                        </label>
                                    @endforeach
                                </div>
                            @else
                                <p class="text-sm text-zinc-600 dark:text-zinc-300">Nenhuma imagem JPEG compatível encontrada no PDF.</p>
                            @endif
                        </fieldset>
                    @endif
                    <label class="block font-medium">Descrição<textarea rows="3" placeholder="Ingredientes e detalhes do produto" class="{{ $fieldClass }}" maxlength="5000" wire:model="{{ $path }}.description"></textarea></label>
                    <div class="grid grid-cols-1 gap-3 @md:grid-cols-2">
                        <label>Código de barras<input class="{{ $fieldClass }}" maxlength="60" wire:model="{{ $path }}.barcode"></label>
                        <label>Preparo (min)<input class="{{ $fieldClass }}" type="number" min="1" max="1440" wire:model="{{ $path }}.prep_time_minutes"></label>
                    </div>
                    <fieldset>
                        <legend class="font-medium">Disponibilidade</legend>
                        <div class="mt-2 grid grid-cols-1 gap-2 @sm:grid-cols-2 @2xl:grid-cols-3 @4xl:grid-cols-4">
                            @foreach ($availability as $key => $label)
                                <label class="flex min-h-11 cursor-pointer items-center gap-2 rounded-lg border border-zinc-200 px-3 has-checked:border-brand-200 has-checked:bg-brand-50 dark:border-zinc-700 dark:has-checked:bg-brand-900"><input type="checkbox" class="{{ $checkClass }}" wire:model="{{ $path }}.availability.{{ $key }}"> {{ $label }}</label>
                            @endforeach
                        </div>
                    </fieldset>
                    @if ($priceChannels)
                        <fieldset>
                            <legend class="font-medium">Preços fixos por canal (R$)</legend>
                            <p class="mb-2 text-zinc-600 dark:text-zinc-300">O valor fixo substitui o preço promocional. Deixe em branco para seguir as regras do canal.</p>
                            <div class="grid grid-cols-1 gap-3 @sm:grid-cols-2 @2xl:grid-cols-3 @4xl:grid-cols-4">
                                @foreach ($priceChannels as $key => $label)
                                    <label>{{ $label }}<input class="{{ $fieldClass }}" type="number" min="0.01" step="0.01" inputmode="decimal" placeholder="Automático" wire:model="{{ $path }}.channel_prices.{{ $key }}"></label>
                                @endforeach
                            </div>
                        </fieldset>
                    @endif
                    <label class="flex min-h-11 items-center gap-2">
                        <input type="checkbox" class="{{ $checkClass }}" wire:model.live="{{ $path }}.is_variant"> Preço definido pelas variações
                    </label>
                    @if ($row['is_variant'])
                        <p>Use preço base zero. No primeiro grupo, defina mínimo e máximo iguais a 1 e informe o preço integral de cada opção.</p>
                    @endif
                    @foreach ($row['option_groups'] as $gi => $group)
                        @php $groupPath = "$path.option_groups.$gi"; @endphp
                        <fieldset class="min-w-0 space-y-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                            <legend class="px-2 font-semibold">Grupo {{ $gi + 1 }} · {{ count($group['options']) }} {{ count($group['options']) === 1 ? 'opção' : 'opções' }}</legend>
                            <div class="grid grid-cols-2 gap-3 @xl:grid-cols-4">
                                <label class="col-span-2 min-w-0">Nome do grupo<input class="{{ $fieldClass }}" wire:model="{{ $groupPath }}.name" maxlength="150"></label>
                                <label>Mínimo<input class="{{ $fieldClass }}" type="number" min="0" wire:model="{{ $groupPath }}.min"></label>
                                <label>Máximo<input class="{{ $fieldClass }}" type="number" min="1" wire:model="{{ $groupPath }}.max"></label>
                            </div>
                            @foreach ($group['options'] as $oi => $option)
                                @php $optionPath = "$groupPath.options.$oi"; @endphp
                                <div class="grid grid-cols-2 items-end gap-3 border-t border-zinc-200 pt-3 @lg:grid-cols-6 @5xl:grid-cols-12 dark:border-zinc-700">
                                    <label class="col-span-2 min-w-0 @lg:col-span-3 @5xl:col-span-4">Opção {{ $oi + 1 }}<textarea rows="2" class="{{ $fieldClass }}" maxlength="150" wire:model="{{ $optionPath }}.name"></textarea></label>
                                    <label class="col-span-2 min-w-0 @lg:col-span-3 @5xl:col-span-4">Descrição<textarea rows="2" class="{{ $fieldClass }}" maxlength="2000" wire:model="{{ $optionPath }}.description"></textarea></label>
                                    <label class="col-span-2 min-w-0">{{ ($combo['variable'] ?? false) ? 'Por unidade' : ($row['is_variant'] && $gi === 0 ? 'Preço' : 'Acréscimo') }} (R$)<input class="{{ $fieldClass }}" type="number" min="0" step="0.01" wire:model="{{ $optionPath }}.price"></label>
                                    <label class="flex min-h-11 items-center gap-2 @lg:col-span-2 @5xl:col-span-1"><input class="{{ $checkClass }}" type="checkbox" wire:model="{{ $optionPath }}.active"> Ativa</label>
                                    <flux:button class="min-h-11 justify-self-end @lg:col-span-2 @5xl:col-span-1" variant="ghost" icon="trash" aria-label="Excluir opção {{ $oi + 1 }}" wire:click="editOptions({{ $idx }}, {{ $gi }}, {{ $oi }}, true)" />
                                </div>
                            @endforeach
                            <div class="flex flex-wrap gap-2">
                                <flux:button wire:click="editOptions({{ $idx }}, {{ $gi }})">Adicionar opção</flux:button>
                                <flux:button variant="ghost" wire:click="editOptions({{ $idx }}, {{ $gi }}, null, true)">Excluir grupo</flux:button>
                            </div>
                        </fieldset>
                    @endforeach
                    <flux:button class="max-w-full whitespace-normal" wire:click="editOptions({{ $idx }})">Adicionar grupo de opções</flux:button>
                </div>
            @endif
        </div>
    </article>
@endforeach
