<div class="space-y-6">
    <x-admin.unsaved-guard :save="['saveRules','saveOverride','saveSchedule']" :ignore="['branchScope','tab','productSearch','overrideChannel','overrideMode']" />
    <x-admin.page-header
        title="Preços por canal"
        description="Defina quanto cada produto custa em cada canal e crie preços por horário (Happy Hour)."
        :back-route="route('admin.products.index')"
        back-label="Voltar para Produtos"
    />

    <x-admin.flash-status />

    <x-admin.form-card padding="p-4 space-y-3" data-unsaved-ignore>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <flux:select wire:model.live="branchScope" label="Valer para" :disabled="(bool) $lockedBranchId">
                @unless($lockedBranchId)
                    <option value="">Todas as filiais</option>
                @endunless
                @foreach($branches as $branch)
                    <option value="{{ $branch->id }}">Só a filial {{ $branch->name }}</option>
                @endforeach
            </flux:select>
            <p class="self-end text-sm text-neutral-600 dark:text-neutral-400">
                A regra da filial vale antes da regra de todas as filiais. O cliente sempre paga o preço calculado pelo sistema.
            </p>
        </div>
    </x-admin.form-card>

    <x-admin.section-tabs :current="$tab" label="Seções de preço" :tabs="[
        'rules' => 'Regras por canal',
        'products' => ['label' => 'Preço por produto', 'badge' => $overrideCount ?: null],
        'schedules' => ['label' => 'Happy Hour', 'badge' => $schedules->where('active', true)->count() ?: null],
    ]" />

    @if($tab === 'rules')
        <section id="tabpanel-rules" role="tabpanel" aria-labelledby="tab-rules" class="space-y-4">
            <p class="text-sm text-neutral-600 dark:text-neutral-400">
                Acréscimo ou desconto (%) sobre o preço base em cada canal. Exemplo: 18 no iFood, terminando em ,90. Deixe em branco para usar o preço normal (ou promoção individual do produto). Nos marketplaces, o novo preço vai para o app após sincronizar o cardápio.
            </p>
            <div class="overflow-x-auto rounded-xl border bg-white dark:border-zinc-700 dark:bg-zinc-800">
                <table class="table-stack min-w-full divide-y divide-neutral-200 text-sm dark:divide-zinc-700">
                    <thead>
                        <tr class="bg-neutral-50 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:bg-zinc-900/40 dark:text-neutral-400">
                            <th class="px-3 py-3">Canal</th>
                            <th class="px-3 py-3">Acréscimo (%)</th>
                            <th class="px-3 py-3">Arredondamento</th>
                            <th class="px-3 py-3 text-center">Ligada</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-200 dark:divide-zinc-700">
                        @foreach($channels as $key => $label)
                            <tr wire:key="rule-{{ $key }}">
                                <td data-label="Canal" class="px-3 py-2 font-medium text-neutral-800 dark:text-neutral-100">{{ $label }}</td>
                                <td data-label="Acréscimo (%)" class="px-3 py-2">
                                    <flux:input wire:model="rules.{{ $key }}.markup_pct" placeholder="0" inputmode="decimal" aria-label="Acréscimo em {{ $label }}" class="max-w-32" />
                                    @error("rules.$key.markup_pct") <p role="alert" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                                </td>
                                <td data-label="Arredondamento" class="px-3 py-2">
                                    <flux:select wire:model="rules.{{ $key }}.round_to" aria-label="Arredondamento em {{ $label }}">
                                        @foreach($roundings as $value => $text)
                                            <option value="{{ $value }}">{{ $text }}</option>
                                        @endforeach
                                    </flux:select>
                                </td>
                                <td data-label="Ligada" class="px-3 py-2 text-center">
                                    <label class="inline-flex min-h-11 min-w-11 items-center justify-center md:min-h-8 md:min-w-8">
                                        <input type="checkbox" wire:model="rules.{{ $key }}.active" aria-label="Regra ligada em {{ $label }}" class="rounded border-neutral-300 text-brand-500 focus:ring-brand-400" />
                                    </label>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-admin.form-actions>
                <x-admin.button wire:click="saveRules" wire:loading.attr="disabled">Salvar regras</x-admin.button>
            </x-admin.form-actions>
        </section>
    @endif

    @if($tab === 'products')
        <section id="tabpanel-products" role="tabpanel" aria-labelledby="tab-products" class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            <x-admin.form-card title="Produto">
                <flux:input wire:model.live.debounce.300ms="productSearch" label="Buscar produto" placeholder="Digite 2 letras do nome" icon="magnifying-glass" />
                @if($searchResults->isNotEmpty())
                    <ul class="divide-y divide-neutral-200 rounded-lg border dark:divide-zinc-700 dark:border-zinc-700">
                        @foreach($searchResults as $result)
                            <li wire:key="search-{{ $result->id }}">
                                <button type="button" wire:click="selectProduct({{ $result->id }})" class="flex min-h-11 w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-neutral-50 dark:hover:bg-zinc-700/40">
                                    <span class="font-medium text-neutral-800 dark:text-neutral-100">{{ $result->name }}</span>
                                    <span class="num text-neutral-600 dark:text-neutral-400">R$ {{ number_format((float) $result->price, 2, ',', '.') }}</span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if($product)
                    <div class="space-y-3 border-t pt-4 dark:border-zinc-700">
                        <p class="text-sm text-neutral-700 dark:text-neutral-300">
                            <span class="font-semibold">{{ $product->name }}</span> · preço normal
                            <span class="num">R$ {{ number_format((float) $product->price, 2, ',', '.') }}</span>
                        </p>
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <flux:select wire:model.live="overrideChannel" label="Canal">
                                @foreach($channels as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </flux:select>
                            <flux:select wire:model.live="overrideMode" label="Como calcular">
                                <option value="fixed">Preço fixo (R$)</option>
                                <option value="markup_pct">Preço normal + %</option>
                                <option value="markup_fixed">Preço normal + R$</option>
                            </flux:select>
                            <flux:input wire:model="overrideValue" :label="$overrideMode === 'markup_pct' ? 'Percentual' : 'Valor (R$)'" inputmode="decimal" placeholder="{{ $overrideMode === 'markup_pct' ? '15' : '29,90' }}" />
                            @if($overrideMode !== 'fixed')
                                <flux:select wire:model="overrideRound" label="Arredondamento">
                                    @foreach($roundings as $value => $text)
                                        <option value="{{ $value }}">{{ $text }}</option>
                                    @endforeach
                                </flux:select>
                            @endif
                        </div>
                        <x-admin.form-actions>
                            <x-admin.button wire:click="saveOverride" wire:loading.attr="disabled">Salvar preço do canal</x-admin.button>
                        </x-admin.form-actions>
                    </div>
                @else
                    <x-admin.empty-state title="Nenhum produto escolhido" icon="tag">
                        Busque um produto para ver e mudar o preço dele em cada canal.
                    </x-admin.empty-state>
                @endif
            </x-admin.form-card>

            <x-admin.form-card title="Preço em cada canal agora">
                @if($product)
                    <ul class="divide-y divide-neutral-200 text-sm dark:divide-zinc-700">
                        @foreach($preview as $channel => $resolved)
                            <li wire:key="preview-{{ $channel }}" class="flex items-center justify-between gap-3 py-2">
                                <span class="text-neutral-700 dark:text-neutral-300">{{ $channels[$channel] }}</span>
                                <span class="text-right">
                                    <span class="num font-semibold text-neutral-900 dark:text-neutral-100">R$ {{ number_format($resolved->finalFloat(), 2, ',', '.') }}</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">
                                        @switch($resolved->source)
                                            @case('channel_override') Preço do produto no canal @break
                                            @case('channel_rule') Regra do canal @break
                                            @case('schedule') Happy Hour: {{ $resolved->scheduleName }} @break
                                            @case('promo') Promoção do produto @break
                                            @default Preço normal
                                        @endswitch
                                    </span>
                                </span>
                            </li>
                        @endforeach
                    </ul>

                    @if($overrides->isNotEmpty())
                        <h3 class="pt-2 text-sm font-semibold text-neutral-800 dark:text-neutral-100">Preços próprios deste produto</h3>
                        <ul class="divide-y divide-neutral-200 text-sm dark:divide-zinc-700">
                            @foreach($overrides as $override)
                                <li wire:key="override-{{ $override->id }}" class="flex items-center justify-between gap-3 py-2">
                                    <span>
                                        <span class="font-medium text-neutral-800 dark:text-neutral-100">{{ $channels[$override->channel] ?? $override->channel }}</span>
                                        <span class="block text-xs text-neutral-600 dark:text-neutral-400">
                                            @php($ovVal = (float) $override->value)
                                            {{ $override->branch?->name ?? 'Todas as filiais' }} ·
                                            @if($override->mode === 'fixed') R$ {{ number_format($ovVal, 2, ',', '.') }}
                                            @elseif($override->mode === 'markup_pct') {{ $ovVal >= 0 ? '+' : '−' }}{{ number_format(abs($ovVal), 2, ',', '.') }}%
                                            @else {{ $ovVal >= 0 ? '+' : '−' }}R$ {{ number_format(abs($ovVal), 2, ',', '.') }}
                                            @endif
                                        </span>
                                    </span>
                                    <flux:button size="sm" variant="ghost" icon="trash" wire:click="deleteOverride({{ $override->id }})" wire:confirm="Remover o preço próprio deste canal?" aria-label="Remover preço de {{ $channels[$override->channel] ?? $override->channel }}" />
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @else
                    <p class="text-sm text-neutral-600 dark:text-neutral-400">A prévia aparece quando você escolher um produto.</p>
                @endif
            </x-admin.form-card>
        </section>
    @endif

    @if($tab === 'schedules')
        <section id="tabpanel-schedules" role="tabpanel" aria-labelledby="tab-schedules" class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm text-neutral-600 dark:text-neutral-400">
                    Preço especial em dias e horários. Vale no chat, PDV, totem e API. Nos marketplaces, use as promoções do próprio app.
                </p>
                @unless($showScheduleForm)
                    <x-admin.button wire:click="newSchedule" icon="plus">Criar Happy Hour</x-admin.button>
                @endunless
            </div>

            @if($showScheduleForm)
                <x-admin.form-card :title="$scheduleId ? 'Editar Happy Hour' : 'Novo Happy Hour'">
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <flux:input wire:model="scheduleName" label="Nome" placeholder="Happy Hour do chopp" />
                        <flux:input type="time" wire:model="scheduleStart" label="Começa" />
                        <flux:input type="time" wire:model="scheduleEnd" label="Termina" />
                    </div>
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">Se terminar depois da meia-noite (ex.: 22:00 às 02:00), conta como o dia em que começou.</p>

                    <fieldset>
                        <legend class="mb-1 text-sm font-medium text-neutral-800 dark:text-neutral-100">Dias</legend>
                        <div class="flex flex-wrap gap-2">
                            @foreach($weekDays as $value => $day)
                                <label class="inline-flex min-h-11 items-center gap-2 rounded-lg border px-3 text-sm dark:border-zinc-700">
                                    <input type="checkbox" value="{{ $value }}" wire:model="scheduleDays" class="rounded border-neutral-300 text-brand-500 focus:ring-brand-400" />
                                    {{ $day }}
                                </label>
                            @endforeach
                        </div>
                        @error('scheduleDays') <p role="alert" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </fieldset>

                    <fieldset>
                        <legend class="mb-1 text-sm font-medium text-neutral-800 dark:text-neutral-100">Canais (nenhum marcado = todos)</legend>
                        <div class="flex flex-wrap gap-2">
                            @foreach($directChannels as $channel)
                                <label class="inline-flex min-h-11 items-center gap-2 rounded-lg border px-3 text-sm dark:border-zinc-700">
                                    <input type="checkbox" value="{{ $channel }}" wire:model="scheduleChannels" class="rounded border-neutral-300 text-brand-500 focus:ring-brand-400" />
                                    {{ $channels[$channel] }}
                                </label>
                            @endforeach
                        </div>
                    </fieldset>

                    <div class="space-y-2">
                        <h3 class="text-sm font-medium text-neutral-800 dark:text-neutral-100">Produtos</h3>
                        @error('scheduleItems') <p role="alert" class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                        @foreach($scheduleItems as $index => $item)
                            <div wire:key="schedule-item-{{ $index }}" class="grid grid-cols-1 items-end gap-2 sm:grid-cols-[1fr_10rem_8rem_auto]">
                                <flux:select wire:model="scheduleItems.{{ $index }}.product_id" label="Produto">
                                    <option value="">Escolha</option>
                                    @foreach($productOptions as $option)
                                        <option value="{{ $option->id }}">{{ $option->name }} (R$ {{ number_format((float) $option->price, 2, ',', '.') }})</option>
                                    @endforeach
                                </flux:select>
                                <flux:select wire:model.live="scheduleItems.{{ $index }}.promo_type" label="Tipo">
                                    <option value="percent_off">Desconto %</option>
                                    <option value="fixed">Preço fixo R$</option>
                                </flux:select>
                                <flux:input wire:model="scheduleItems.{{ $index }}.promo_value" label="{{ ($item['promo_type'] ?? '') === 'fixed' ? 'Preço' : 'Desconto' }}" inputmode="decimal" />
                                <flux:button variant="ghost" icon="trash" wire:click="removeScheduleItem({{ $index }})" aria-label="Remover produto do Happy Hour" />
                                @error("scheduleItems.$index.product_id") <p role="alert" class="text-xs text-red-600 sm:col-span-4 dark:text-red-400">{{ $message }}</p> @enderror
                                @error("scheduleItems.$index.promo_value") <p role="alert" class="text-xs text-red-600 sm:col-span-4 dark:text-red-400">{{ $message }}</p> @enderror
                            </div>
                        @endforeach
                        <flux:button size="sm" variant="outline" icon="plus" wire:click="addScheduleItem">Adicionar produto</flux:button>
                    </div>

                    <x-admin.form-actions>
                        <flux:button variant="ghost" wire:click="cancelSchedule">Cancelar</flux:button>
                        <x-admin.button wire:click="saveSchedule" wire:loading.attr="disabled">Salvar Happy Hour</x-admin.button>
                    </x-admin.form-actions>
                </x-admin.form-card>
            @endif

            @if($schedules->isEmpty() && ! $showScheduleForm)
                <x-admin.empty-state title="Nenhum Happy Hour criado" icon="clock">
                    Crie um preço especial por dia e horário, por exemplo chopp com 30% de desconto de segunda a sexta, das 17h às 19h.
                    <x-slot:action>
                        <x-admin.button wire:click="newSchedule" icon="plus">Criar Happy Hour</x-admin.button>
                    </x-slot:action>
                </x-admin.empty-state>
            @elseif($schedules->isNotEmpty())
                <ul class="divide-y divide-neutral-200 rounded-xl border bg-white dark:divide-zinc-700 dark:border-zinc-700 dark:bg-zinc-800">
                    @foreach($schedules as $schedule)
                        <li wire:key="schedule-{{ $schedule->id }}" class="flex flex-wrap items-center justify-between gap-3 p-4">
                            <div class="min-w-0">
                                <p class="font-medium text-neutral-800 dark:text-neutral-100">
                                    {{ $schedule->name }}
                                    @unless($schedule->active)
                                        <span class="ml-1 rounded-full bg-neutral-100 px-2 py-0.5 text-xs text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300">Pausado</span>
                                    @endunless
                                </p>
                                <p class="text-xs text-neutral-600 dark:text-neutral-400">
                                    {{ collect($schedule->days_of_week)->map(fn ($d) => $weekDays[(string) $d] ?? $d)->implode(', ') }}
                                    · {{ substr($schedule->starts_at, 0, 5) }}–{{ substr($schedule->ends_at, 0, 5) }}
                                    · {{ $schedule->branch?->name ?? 'Todas as filiais' }}
                                    · {{ $schedule->items->count() }} produto(s)
                                </p>
                            </div>
                            <div class="flex gap-2">
                                <flux:button size="sm" variant="ghost" wire:click="toggleSchedule({{ $schedule->id }})">{{ $schedule->active ? 'Pausar' : 'Ativar' }}</flux:button>
                                <flux:button size="sm" variant="outline" wire:click="editSchedule({{ $schedule->id }})">Editar</flux:button>
                                <flux:button size="sm" variant="ghost" icon="trash" wire:click="deleteSchedule({{ $schedule->id }})" wire:confirm="Excluir este Happy Hour?" aria-label="Excluir {{ $schedule->name }}" />
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif
</div>
