<div class="w-full space-y-6">
    <x-admin.page-header
        :title="'Mesas e comandas — '.$branch->name" description="Cadastre as mesas uma vez; no PDV o atendente só escolhe o número para abrir a comanda." />

    <x-admin.branch-nav :branch="$branch" current="tables" />

    <x-admin.flash-status />


    @if ($canSave)
        <x-admin.form-card title="Gerar mesas" x-enter-next="$wire.generate()">
            <div class="flex items-end gap-3">
                <div class="flex-1">
                    <flux:input wire:model="newCount" type="number" min="1" max="200"
                        label="Quantidade de mesas"
                        placeholder="Ex: 30" />
                </div>
                <flux:button wire:click="generate" variant="primary">Gerar mesas 1..N</flux:button>
            </div>
            <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-2">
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
                    <flux:button wire:click="saveQrSettings" variant="primary">Salvar</flux:button>
                @endif
            </div>

            @if ($this->tables->where('active', true)->isNotEmpty())
                <div class="mt-6 border-t border-neutral-200 pt-4 dark:border-zinc-700">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm font-semibold">QR de cada mesa</p>
                        <flux:button size="sm" icon="printer" :href="route('admin.branches.tables.qr', $branch)" target="_blank">
                            Imprimir todos
                        </flux:button>
                    </div>
                    <ul class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2 md:grid-cols-3">
                        @foreach ($this->tables->where('active', true) as $table)
                            <li class="flex items-center justify-between gap-2 rounded-lg border border-neutral-200 px-3 py-2 text-sm dark:border-zinc-700" wire:key="qr-{{ $table->id }}">
                                <span class="font-semibold">Mesa {{ $table->number }}</span>
                                <span class="flex items-center gap-3">
                                    <a href="{{ route('admin.branches.tables.qr', ['branch' => $branch, 'mesa' => $table->id]) }}" target="_blank" class="inline-flex min-h-8 max-sm:min-h-11 items-center px-1 text-brand-700 hover:underline dark:text-brand-400">Imprimir</a>
                                    @if ($canSave)
                                        <button type="button" wire:click="rotateQr({{ $table->id }})"
                                            wire:confirm="Trocar o QR da mesa {{ $table->number }}? O cartão impresso antes para de funcionar."
                                            class="inline-flex min-h-8 max-sm:min-h-11 items-center px-1 text-neutral-600 hover:underline dark:text-neutral-400">Trocar QR</button>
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
            <p class="text-sm text-neutral-500 dark:text-neutral-400">Nenhuma mesa cadastrada ainda.</p>
        @else
            @if (config('pdv.floor_map_enabled', true))
                <div class="mb-4 flex items-center gap-2">
                    <flux:button size="sm" :variant="$viewMode === 'list' ? 'primary' : 'ghost'" wire:click="$set('viewMode', 'list')">Lista</flux:button>
                    <flux:button size="sm" :variant="$viewMode === 'map' ? 'primary' : 'ghost'" wire:click="$set('viewMode', 'map')">Mapa do salão</flux:button>
                </div>
            @endif

            @if ($viewMode === 'map' && config('pdv.floor_map_enabled', true))
                <div class="space-y-4">
                    <div class="relative min-h-80 overflow-auto rounded-xl border border-dashed border-neutral-300 bg-neutral-50 p-4 dark:border-zinc-700 dark:bg-zinc-900/50">
                        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4 md:grid-cols-6">
                            @foreach ($this->tables->where('active', true) as $table)
                                <button
                                    type="button"
                                    wire:click="selectTableForMap({{ $table->id }})"
                                    class="flex flex-col items-center justify-center border p-3 text-center transition {{ $table->shape === 'round' ? 'rounded-full' : 'rounded-xl' }} {{ $editingTableId === $table->id ? 'border-brand-500 bg-brand-50 dark:bg-brand-900/30' : 'border-neutral-300 bg-white dark:border-zinc-700 dark:bg-zinc-800' }}"
                                >
                                    <span class="font-semibold">Mesa {{ $table->number }}</span>
                                    <span class="text-xs text-neutral-500">{{ $table->zone ?: 'Salão' }} · {{ $table->capacity ?: 4 }} lug.</span>
                                    @if ($table->pos_x !== null && $table->pos_y !== null)
                                        <span class="num text-[11px] text-neutral-500 dark:text-neutral-400">({{ $table->pos_x }}, {{ $table->pos_y }})</span>
                                    @endif
                                </button>
                            @endforeach
                        </div>
                    </div>

                    @if ($editingTableId && $canSave)
                        <div class="grid gap-3 rounded-xl border border-neutral-200 p-4 sm:grid-cols-5 dark:border-zinc-700">
                            <flux:input wire:model="editZone" label="Zona" placeholder="Salão / Varanda" />
                            <flux:input wire:model="editCapacity" type="number" min="1" max="50" label="Lugares" />
                            <flux:select wire:model="editShape" label="Formato">
                                <option value="square">Quadrada</option>
                                <option value="round">Redonda</option>
                                <option value="rect">Retangular</option>
                            </flux:select>
                            <flux:input wire:model="editPosX" type="number" min="0" max="2000" label="X" />
                            <flux:input wire:model="editPosY" type="number" min="0" max="2000" label="Y" />
                            <div class="sm:col-span-5 flex justify-end gap-2">
                                <flux:button size="sm" variant="ghost" wire:click="$set('editingTableId', null)">Cancelar</flux:button>
                                <flux:button size="sm" variant="primary" wire:click="saveTableMeta">Salvar posição</flux:button>
                            </div>
                        </div>
                    @endif
                </div>
            @else
                <div class="grid grid-cols-2 sm:grid-cols-4 md:grid-cols-6 gap-2">
                    @foreach ($this->tables as $table)
                        <button
                            type="button"
                            @if ($canSave) wire:click="toggleActive({{ $table->id }})" @else disabled @endif
                            aria-pressed="{{ $table->active ? 'true' : 'false' }}"
                            class="px-3 py-2 rounded-lg text-sm font-semibold border transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-brand-500 {{ $table->active
                                ? 'bg-green-50 border-green-200 text-green-800 dark:bg-green-900/20 dark:border-green-700 dark:text-green-400'
                                : 'bg-neutral-100 border-neutral-200 text-neutral-600 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-400' }}"
                        >
                            Mesa {{ $table->number }}
                            @unless ($table->active)
                                <span class="block text-xs font-normal">inativa</span>
                            @endunless
                        </button>
                    @endforeach
                </div>
                <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-3">
                    Clique numa mesa para ativar/desativar. Mesas desativadas somem da seleção no PDV.
                </p>
            @endif
        @endif
    </x-admin.form-card>
</div>
