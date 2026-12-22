<div class="w-full space-y-6">
    <x-admin.unsaved-guard :save="['saveQrSettings','saveMapLayout','generate']" :ignore="['viewMode']" />
    <x-admin.page-header
        :title="'Mesas e comandas — '.$branch->name" description="Cadastre as mesas uma vez; no PDV o atendente só escolhe o número para abrir a comanda." />

    <x-admin.branch-nav :branch="$branch" current="tables" />

    <x-admin.flash-status :hide-in-setup="false" />


    @if ($canSave)
        <x-admin.form-card title="Gerar mesas" x-enter-next="$wire.generate()">
            <div class="flex flex-wrap items-end gap-3">
                <div class="min-w-44 flex-1">
                    <flux:input wire:model="newCount" type="number" min="1" max="200"
                        label="Quantidade de mesas"
                        placeholder="Ex: 30" />
                </div>
                <x-admin.button wire:click="generate" wire:loading.attr="disabled" wire:target="generate">Gerar mesas</x-admin.button>
            </div>
            <p class="text-xs text-neutral-600 dark:text-neutral-400 mt-2">
                Gera as mesas numeradas de 1 até a quantidade informada. Números já cadastrados não são duplicados.
            </p>
        </x-admin.form-card>
    @endif

    @if ($qrAvailable)
        <x-admin.form-card title="Pedido pelo QR Code da mesa">
            <p class="text-sm text-neutral-600 dark:text-neutral-400">
                O cliente lê o QR da mesa, escolhe no celular e o pedido entra na comanda da mesa e vai para a cozinha/bar, sem o garçom digitar. O pagamento continua no fechamento da comanda.
            </p>

            <div class="mt-4 space-y-4">
                <flux:switch wire:model="qrEnabled" label="Aceitar pedidos pelo QR nesta filial" :disabled="! $canSave" />

                <flux:radio.group wire:model="qrApproval" label="Aprovação do garçom" :disabled="! $canSave">
                    <flux:radio value="first" label="Só o pedido que abre a comanda (recomendado)" description="Evita pedido de quem não está na mesa; os seguintes entram direto." />
                    <flux:radio value="always" label="Todos os pedidos" description="O garçom confirma cada envio na tela de comandas." />
                    <flux:radio value="none" label="Nenhum" description="Tudo vai direto para a produção." />
                </flux:radio.group>

                @if ($canSave)
                    <x-admin.button wire:click="saveQrSettings" wire:loading.attr="disabled" wire:target="saveQrSettings">Salvar configurações de QR</x-admin.button>
                @endif
            </div>

            @if ($this->tables->where('active', true)->isNotEmpty())
                <div class="mt-6 border-t border-neutral-200 pt-4 dark:border-zinc-700">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm font-semibold">QR de cada mesa</p>
                        <flux:button size="sm" icon="printer" :href="route('admin.branches.tables.qr', $branch)" target="_blank" rel="noopener noreferrer">
                            Imprimir todos
                        </flux:button>
                    </div>
                    <ul class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2 md:grid-cols-3">
                        @foreach ($this->tables->where('active', true) as $table)
                            <li class="flex items-center justify-between gap-2 rounded-lg border border-neutral-200 px-3 py-2 text-sm dark:border-zinc-700" wire:key="qr-{{ $table->id }}">
                                <span class="font-semibold">Mesa {{ $table->number }}</span>
                                <span class="flex items-center gap-3">
                                    <a href="{{ route('admin.branches.tables.qr', ['branch' => $branch, 'mesa' => $table->id]) }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-8 max-sm:min-h-11 items-center px-1 text-brand-700 hover:underline dark:text-brand-300">Imprimir</a>
                                    @if ($canSave)
                                        <button type="button" wire:click="rotateQr({{ $table->id }})"
                                            wire:confirm="Trocar o QR da mesa {{ $table->number }}? O cartão impresso antes para de funcionar."
                                            class="inline-flex min-h-8 max-sm:min-h-11 items-center px-1 text-neutral-600 hover:underline dark:text-neutral-300">Trocar QR</button>
                                    @endif
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </x-admin.form-card>
    @endif

    <x-admin.form-card title="Mesas cadastradas">
        @if ($this->tables->isEmpty())
            <x-admin.empty-state icon="squares-2x2" title="Nenhuma mesa cadastrada">
                Informe a quantidade acima e clique em "Gerar mesas" para criar as mesas desta filial.
            </x-admin.empty-state>
        @else
            @if (config('pdv.floor_map_enabled', true))
                <div class="mb-4 flex items-center gap-2" data-unsaved-ignore>
                    <flux:button size="sm" :variant="$viewMode === 'list' ? 'primary' : 'ghost'" wire:click="$set('viewMode', 'list')">Lista</flux:button>
                    <flux:button size="sm" :variant="$viewMode === 'map' ? 'primary' : 'ghost'" wire:click="$set('viewMode', 'map')">Mapa do salão</flux:button>
                </div>
            @endif

            @if ($viewMode === 'map' && config('pdv.floor_map_enabled', true))
                @php
                    $map = $this->map;
                    $zones = collect($map['items'])->pluck('zone')->filter()->unique()->values();
                @endphp
                @if ($canSave)
                    <div
                        x-data="floorMapEditor(@js(['items' => $map['items'], 'width' => $map['width'], 'height' => $map['height']]))"
                        @keydown.window.ctrl.s.prevent="dirty && save()"
                        class="space-y-4"
                    >
                        <p class="text-sm text-neutral-600 dark:text-neutral-400">
                            Arraste cada mesa para o lugar dela no salão. Com a mesa selecionada, as setas movem de 8 em 8 px (Shift: 40 px). O PDV mostra o mesmo desenho.
                        </p>

                        <div x-ref="frame" wire:ignore class="overflow-hidden rounded-xl border border-dashed border-neutral-300 bg-neutral-50 dark:border-zinc-700 dark:bg-zinc-900/50"
                            :style="`height:${Math.ceil(canvasHeight * scale)}px;min-height:12rem`">
                            <div class="relative touch-none select-none" :style="`width:${canvasWidth}px;height:${canvasHeight}px;transform:scale(${scale});transform-origin:top left;background-image:radial-gradient(circle, rgb(163 163 163 / .35) 1px, transparent 1px);background-size:32px 32px`"
                                @pointermove="move($event)" @pointerup="end()" @pointercancel="end()" @click.self="selectedId = null">
                                <template x-for="item in items" :key="item.id">
                                    <button type="button"
                                        class="absolute flex flex-col items-center justify-center border p-1 text-center shadow-sm transition-colors focus-visible:outline-2 focus-visible:outline-brand-500"
                                        :class="[
                                            item.shape === 'round' ? 'rounded-full' : 'rounded-xl',
                                            item.id === selectedId ? 'border-brand-500 bg-brand-50 ring-2 ring-brand-500 dark:bg-brand-900/40' : 'border-neutral-300 bg-white dark:border-zinc-600 dark:bg-zinc-800',
                                            drag && drag.id === item.id ? 'cursor-grabbing' : 'cursor-grab',
                                        ]"
                                        :style="style(item)"
                                        :aria-label="`Mesa ${item.number}, ${item.zone || 'Salão'}, ${item.capacity} lugares. Setas movem a mesa.`"
                                        @pointerdown="start($event, item)"
                                        @keydown="nudge($event, item)"
                                        @focus="select(item)">
                                        <span class="text-sm font-semibold" x-text="`Mesa ${item.number}`"></span>
                                        <span class="text-xs text-neutral-600 dark:text-neutral-400" x-text="`${item.capacity} lug.`"></span>
                                    </button>
                                </template>
                            </div>
                        </div>

                        <div x-show="selected" x-cloak class="grid gap-3 rounded-xl border border-neutral-200 p-4 sm:grid-cols-2 lg:grid-cols-5 dark:border-zinc-700">
                            <template x-if="selected">
                                <div class="contents">
                                    <label class="block text-sm font-medium">Zona
                                        <input type="text" list="floor-zones" maxlength="60" x-model="selected.zone" @input="dirty = true" placeholder="Salão / Varanda"
                                            class="mt-1 block min-h-11 w-full rounded-lg border border-neutral-300 bg-white px-3 text-sm dark:border-zinc-600 dark:bg-zinc-800">
                                    </label>
                                    <label class="block text-sm font-medium">Lugares
                                        <input type="number" min="1" max="50" x-model.number="selected.capacity" @input="dirty = true"
                                            class="mt-1 block min-h-11 w-full rounded-lg border border-neutral-300 bg-white px-3 text-sm dark:border-zinc-600 dark:bg-zinc-800">
                                    </label>
                                    <label class="block text-sm font-medium">Formato
                                        <select :value="selected.shape" @change="setShape($event.target.value)"
                                            class="mt-1 block min-h-11 w-full rounded-lg border border-neutral-300 bg-white px-3 text-sm dark:border-zinc-600 dark:bg-zinc-800">
                                            <option value="square">Quadrada</option>
                                            <option value="round">Redonda</option>
                                            <option value="rect">Retangular</option>
                                        </select>
                                    </label>
                                    <label class="block text-sm font-medium">X (px)
                                        <input type="number" min="0" max="2000" step="8" x-model.number="selected.x" @change="clampField(selected, 'x')"
                                            class="mt-1 block min-h-11 w-full rounded-lg border border-neutral-300 bg-white px-3 text-sm dark:border-zinc-600 dark:bg-zinc-800">
                                    </label>
                                    <label class="block text-sm font-medium">Y (px)
                                        <input type="number" min="0" max="2000" step="8" x-model.number="selected.y" @change="clampField(selected, 'y')"
                                            class="mt-1 block min-h-11 w-full rounded-lg border border-neutral-300 bg-white px-3 text-sm dark:border-zinc-600 dark:bg-zinc-800">
                                    </label>
                                </div>
                            </template>
                        </div>
                        <datalist id="floor-zones">
                            @foreach ($zones as $z)
                                <option value="{{ $z }}"></option>
                            @endforeach
                        </datalist>

                        <div class="flex flex-wrap items-center justify-end gap-3">
                            <span x-show="dirty" x-cloak class="text-sm text-amber-700 dark:text-amber-400">Alterações não salvas.</span>
                            <x-admin.button type="button" x-on:click="save()" x-bind:disabled="!dirty || saving">
                                <span x-show="!saving">Salvar layout</span>
                                <span x-show="saving" x-cloak>Salvando...</span>
                            </x-admin.button>
                        </div>
                    </div>
                @else
                    <div x-data="floorMapView({{ $map['width'] }}, {{ $map['height'] }})" class="overflow-hidden rounded-xl border border-dashed border-neutral-300 bg-neutral-50 dark:border-zinc-700 dark:bg-zinc-900/50" :style="boxStyle">
                        <div class="relative" :style="innerStyle">
                            @foreach ($map['items'] as $i)
                                <div class="absolute flex flex-col items-center justify-center border border-neutral-300 bg-white p-1 text-center dark:border-zinc-600 dark:bg-zinc-800 {{ $i['shape'] === 'round' ? 'rounded-full' : 'rounded-xl' }}"
                                    style="left:{{ $i['x'] }}px;top:{{ $i['y'] }}px;width:{{ $i['w'] }}px;height:{{ $i['h'] }}px">
                                    <span class="text-sm font-semibold">Mesa {{ $i['number'] }}</span>
                                    <span class="text-xs text-neutral-600 dark:text-neutral-400">{{ $i['capacity'] }} lug.</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            @else
                <div class="grid grid-cols-2 sm:grid-cols-4 md:grid-cols-6 gap-2">
                    @foreach ($this->tables as $table)
                        <button
                            type="button"
                            @if ($canSave) wire:click="toggleActive({{ $table->id }})" @else disabled @endif
                            aria-pressed="{{ $table->active ? 'true' : 'false' }}"
                            class="min-h-11 px-3 py-2 rounded-lg text-sm font-semibold border transition-colors focus-visible:outline-2 focus-visible:outline-brand-500 {{ $table->active
                                ? 'bg-green-50 border-green-200 text-green-800 dark:bg-green-900/20 dark:border-green-700 dark:text-green-400'
                                : 'bg-neutral-100 border-neutral-200 text-neutral-600 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-300' }}"
                        >
                            Mesa {{ $table->number }}
                            @unless ($table->active)
                                <span class="block text-xs font-normal">inativa</span>
                            @endunless
                        </button>
                    @endforeach
                </div>
                <p class="text-xs text-neutral-600 dark:text-neutral-400 mt-3">
                    Clique numa mesa para ativar/desativar. Mesas desativadas somem da seleção no PDV.
                </p>
            @endif
        @endif
    </x-admin.form-card>
</div>
