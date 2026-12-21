<div class="space-y-4 {{ $userStation === 'entrega' ? 'pb-24 lg:pb-4' : '' }}" x-data="stationPrintListener()">
    <x-admin.page-header :back-route="route('admin.orders.index')" :title="$order->displayNumber()" title-class="font-mono whitespace-nowrap" description="Itens, pagamento e andamento do pedido.">
        <x-slot:actions>
            <div class="flex flex-wrap items-center gap-1.5">
            @if (! $userStation)
                <a href="{{ route('admin.orders.receipt', $order) }}" target="_blank"
                   @click.prevent="printStation({{ $order->id }}, 'geral', $el.href)"
                   class="inline-flex items-center gap-1.5 text-sm font-medium bg-neutral-100 text-neutral-600 hover:bg-neutral-200 dark:bg-zinc-700 dark:text-neutral-300 dark:hover:bg-zinc-600 px-3 py-2 rounded-lg transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                    </svg>
                    Imprimir cupom
                </a>
            @endif
            @if ($order->isDeliveryOrder() && ($userStation === 'entrega' || ! $userStation))
                <a href="{{ route('admin.orders.receipt', ['order' => $order->id, 'station' => 'entrega']) }}" target="_blank"
                   @click.prevent="printStation({{ $order->id }}, 'entrega', $el.href)"
                   class="inline-flex items-center gap-1.5 text-sm font-medium bg-green-100 text-green-700 hover:bg-green-200 dark:bg-green-900/30 dark:text-green-400 dark:hover:bg-green-900/50 px-3 py-2 rounded-lg transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                    </svg>
                    Cupom entrega
                </a>
            @endif
            @if ($userStation === 'cozinha' || ! $userStation)
                <a href="{{ route('admin.orders.receipt', ['order' => $order->id, 'station' => 'cozinha']) }}" target="_blank"
                   @click.prevent="printStation({{ $order->id }}, 'cozinha', $el.href)"
                   class="inline-flex items-center gap-1.5 text-sm font-medium bg-brand-100 text-brand-700 hover:bg-brand-200 dark:bg-brand-900/30 dark:text-brand-400 dark:hover:bg-brand-900/50 px-3 py-2 rounded-lg transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                    </svg>
                    Cupom cozinha
                </a>
            @endif
            @if ($userStation === 'bar' || ! $userStation)
                <a href="{{ route('admin.orders.receipt', ['order' => $order->id, 'station' => 'bar']) }}" target="_blank"
                   @click.prevent="printStation({{ $order->id }}, 'bar', $el.href)"
                   class="inline-flex items-center gap-1.5 text-sm font-medium bg-blue-100 text-blue-700 hover:bg-blue-200 dark:bg-blue-900/30 dark:text-blue-400 dark:hover:bg-blue-900/50 px-3 py-2 rounded-lg transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                    </svg>
                    Cupom bar
                </a>
            @endif
            </div>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- O componente lazy mantém seu próprio estado durante as atualizações rápidas do formulário fiscal. --}}
    <div wire:ignore wire:key="order-sales-suggestions-{{ $order->id }}">
        <x-admin.sales-suggestions context="orders" :order-id="$order->id" />
    </div>

    {{-- Avisos antes do resumo iFood: o resultado de aceitar/recusar não pode ficar escondido lá embaixo. --}}
    @if (session('status'))
        <div role="status" class="bg-green-50 border border-green-200 text-green-700 px-4 py-3 rounded-lg text-sm dark:bg-green-900/30 dark:border-green-700 dark:text-green-400">
            {{ session('status') }}
        </div>
    @endif

    @if (session('error'))
        <div role="alert" class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg text-sm dark:bg-red-900/30 dark:border-red-700 dark:text-red-400">
            {{ session('error') }}
        </div>
    @endif

    @error('status')
        <div role="alert" class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg text-sm dark:bg-red-900/30 dark:border-red-700 dark:text-red-400">
            {{ $message }}
        </div>
    @enderror

    @error('orderAcceptance')
        <p role="alert" class="rounded-lg bg-red-50 px-4 py-3 text-sm text-red-700 dark:bg-red-900/30 dark:text-red-300">{{ $message }}</p>
    @enderror

    @if ($order->awaitingAcceptance())
        <x-admin.form-card padding="p-4">
            @include('livewire.admin.orders.partials.order-acceptance', ['canAccept' => $canUpdate && $userStation !== 'entrega', 'canReject' => $canUpdate && ! $userStation, 'large' => true])
        </x-admin.form-card>
    @endif

    @if ($order->channel === 'ifood')
        @include('livewire.admin.orders.partials.ifood-summary')
        @include('livewire.admin.orders.partials.ifood-disputes')
    @elseif ($order->channel === '99food')
        @include('livewire.admin.orders.partials.food99-summary')
        @include('livewire.admin.orders.partials.food99-requests')
    @elseif ($order->channel === 'keeta')
        @include('livewire.admin.orders.partials.keeta-summary')
        @include('livewire.admin.orders.partials.keeta-requests')
    @endif

    @if ($order->scheduled_at && ! $order->isMarketplaceOrder())
        <div class="flex items-center gap-3 bg-amber-50 border border-amber-300 rounded-xl px-4 py-3 dark:bg-amber-900/20 dark:border-amber-700">
            <flux:icon.clock class="size-6 shrink-0 text-amber-700 dark:text-amber-300" aria-hidden="true" />
            <div>
                <p class="font-bold text-amber-800 dark:text-amber-300">Pedido Agendado</p>
                <p class="text-sm text-amber-700 dark:text-amber-400">
                    Entrega/Retirada prevista para
                    <strong>{{ $order->scheduled_at->setTimezone(config('app.timezone'))->format('d/m/Y \à\s H:i') }}</strong>
                </p>
            </div>
        </div>
    @endif

    {{-- Main Grid: left (items + notes) | right (status, payment) --}}
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">

        {{-- Left Column --}}
        <div class="lg:col-span-2 space-y-4">

            {{-- Customer + Branch --}}
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <x-admin.form-card padding="p-4">
                    <p class="text-xs text-neutral-500 uppercase tracking-wide mb-2 dark:text-neutral-400">Cliente</p>
                    <p class="font-semibold text-neutral-800 dark:text-neutral-100">{{ $order->customer?->name ?? 'Consumidor não identificado' }}</p>
                    @if ($marketplace = $order->marketplaceDetails())
                        {{-- O telefone do cadastro de marketplace é interno; o contato é o 0800/número virtual + localizador do pedido. --}}
                        @if ($marketplace->customerPhone())
                            <p class="text-sm text-neutral-500 dark:text-neutral-400">
                                {{ $marketplace->customerPhone() }}@if ($marketplace->phoneLocalizer()) · localizador {{ $marketplace->phoneLocalizer() }}@endif
                            </p>
                        @endif
                    @elseif ($order->customer)
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ $order->customer->phone }}</p>
                        @if ($order->customer->email)
                            <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ $order->customer->email }}</p>
                        @endif
                        @php $customerAddress = implode(', ', array_filter([$order->customer->address, $order->customer->neighborhood])); @endphp
                        @if ($customerAddress !== '')
                            <p class="text-sm text-neutral-500 mt-1 dark:text-neutral-400">{{ $customerAddress }}</p>
                        @endif
                    @endif
                </x-admin.form-card>
                <x-admin.form-card padding="p-4">
                    <p class="text-xs text-neutral-500 uppercase tracking-wide mb-2 dark:text-neutral-400">Filial</p>
                    <p class="font-semibold text-neutral-800 dark:text-neutral-100">{{ $order->branch->name }}</p>
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ $order->branch->displayAddress() }}</p>
                    <p class="text-xs text-neutral-500 mt-2 dark:text-neutral-400">Pedido em {{ $order->created_at->format('d/m/Y \à\s H:i') }}</p>
                </x-admin.form-card>
            </div>

            {{-- Tipo de pedido --}}
            @if ($order->isDeliveryOrder())
                @php
                    $mapboxToken     = config('services.mapbox.token');
                    $deliveryRecord  = $order->deliveryAddressRecord;
                    $customerRecord  = $order->customer?->addressRecord;
                    $sourceRecord    = $deliveryRecord ?? $customerRecord;

                    $addrFull = implode(', ', array_filter([
                        $sourceRecord?->line1,
                        $sourceRecord?->number,
                        $sourceRecord?->complement,
                        $sourceRecord?->neighborhood,
                        $sourceRecord?->city,
                        $sourceRecord?->cep,
                    ]));
                    $googleMapsUrl = 'https://maps.google.com/?q=' . urlencode($addrFull);

                    // Pedido de marketplace não tem telefone real do cliente (é 0800/virtual + localizador)
                    // e, na entrega pela plataforma, não há motoboy da loja pra chamar.
                    $rawPhone = $order->isMarketplaceOrder() ? '' : preg_replace('/\D/', '', $order->customer?->phone ?? '');
                    $whatsappPhone = $rawPhone === '' ? null : (strlen($rawPhone) <= 11 ? '55' . $rawPhone : $rawPhone);
                    $showMotoboyLink = ! $order->marketplaceDetails()?->isDeliveredByPlatform();
                    $whatsappUrl = 'https://wa.me/' . $whatsappPhone;

                    $motoboyMsg = "🛵 *Entrega #{$order->order_number}*\n\n📍 *Endereço:* {$addrFull} \n\n {$googleMapsUrl}" ;
                    $motoboyWhatsappUrl = 'https://wa.me/?text=' . rawurlencode($motoboyMsg);
                @endphp

                <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
                    <div class="flex items-center justify-between px-4 py-3 border-b dark:border-zinc-700">
                        <div class="flex items-center gap-2">
                            <flux:icon.truck class="size-5 text-neutral-500 dark:text-neutral-400" aria-hidden="true" />
                            <div>
                                <p class="font-semibold text-sm text-neutral-800 dark:text-neutral-100">Entrega</p>
                                @if ($addrFull)
                                    <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ $addrFull }}</p>
                                @endif
                            </div>
                        </div>
                        <div class="flex items-center gap-3 shrink-0">
                            @if ($userStation === 'entrega')
                                <div class="text-right">
                                    <p class="text-[10px] uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Taxa de frete</p>
                                    <p class="text-sm font-bold text-neutral-800 dark:text-neutral-100">
                                        @if ($order->delivery_fee > 0)
                                            R$ {{ number_format($order->delivery_fee, 2, ',', '.') }}
                                        @else
                                            <span class="text-green-600 dark:text-green-400">Grátis</span>
                                        @endif
                                    </p>
                                </div>
                            @endif
                            @if ($canUpdate && $order->isEditable() && !$editingAddress)
                                <button type="button" wire:click="startEditAddress"
                                        class="tap text-xs font-medium text-brand-600 hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300 transition-colors">
                                    Editar endereço
                                </button>
                            @endif
                        </div>
                    </div>

                    @if ($editingAddress)
                        <div class="px-4 py-4 space-y-3"
                             x-reveal x-enter-next="$wire.saveAddress()"
                             x-data="{
                                 cepLoading: false,
                                 async fetchCep(val, field) {
                                     const digits = val.replace(/\D/g, '');
                                     if (digits.length !== 8) return;
                                     this.cepLoading = true;
                                     try {
                                         const res = await fetch('https://viacep.com.br/ws/' + digits + '/json/');
                                         const d = await res.json();
                                         if (!d.erro) {
                                             if (d.logradouro) $wire.set('editDeliveryAddress', d.logradouro);
                                             if (d.bairro)     $wire.set('editDeliveryNeighborhood', d.bairro);
                                             if (d.localidade) $wire.set('editDeliveryCity', d.localidade);
                                         }
                                         if (document.activeElement === field) this.$refs[!d.erro && d.logradouro ? 'number' : 'street']?.focus();
                                     } catch(e) {}
                                     this.cepLoading = false;
                                 }
                             }">
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <label class="text-xs font-medium text-neutral-600 dark:text-neutral-400">CEP</label>
                                    <div class="relative">
                                        <flux:input wire:model="editDeliveryCep" type="text" maxlength="9"
                                                    x-on:input.debounce.500ms="fetchCep($event.target.value, $event.target)" />
                                        <span x-show="cepLoading"
                                              class="absolute right-2 top-1/2 -translate-y-1/2 text-xs text-neutral-500 dark:text-neutral-400">
                                            Buscando...
                                        </span>
                                    </div>
                                </div>
                                <div>
                                    <label class="text-xs font-medium text-neutral-600 dark:text-neutral-400">Complemento</label>
                                    <flux:input wire:model="editDeliveryComplement" type="text" />
                                </div>
                            </div>
                            <div class="grid grid-cols-3 gap-3">
                                <div class="col-span-2">
                                    <label class="text-xs font-medium text-neutral-600 dark:text-neutral-400">Rua / Avenida <span class="text-red-500">*</span></label>
                                    <flux:input x-ref="street" wire:model="editDeliveryAddress" type="text" />
                                    @error('editDeliveryAddress') <p class="text-xs text-red-500 mt-0.5">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <label class="text-xs font-medium text-neutral-600 dark:text-neutral-400">Número</label>
                                    <flux:input x-ref="number" wire:model="editDeliveryNumber" type="text" />
                                </div>
                            </div>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <label class="text-xs font-medium text-neutral-600 dark:text-neutral-400">Bairro</label>
                                    <flux:input wire:model="editDeliveryNeighborhood" type="text" />
                                </div>
                                <div>
                                    <label class="text-xs font-medium text-neutral-600 dark:text-neutral-400">Cidade <span class="text-red-500">*</span></label>
                                    <flux:input wire:model="editDeliveryCity" type="text" />
                                    @error('editDeliveryCity') <p class="text-xs text-red-500 mt-0.5">{{ $message }}</p> @enderror
                                </div>
                            </div>
                            <div class="flex justify-end gap-3 pt-1">
                                <button wire:click="cancelEditAddress"
                                        class="text-sm text-neutral-500 hover:text-neutral-700 dark:text-neutral-400 dark:hover:text-neutral-200">
                                    Cancelar
                                </button>
                                <button wire:click="saveAddress"
                                        wire:loading.attr="disabled"
                                        class="px-4 py-2 text-sm font-medium bg-brand-500 hover:bg-brand-600 disabled:opacity-50 text-white rounded-lg transition-colors">
                                    <span wire:loading.remove wire:target="saveAddress">Salvar endereço</span>
                                    <span wire:loading wire:target="saveAddress">Salvando...</span>
                                </button>
                            </div>
                        </div>
                    @else
                        @once
                            <link href="https://api.mapbox.com/mapbox-gl-js/v3.3.0/mapbox-gl.css" rel="stylesheet">
                            <script src="https://api.mapbox.com/mapbox-gl-js/v3.3.0/mapbox-gl.js"></script>
                        @endonce

                        <div class="w-full h-52 relative">
                            <div id="customer-map-{{ $order->id }}"
                                 wire:ignore
                                 wire:key="customer-map-{{ $order->id }}-{{ md5($addrFull) }}"
                                 data-token="{{ $mapboxToken }}"
                                 data-address="{{ $addrFull }}"
                                 class="w-full h-full"></div>
                            <div id="customer-map-loader-{{ $order->id }}"
                                 class="absolute inset-0 flex items-center justify-center text-sm text-neutral-500 dark:text-neutral-400 bg-neutral-100 dark:bg-zinc-700 pointer-events-none">
                                Carregando mapa...
                            </div>
                        </div>

                        <div class="grid grid-cols-2 sm:flex gap-2 px-4 py-3 border-t dark:border-zinc-700">
                            <a href="{{ $googleMapsUrl }}" target="_blank"
                               class="sm:flex-1 flex items-center justify-center gap-1.5 text-xs font-medium bg-blue-50 text-blue-700 hover:bg-blue-100 dark:bg-blue-900/30 dark:text-blue-400 dark:hover:bg-blue-900/50 px-3 py-3 rounded-lg transition-colors">
                                <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5c-1.38 0-2.5-1.12-2.5-2.5s1.12-2.5 2.5-2.5 2.5 1.12 2.5 2.5-1.12 2.5-2.5 2.5z"/></svg>
                                Google Maps
                            </a>
                            <button onclick="navigator.clipboard.writeText({{ Js::from($addrFull) }})" style="cursor: pointer"
                                    class="sm:flex-1 flex items-center justify-center gap-1.5 text-xs font-medium bg-neutral-50 text-neutral-600 hover:bg-neutral-100 dark:bg-zinc-700 dark:text-neutral-300 dark:hover:bg-zinc-600 px-3 py-3 rounded-lg transition-colors">
                                <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                                Copiar
                            </button>
                            @if ($whatsappPhone)
                                <a href="{{ $whatsappUrl }}" target="_blank"
                                   class="sm:flex-1 flex items-center justify-center gap-1.5 text-xs font-medium bg-green-50 text-green-700 hover:bg-green-100 dark:bg-green-900/30 dark:text-green-400 dark:hover:bg-green-900/50 px-3 py-3 rounded-lg transition-colors">
                                    <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="currentColor"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 0 1-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 0 1-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 0 1 2.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0 0 12.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 0 0 5.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 0 0-3.48-8.413z"/></svg>
                                    Cliente
                                </a>
                            @endif
                            @if ($addrFull && $showMotoboyLink)
                                <a href="{{ $motoboyWhatsappUrl }}" target="_blank"
                                   class="sm:flex-1 flex items-center justify-center gap-1.5 text-xs font-medium bg-brand-50 text-brand-700 hover:bg-brand-100 dark:bg-brand-900/30 dark:text-brand-400 dark:hover:bg-brand-900/50 px-3 py-3 rounded-lg transition-colors">
                                    <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="currentColor"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 0 1-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 0 1-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 0 1 2.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0 0 12.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 0 0 5.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 0 0-3.48-8.413z"/></svg>
                                    Motoboy
                                </a>
                            @endif
                        </div>
                    @endif
                </div>

                @script
                <script>
                    const orderId = @js($order->id);
                    initCustomerMap(orderId);
                    window.addEventListener('deliveryAddressUpdated', () => initCustomerMap(orderId));
                    document.addEventListener('livewire:navigated', () => initCustomerMap(orderId));
                    Livewire.hook('commit', ({ succeed }) => {
                        succeed(() => initCustomerMap(orderId));
                    });
                </script>
                @endscript
            @else
                <x-admin.form-card padding="p-4">
                    <div class="flex items-center gap-3">
                        <span class="inline-flex items-center justify-center w-9 h-9 rounded-full bg-blue-100 dark:bg-blue-900/40 text-blue-600 dark:text-blue-400"><flux:icon.building-storefront class="size-5" aria-hidden="true" /></span>
                        <div>
                            <p class="font-semibold text-neutral-800 dark:text-neutral-100">Retirada no local</p>
                            <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ $order->branch->name }} — {{ $order->branch->displayAddress() }}</p>
                        </div>
                    </div>
                </x-admin.form-card>
            @endif

            {{-- Items --}}
            <div class="bg-white border rounded-xl shadow-sm overflow-hidden dark:bg-zinc-800 dark:border-zinc-700">
                <div class="flex items-center justify-between px-4 py-3 border-b dark:border-zinc-700">
                    <p class="font-semibold text-neutral-700 dark:text-neutral-200">
                        Itens do pedido
                        @if ($userStation === 'cozinha')
                            <span class="ml-1 text-xs px-1.5 py-0.5 rounded-full bg-orange-100 text-orange-700 dark:bg-orange-900/40 dark:text-orange-400">Cozinha</span>
                        @elseif ($userStation === 'bar')
                            <span class="ml-1 text-xs px-1.5 py-0.5 rounded-full bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-400">Bar</span>
                        @elseif ($userStation === 'entrega')
                            <span class="ml-1 text-xs px-1.5 py-0.5 rounded-full bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-400">Entrega</span>
                        @endif
                    </p>
                    <div class="flex items-center gap-3">
                        @if ($canUpdate && $order->isEditable() && !$editingItems && !$userStation)
                            <button wire:click="startEditItems"
                                    class="tap text-xs font-medium text-brand-600 hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300 transition-colors">
                                Editar itens
                            </button>
                        @endif
                    </div>
                </div>

                @if ($userStation)
                    <div class="divide-y dark:divide-zinc-700">
                        @forelse ($this->visibleItems as $item)
                            <div class="flex items-center justify-between px-4 py-3">
                                <div class="min-w-0">
                                    <p class="font-medium text-sm text-neutral-800 dark:text-neutral-100">{{ $item->quantity }}x {{ $item->product_name }}</p>
                                    @foreach (($item->options ?? []) as $group)
                                        @if (!empty($group['selections']))
                                            <p class="text-xs font-medium text-neutral-500 mt-0.5 dark:text-neutral-400">{{ $group['group_name'] ?? 'Opções' }}:</p>
                                            @foreach ($group['selections'] as $sel)
                                                <p class="text-xs text-neutral-500 leading-tight dark:text-neutral-400">{{ $sel['qty'] ?? 0 }}× {{ $sel['name'] ?? '-' }}</p>
                                            @endforeach
                                        @endif
                                    @endforeach
                                    @if ($item->notes)
                                        <p class="mt-1 text-xs font-semibold text-amber-700 dark:text-amber-400">Obs: {{ $item->notes }}</p>
                                    @endif
                                </div>
                            </div>
                        @empty
                            <div class="px-4 py-6 text-center text-sm text-neutral-500 dark:text-neutral-400">
                                Nenhum item desta estação neste pedido.
                            </div>
                        @endforelse
                    </div>
                @elseif ($editingItems)
                    <div class="divide-y dark:divide-zinc-700">
                        @foreach ($editableItems as $index => $item)
                            <div class="flex items-center gap-3 px-4 py-3">
                                <div class="flex-1 min-w-0">
                                    <p class="font-medium text-sm text-neutral-800 dark:text-neutral-100 truncate">{{ $item['product_name'] }}</p>
                                    @php $hasItemOptions = !empty($item['options'] ?? null); @endphp
                                    @if ($hasItemOptions)
                                        @foreach (($item['options'] ?? []) as $group)
                                            <p class="text-xs font-medium text-neutral-500 mt-0.5 dark:text-neutral-400">{{ $group['group_name'] ?? 'Opções' }}:</p>
                                            @foreach (($group['selections'] ?? []) as $sel)
                                                <p class="text-xs text-neutral-500 leading-tight dark:text-neutral-400">
                                                    {{ $sel['qty'] ?? 0 }}× {{ $sel['name'] ?? '-' }}@if ((float) ($sel['additional_price'] ?? 0) > 0) <span class="text-brand-600 dark:text-brand-400">(+R$ {{ number_format((float) ($sel['additional_price'] ?? 0), 2, ',', '.') }})</span>@endif
                                                </p>
                                            @endforeach
                                        @endforeach
                                    @else
                                        <p class="text-xs text-neutral-500 dark:text-neutral-400">R$ {{ number_format($item['unit_price'], 2, ',', '.') }} cada</p>
                                    @endif
                                </div>
                                <div class="flex items-center gap-2 shrink-0">
                                    <button wire:click="updateItemQuantity({{ $index }}, {{ $item['quantity'] - 1 }})"
                                            @if($item['quantity'] <= 1) disabled @endif
                                            class="w-7 h-7 flex items-center justify-center rounded-full border text-neutral-500 hover:bg-neutral-100 disabled:opacity-40 disabled:cursor-not-allowed dark:border-zinc-600 dark:hover:bg-zinc-700 dark:text-neutral-400 transition-colors">
                                        −
                                    </button>
                                    <span class="w-6 text-center text-sm font-semibold text-neutral-800 dark:text-neutral-100">{{ $item['quantity'] }}</span>
                                    <button wire:click="updateItemQuantity({{ $index }}, {{ $item['quantity'] + 1 }})"
                                            class="w-7 h-7 flex items-center justify-center rounded-full border text-neutral-500 hover:bg-neutral-100 dark:border-zinc-600 dark:hover:bg-zinc-700 dark:text-neutral-400 transition-colors">
                                        +
                                    </button>
                                </div>
                                <p class="w-20 text-right font-semibold text-sm text-neutral-800 dark:text-neutral-100">
                                    R$ {{ number_format($item['subtotal'], 2, ',', '.') }}
                                </p>
                                <button wire:click="openSwapItem({{ $index }})"
                                        class="text-xs font-medium text-blue-600 hover:text-blue-700 dark:text-blue-400 dark:hover:text-blue-300 transition-colors shrink-0">
                                    Trocar
                                </button>
                                <button wire:click="removeItem({{ $index }})"
                                        class="text-red-400 hover:text-red-600 dark:hover:text-red-400 transition-colors shrink-0">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                                    </svg>
                                </button>
                            </div>
                        @endforeach

                        <div class="px-4 py-3 space-y-2">
                            <div class="relative">
                                <flux:input wire:model.live.debounce.300ms="productSearch"
                                       type="text"
                                       placeholder="Buscar produto para adicionar..."
                                        />
                                @if (!empty($productResults))
                                    <div class="absolute z-20 w-full mt-1 bg-white dark:bg-zinc-800 border dark:border-zinc-600 rounded-lg shadow-lg divide-y dark:divide-zinc-700 max-h-52 overflow-y-auto">
                                        @foreach ($productResults as $result)
                                            <button wire:click="addProductToEdit({{ $result['id'] }})"
                                                    class="w-full flex items-center justify-between px-3 py-2 text-left hover:bg-neutral-50 dark:hover:bg-zinc-700 transition-colors">
                                                <span class="text-sm text-neutral-800 dark:text-neutral-100">{{ $result['name'] }}</span>
                                                <span class="text-xs text-neutral-500 dark:text-neutral-400 shrink-0 ml-3">R$ {{ number_format($result['price'], 2, ',', '.') }}</span>
                                            </button>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                            @error('editableItems') <p class="text-xs text-red-500">{{ $message }}</p> @enderror
                        </div>

                        @php
                            $editSubtotal = collect($editableItems)->sum('subtotal');
                            $editTotal = max(0, $editSubtotal + $order->delivery_fee - $order->discount);
                        @endphp
                        <div class="px-4 py-3 bg-neutral-50 dark:bg-zinc-700/50 space-y-1.5">
                            <div class="flex items-center justify-between text-sm text-neutral-500 dark:text-neutral-400">
                                <span>Subtotal</span>
                                <span>R$ {{ number_format($editSubtotal, 2, ',', '.') }}</span>
                            </div>
                            @if ($order->delivery_fee > 0)
                                <div class="flex items-center justify-between text-sm text-neutral-500 dark:text-neutral-400">
                                    <span>Frete</span>
                                    <span>R$ {{ number_format($order->delivery_fee, 2, ',', '.') }}</span>
                                </div>
                            @endif
                            @if ($order->service_fee > 0)
                                <div class="flex items-center justify-between text-sm text-neutral-500 dark:text-neutral-400">
                                    <span>{{ $order->serviceFeeLabel() }}</span>
                                    <span>R$ {{ number_format($order->service_fee, 2, ',', '.') }}</span>
                                </div>
                            @endif
                            @if ($order->couvert_fee > 0)
                                <div class="flex items-center justify-between text-sm text-neutral-500 dark:text-neutral-400">
                                    <span>Couvert artístico</span>
                                    <span>R$ {{ number_format($order->couvert_fee, 2, ',', '.') }}</span>
                                </div>
                            @endif
                            @if ($order->discount > 0)
                                <div class="flex items-center justify-between text-sm text-green-700 dark:text-green-400">
                                    <span>Desconto</span>
                                    <span>− R$ {{ number_format($order->discount, 2, ',', '.') }}</span>
                                </div>
                            @endif
                            @if ($order->manual_discount > 0)
                                <div class="flex items-center justify-between text-sm text-green-700 dark:text-green-400">
                                    <span>{{ $order->isMarketplaceOrder() ? 'Cupom/desconto '.$order->marketplaceDetails()->channelLabel() : 'Desconto manual' }}</span>
                                    <span>− R$ {{ number_format($order->manual_discount, 2, ',', '.') }}</span>
                                </div>
                            @endif
                            <div class="flex items-center justify-between pt-1 border-t dark:border-zinc-600">
                                <p class="font-bold text-neutral-700 dark:text-neutral-200">Total</p>
                                <p class="font-bold text-lg text-brand-600 dark:text-brand-400">R$ {{ number_format($editTotal, 2, ',', '.') }}</p>
                            </div>
                        </div>

                        <div class="flex justify-end gap-3 px-4 py-3 border-t dark:border-zinc-700">
                            <button wire:click="cancelEditItems"
                                    class="text-sm text-neutral-500 hover:text-neutral-700 dark:text-neutral-400 dark:hover:text-neutral-200">
                                Cancelar
                            </button>
                            <button wire:click="saveItems"
                                    wire:loading.attr="disabled"
                                    class="px-4 py-2 text-sm font-medium bg-brand-500 hover:bg-brand-600 disabled:opacity-50 text-white rounded-lg transition-colors">
                                <span wire:loading.remove wire:target="saveItems">Salvar itens</span>
                                <span wire:loading wire:target="saveItems">Salvando...</span>
                            </button>
                        </div>
                    </div>
                @else
                    <div class="divide-y dark:divide-zinc-700">
                        @foreach ($order->items as $item)
                            <div class="flex items-center justify-between px-4 py-3">
                                <div class="min-w-0">
                                    @php $hasItemOptions = !empty($item->options); @endphp
                                    <p class="font-medium text-sm text-neutral-800 dark:text-neutral-100">{{ $hasItemOptions ? $item->quantity.'x ' : '' }}{{ $item->product_name }}</p>
                                    @if ($hasItemOptions)
                                        @foreach (($item->options ?? []) as $group)
                                            <p class="text-xs font-medium text-neutral-500 mt-0.5 dark:text-neutral-400">{{ $group['group_name'] ?? 'Opções' }}:</p>
                                            @foreach (($group['selections'] ?? []) as $sel)
                                                <p class="text-xs text-neutral-500 leading-tight dark:text-neutral-400">
                                                    {{ $sel['qty'] ?? 0 }}× {{ $sel['name'] ?? '-' }}@if ((float) ($sel['additional_price'] ?? 0) > 0) <span class="text-brand-600 dark:text-brand-400">(+R$ {{ number_format((float) ($sel['additional_price'] ?? 0), 2, ',', '.') }})</span>@endif
                                                </p>
                                            @endforeach
                                        @endforeach
                                    @else
                                        <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ $item->quantity }}x R$ {{ number_format($item->unit_price, 2, ',', '.') }}</p>
                                    @endif
                                    @if ($item->notes)
                                        <p class="mt-1 text-xs font-semibold text-amber-700 dark:text-amber-400">Obs: {{ $item->notes }}</p>
                                    @endif
                                </div>
                                <p class="font-semibold text-sm text-neutral-800 dark:text-neutral-100">
                                    R$ {{ number_format($item->subtotal, 2, ',', '.') }}
                                </p>
                            </div>
                        @endforeach
                        <div class="px-4 py-3 bg-neutral-50 dark:bg-zinc-700/50 space-y-1.5">
                            <div class="flex items-center justify-between text-sm text-neutral-500 dark:text-neutral-400">
                                <span>Subtotal</span>
                                <span>R$ {{ number_format($order->subtotal, 2, ',', '.') }}</span>
                            </div>
                            @if ($order->delivery_fee > 0)
                                <div class="flex items-center justify-between text-sm text-neutral-500 dark:text-neutral-400">
                                    <span>Frete</span>
                                    <span>R$ {{ number_format($order->delivery_fee, 2, ',', '.') }}</span>
                                </div>
                            @elseif ($order->order_type === 'delivery')
                                <div class="flex items-center justify-between text-sm text-neutral-500 dark:text-neutral-400">
                                    <span>Frete</span>
                                    <span class="text-green-600 dark:text-green-400">Grátis</span>
                                </div>
                            @endif
                            @if ($order->service_fee > 0)
                                <div class="flex items-center justify-between text-sm text-neutral-500 dark:text-neutral-400">
                                    <span>{{ $order->serviceFeeLabel() }}</span>
                                    <span>R$ {{ number_format($order->service_fee, 2, ',', '.') }}</span>
                                </div>
                            @endif
                            @if ($order->couvert_fee > 0)
                                <div class="flex items-center justify-between text-sm text-neutral-500 dark:text-neutral-400">
                                    <span>Couvert artístico</span>
                                    <span>R$ {{ number_format($order->couvert_fee, 2, ',', '.') }}</span>
                                </div>
                            @endif
                            @if ($order->discount > 0)
                                <div class="flex items-center justify-between text-sm text-green-700 dark:text-green-400">
                                    <span>Desconto</span>
                                    <span>− R$ {{ number_format($order->discount, 2, ',', '.') }}</span>
                                </div>
                            @endif
                            @if ($order->manual_discount > 0)
                                <div class="flex items-center justify-between text-sm text-green-700 dark:text-green-400">
                                    <span>{{ $order->isMarketplaceOrder() ? 'Cupom/desconto '.$order->marketplaceDetails()->channelLabel() : 'Desconto manual' }}</span>
                                    <span>− R$ {{ number_format($order->manual_discount, 2, ',', '.') }}</span>
                                </div>
                            @endif
                            <div class="flex items-center justify-between pt-1 border-t dark:border-zinc-600">
                                <p class="font-bold text-neutral-700 dark:text-neutral-200">Total</p>
                                <p class="font-bold text-lg text-brand-600 dark:text-brand-400">R$ {{ number_format($order->total, 2, ',', '.') }}</p>
                            </div>
                            {{-- Keeta: o cliente paga taxas à Keeta além do pedido; ficam fora do total da loja, mas a conta fecha aqui. --}}
                            @if (($keetaTotals = $order->keetaDetails()) && $keetaTotals->marketplaceFeeTotal() > 0)
                                <div data-testid="keeta-totals-fees" class="space-y-1 pt-1 text-xs text-neutral-500 dark:text-neutral-400">
                                    @forelse ($keetaTotals->marketplaceFeeLines() as $fee)
                                        <div class="flex items-center justify-between">
                                            <span>{{ $fee['label'] }} (paga à Keeta)</span>
                                            <span>R$ {{ number_format($fee['value'], 2, ',', '.') }}</span>
                                        </div>
                                    @empty
                                        <div class="flex items-center justify-between">
                                            <span>Taxas da Keeta (pagas pelo cliente à Keeta)</span>
                                            <span>R$ {{ number_format($keetaTotals->marketplaceFeeTotal(), 2, ',', '.') }}</span>
                                        </div>
                                    @endforelse
                                    @if ($keetaTotals->customerPaidTotal() > 0)
                                        <div class="flex items-center justify-between font-semibold text-neutral-600 dark:text-neutral-300">
                                            <span>Cliente pagou na Keeta</span>
                                            <span>R$ {{ number_format($keetaTotals->customerPaidTotal(), 2, ',', '.') }}</span>
                                        </div>
                                    @endif
                                </div>
                            @endif
                        </div>
                    </div>
                @endif
            </div>

            {{-- Swap item modal --}}
            @if ($swappingItem)
                <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 py-4">
                    <div class="bg-white dark:bg-zinc-800 border dark:border-zinc-700 rounded-2xl shadow-xl w-full max-w-2xl mx-4 max-h-full overflow-y-auto">
                        <div class="flex items-center justify-between px-5 py-4 border-b dark:border-zinc-700">
                            <div>
                                <p class="font-semibold text-neutral-800 dark:text-neutral-100">Trocar item/opções</p>
                                <p class="text-xs text-neutral-500 dark:text-neutral-400">Permitido somente se o valor unitário continuar igual.</p>
                            </div>
                            <button wire:click="cancelSwapItem"
                                    class="text-neutral-400 hover:text-neutral-700 dark:hover:text-neutral-200 transition-colors text-xl leading-none">✕</button>
                        </div>

                        <div class="p-5 space-y-4">
                            @if ($swapError)
                                <div class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg text-sm dark:bg-red-900/30 dark:border-red-700 dark:text-red-400">
                                    {{ $swapError }}
                                </div>
                            @endif

                            @php
                                $currentUnit = $swapItemIndex !== null ? (float) ($editableItems[$swapItemIndex]['unit_price'] ?? 0) : 0;
                                $candidateUnit = (float) $swapCalculatedUnitPrice;
                                $samePrice = abs($currentUnit - $candidateUnit) <= 0.009;
                            @endphp
                            <div class="grid grid-cols-2 gap-3">
                                <div class="bg-neutral-50 dark:bg-zinc-700/50 border dark:border-zinc-600 rounded-xl p-3">
                                    <p class="text-xs text-neutral-500 dark:text-neutral-400">Valor unitário atual</p>
                                    <p class="font-mono font-bold text-neutral-800 dark:text-neutral-100">R$ {{ number_format($currentUnit, 2, ',', '.') }}</p>
                                </div>
                                <div class="bg-neutral-50 dark:bg-zinc-700/50 border dark:border-zinc-600 rounded-xl p-3">
                                    <p class="text-xs text-neutral-500 dark:text-neutral-400">Valor unitário novo</p>
                                    <p class="font-mono font-bold {{ $samePrice ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400' }}">R$ {{ number_format($candidateUnit, 2, ',', '.') }}</p>
                                </div>
                            </div>

                            @if ($swapItemIndex !== null)
                                @php $maxSwapQty = (int) ($editableItems[$swapItemIndex]['quantity'] ?? 1); @endphp
                                <div class="flex items-center justify-between gap-3 bg-neutral-50 dark:bg-zinc-700/50 border dark:border-zinc-600 rounded-xl p-3">
                                    <div>
                                        <p class="text-xs text-neutral-500 dark:text-neutral-400">Quantidade a trocar</p>
                                        <p class="text-sm text-neutral-700 dark:text-neutral-200">Máx: {{ $maxSwapQty }}</p>
                                    </div>
                                    <div class="flex items-center gap-2 shrink-0">
                                        <button wire:click="updateSwapQuantity({{ max(1, $swapQuantity - 1) }})"
                                                @if ($swapQuantity <= 1) disabled @endif
                                                class="w-8 h-8 flex items-center justify-center rounded-full border text-neutral-500 hover:bg-neutral-100 disabled:opacity-40 disabled:cursor-not-allowed dark:border-zinc-600 dark:hover:bg-zinc-700 dark:text-neutral-400 transition-colors">
                                            −
                                        </button>
                                        <span class="w-10 text-center text-sm font-semibold text-neutral-800 dark:text-neutral-100">{{ $swapQuantity }}</span>
                                        <button wire:click="updateSwapQuantity({{ min($maxSwapQty, $swapQuantity + 1) }})"
                                                @if ($swapQuantity >= $maxSwapQty) disabled @endif
                                                class="w-8 h-8 flex items-center justify-center rounded-full border text-neutral-500 hover:bg-neutral-100 disabled:opacity-40 disabled:cursor-not-allowed dark:border-zinc-600 dark:hover:bg-zinc-700 dark:text-neutral-400 transition-colors">
                                            +
                                        </button>
                                    </div>
                                </div>
                            @endif

                            <div class="space-y-2">
                                <label class="text-xs font-semibold text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">Buscar produto</label>
                                <div class="relative" x-data @click.outside="$wire.closeSwapProductResults()">
                                    <input wire:model.live.debounce.300ms="swapProductSearch"
                                           wire:keydown.escape="$set('swapProductSearch',''); $wire.closeSwapProductResults()"
                                           type="text"
                                           placeholder="Digite para buscar..."
                                           class="w-full text-sm border rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-400 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-100 dark:placeholder-neutral-400" />
                                    @if (!empty($swapProductResults))
                                        <div class="absolute z-20 w-full mt-1 bg-white dark:bg-zinc-800 border dark:border-zinc-600 rounded-lg shadow-lg divide-y dark:divide-zinc-700 max-h-56 overflow-y-auto">
                                            @foreach ($swapProductResults as $result)
                                                <button wire:click="selectSwapProduct({{ $result['id'] }})"
                                                        class="w-full flex items-center justify-between px-3 py-2 text-left hover:bg-neutral-50 dark:hover:bg-zinc-700 transition-colors">
                                                    <span class="text-sm text-neutral-800 dark:text-neutral-100">{{ $result['name'] }}</span>
                                                    <span class="text-xs text-neutral-500 dark:text-neutral-400 shrink-0 ml-3">Base R$ {{ number_format($result['base_price'], 2, ',', '.') }}</span>
                                                </button>
                                            @endforeach
                                        </div>
                                    @endif
                                </div>
                            </div>

                            @if ($swapProductId)
                                <div class="space-y-3">
                                    <p class="text-xs font-semibold text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">Opções</p>

                                    @if (empty($swapGroups))
                                        <p class="text-sm text-neutral-500 dark:text-neutral-400">Este produto não possui opções.</p>
                                    @else
                                        <div class="space-y-3">
                                            @foreach ($swapGroups as $group)
                                                @php
                                                    $gid = (int) $group['id'];
                                                    $groupTotal = collect($swapSelections[$gid] ?? [])->sum();
                                                    $groupLimit = (int) ($group['total_qty'] ?? 0);
                                                    $isFixed = (bool) ($group['fixed'] ?? false);
                                                    $overLimit = ! $isFixed && $groupLimit > 0 && $groupTotal > $groupLimit;
                                                @endphp
                                                <div class="border dark:border-zinc-700 rounded-xl p-3">
                                                    <div class="flex items-center justify-between">
                                                        <p class="font-medium text-sm text-neutral-800 dark:text-neutral-100">{{ $group['name'] }}</p>
                                                        <p class="text-xs {{ $overLimit ? 'text-red-600 dark:text-red-400' : 'text-neutral-500 dark:text-neutral-400' }}">
                                                            {{ $isFixed ? 'Fixo' : 'Selecionado '.$groupTotal.' / '.$groupLimit }}
                                                        </p>
                                                    </div>

                                                    <div class="mt-2 space-y-2">
                                                        @foreach (($group['options'] ?? []) as $opt)
                                                            @php
                                                                $oid = (int) $opt['id'];
                                                                $qty = (int) ($swapSelections[$gid][$oid] ?? 0);
                                                                $paused = (bool) ($opt['paused'] ?? false);
                                                            @endphp
                                                            <div class="flex items-center justify-between gap-3">
                                                                <div class="min-w-0">
                                                                    <p class="text-sm text-neutral-800 dark:text-neutral-100 truncate">{{ $opt['name'] }}</p>
                                                                    @if ((float) ($opt['additional_price'] ?? 0) > 0)
                                                                        <p class="text-xs text-neutral-500 dark:text-neutral-400">+R$ {{ number_format((float) ($opt['additional_price'] ?? 0), 2, ',', '.') }}</p>
                                                                    @endif
                                                                    @if ($paused)
                                                                        <p class="text-[11px] text-brand-600 dark:text-brand-400">Em pausa</p>
                                                                    @endif
                                                                </div>
                                                                <div class="flex items-center gap-2 shrink-0">
                                                                    <button wire:click="updateSwapSelection({{ $gid }}, {{ $oid }}, {{ max(0, $qty - 1) }})"
                                                                            @if ($paused) disabled @endif
                                                                            class="w-7 h-7 flex items-center justify-center rounded-full border text-neutral-500 hover:bg-neutral-100 disabled:opacity-40 disabled:cursor-not-allowed dark:border-zinc-600 dark:hover:bg-zinc-700 dark:text-neutral-400 transition-colors">
                                                                        −
                                                                    </button>
                                                                    <span class="w-6 text-center text-sm font-semibold text-neutral-800 dark:text-neutral-100">{{ $qty }}</span>
                                                                    <button wire:click="updateSwapSelection({{ $gid }}, {{ $oid }}, {{ $qty + 1 }})"
                                                                            @if ($paused) disabled @endif
                                                                            class="w-7 h-7 flex items-center justify-center rounded-full border text-neutral-500 hover:bg-neutral-100 disabled:opacity-40 disabled:cursor-not-allowed dark:border-zinc-600 dark:hover:bg-zinc-700 dark:text-neutral-400 transition-colors">
                                                                        +
                                                                    </button>
                                                                </div>
                                                            </div>
                                                        @endforeach
                                                    </div>
                                                </div>
                                            @endforeach
                                        </div>
                                    @endif
                                </div>
                            @endif
                        </div>

                        <div class="flex items-center justify-end gap-3 px-5 py-4 border-t dark:border-zinc-700 bg-neutral-50 dark:bg-zinc-900/20">
                            <button wire:click="cancelSwapItem"
                                    class="text-sm text-neutral-500 hover:text-neutral-700 dark:text-neutral-400 dark:hover:text-neutral-200">
                                Cancelar
                            </button>
                            <button wire:click="applySwapItem"
                                    @if (! $samePrice) disabled @endif
                                    class="px-4 py-2 text-sm font-medium bg-brand-500 hover:bg-brand-600 disabled:opacity-50 disabled:cursor-not-allowed text-white rounded-lg transition-colors">
                                Aplicar troca
                            </button>
                        </div>
                    </div>
                </div>
            @endif

            @if ($order->notes)
                <div class="bg-amber-50 border border-amber-200 rounded-xl p-4 dark:bg-amber-900/20 dark:border-amber-700">
                    <p class="text-xs font-semibold text-amber-700 mb-1 dark:text-amber-400">{{ $order->isMarketplaceOrder() ? 'Observações do pedido' : 'Observações do cliente' }}</p>
                    <p class="text-sm text-amber-800 dark:text-amber-300">{{ $order->notes }}</p>
                </div>
            @endif
        </div>

        {{-- Right Column --}}
        <div class="space-y-4">

            {{-- Status --}}
            @if ($order->channel === 'ifood')
            <x-admin.form-card padding="p-4">
                @include('livewire.admin.orders.partials.ifood-actions')
            </x-admin.form-card>
            @elseif ($order->channel === '99food')
            <x-admin.form-card padding="p-4">
                @include('livewire.admin.orders.partials.food99-actions')
            </x-admin.form-card>
            @elseif ($order->channel === 'keeta')
            <x-admin.form-card padding="p-4">
                @include('livewire.admin.orders.partials.keeta-actions')
            </x-admin.form-card>
            @else
            <x-admin.form-card padding="p-4 space-y-3">
                <div class="flex items-center justify-between">
                    <p class="font-semibold text-neutral-700 dark:text-neutral-200">Atualizar status</p>
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">
                        Atual: <span class="font-semibold text-neutral-700 dark:text-neutral-300">{{ $order->status_label }}</span>
                    </p>
                </div>
                @if ($order->requiresChatAcceptance())
                    <p class="text-sm text-neutral-600 dark:text-neutral-300">
                        {{ $order->awaitingChatAcceptance() ? 'Aceite o pedido para liberar o preparo.' : 'Aguardando pagamento online para liberar o aceite.' }}
                    </p>
                    @if ($canUpdate && ! $userStation && ! $order->awaitingAcceptance())
                        <button wire:click="openCancelModal" class="tap text-sm font-medium text-red-600 hover:text-red-700 dark:text-red-400">Recusar pedido</button>
                    @endif
                @else
                <div class="flex flex-wrap gap-2">
                    @foreach ($this->visibleStatusMap as $status => $meta)
                        {{-- Voltar etapa reabre a fila e avisa o cliente de novo: pede confirmação.
                             "Pago" em pedido a receber é recebimento, não retrocesso. --}}
                        @php
                            $stepBack = $status !== 'cancelled' && $order->isStepBackTo($status)
                                && ! ($status === 'paid' && $order->needsPdvPaymentConfirmation());
                        @endphp
                        <button wire:key="status-{{ $status }}-{{ $order->status }}" wire:click="updateStatus('{{ $status }}')"
                            @if ($stepBack)
                                wire:confirm="Este pedido já passou dessa etapa. Voltar para &quot;{{ $meta['label'] }}&quot;? Ele volta para a fila e o cliente pode ser avisado de novo."
                                data-confirm-title="Voltar para &quot;{{ $meta['label'] }}&quot;?"
                                data-confirm-action="Voltar etapa"
                                data-confirm-variant="warning"
                            @endif
                            class="px-4 py-2 rounded-lg text-sm font-medium transition-colors {{ $order->status === $status ? $meta['active'] : $meta['inactive'] }}">
                            {{ $meta['label'] }}
                        </button>
                    @endforeach
                </div>
                @endif
            </x-admin.form-card>
            @endif

            {{-- Payment --}}
            @if (! $userStation)
            <x-admin.form-card padding="p-4">
                <p class="font-semibold text-neutral-700 mb-2 dark:text-neutral-200">Pagamento</p>
                <div class="grid grid-cols-2 gap-2 text-sm">
                    <div class="text-neutral-500 dark:text-neutral-400">Método</div>
                    <div class="font-semibold text-neutral-800 dark:text-neutral-100">
                        @if ($order->payment_on_delivery) {{ $order->paymentOnDeliveryLabel() }}
                        @elseif ($order->payment_method === 'pix') PIX
                        @elseif ($order->payment_method === 'card') Cartão de Crédito
                        @elseif ($order->payment_method === 'credit_card') Cartão
                        @elseif ($order->payment_method === 'cash') Dinheiro
                        @elseif ($order->payment_method === 'split') Dividido
                        @elseif ($order->payment_method === 'ifood') iFood
                        @elseif ($order->payment_method === '99food') 99Food
                        @elseif ($order->payment_method === 'keeta') Keeta
                        @else {{ $order->payment_method }}
                        @endif
                    </div>
                    @if ($order->payments->count() === 1)
                        @php $singlePayment = $order->payments->first(); @endphp
                        <div class="text-neutral-500 dark:text-neutral-400">Status</div>
                        <div>
                            <span class="px-2 py-0.5 rounded-full text-xs
                                {{ $singlePayment->status == 'paid' ? 'bg-green-100 text-green-700 dark:bg-green-900/50 dark:text-green-400' : 'bg-yellow-100 text-yellow-700 dark:bg-yellow-900/50 dark:text-yellow-400' }}">
                                {{ $singlePayment->status == 'paid' ? 'Pago' : ($singlePayment->status == 'pending' ? 'Pendente' : ucfirst($singlePayment->status)) }}
                            </span>
                        </div>
                        @if ($singlePayment->paid_at)
                            <div class="text-neutral-500 dark:text-neutral-400">Pago em</div>
                            <div class="text-neutral-700 dark:text-neutral-300">{{ $singlePayment->paid_at->format('d/m/Y H:i') }}</div>
                        @endif
                        <div class="text-neutral-500 dark:text-neutral-400">Valor</div>
                        <div class="font-bold text-neutral-800 dark:text-neutral-100">R$ {{ number_format($singlePayment->amount, 2, ',', '.') }}</div>
                        @if ($cardSummary = $singlePayment->cardSummary())
                            <div class="text-neutral-500 dark:text-neutral-400">Cartão</div>
                            <div class="text-neutral-700 dark:text-neutral-300">{{ $cardSummary }}</div>
                        @endif
                    @endif
                </div>

                @if ($order->payments->count() > 1)
                    <div class="mt-3 space-y-1.5">
                        @foreach ($order->payments as $partPayment)
                            <div class="flex items-center justify-between text-sm border rounded-lg px-3 py-1.5 dark:border-zinc-700">
                                <span class="text-neutral-600 dark:text-neutral-300">
                                    @if ($partPayment->payment_gateway === 'cash') Dinheiro
                                    @elseif ($partPayment->payment_gateway === 'card_machine') Cartão
                                    @elseif ($partPayment->payment_gateway === 'connecttef') Maquininha integrada
                                    @elseif ($partPayment->payment_gateway === 'pix_manual') PIX
                                    @elseif (\App\Enums\OrderChannel::isMarketplaceValue($partPayment->payment_gateway)) {{ \App\Enums\OrderChannel::from($partPayment->payment_gateway)->label() }} {{ $partPayment->status === 'paid' ? '(online)' : '(na entrega)' }}
                                    @else {{ $partPayment->payment_gateway }}
                                    @endif
                                    @if ($partCard = $partPayment->cardSummary())
                                        <span class="block text-xs text-neutral-500 dark:text-neutral-400">{{ $partCard }}</span>
                                    @endif
                                </span>
                                <span class="flex items-center gap-2">
                                    <span class="px-2 py-0.5 rounded-full text-xs
                                        {{ $partPayment->status == 'paid' ? 'bg-green-100 text-green-700 dark:bg-green-900/50 dark:text-green-400' : 'bg-yellow-100 text-yellow-700 dark:bg-yellow-900/50 dark:text-yellow-400' }}">
                                        {{ match ($partPayment->status) { 'paid' => 'Pago', 'pending' => 'Pendente', 'failed' => 'Não aprovado', 'refunded' => 'Estornado', default => ucfirst($partPayment->status) } }}
                                    </span>
                                    <span class="font-bold text-neutral-800 dark:text-neutral-100">R$ {{ number_format($partPayment->amount, 2, ',', '.') }}</span>
                                </span>
                            </div>
                        @endforeach
                    </div>
                @endif

                @if ($order->needsPdvPaymentConfirmation())
                    <div class="mt-3 bg-yellow-50 border border-yellow-200 rounded-xl p-3 dark:bg-yellow-900/20 dark:border-yellow-700">
                        <p class="text-xs text-yellow-700 dark:text-yellow-400 mb-2">{{ $order->payment_on_delivery ? 'A receber: '.$order->paymentOnDeliveryLabel().'.' : 'A receber na entrega.' }}</p>
                        <button wire:click="openConfirmPaymentModal"
                                class="w-full text-sm bg-green-100 text-green-700 hover:bg-green-200 dark:bg-green-900/30 dark:text-green-400 dark:hover:bg-green-900/50 px-4 py-2 rounded-lg transition-colors">
                            Confirmar pagamento
                        </button>
                    </div>
                @endif
                @php
                    $pendingTerminalRefunds = $order->refunds()->where('gateway', 'connecttef')->whereIn('status', ['requested', 'in_progress'])->get();
                    [$overdueRefunds, $waitingRefunds] = $pendingTerminalRefunds->partition(fn ($refund) => $refund->terminalReturnOverdue());
                @endphp
                @foreach ($waitingRefunds as $waitingRefund)
                    @php
                        $waited = max(0, (int) $waitingRefund->requested_at?->diffInSeconds(now()));
                        $limit = max(1, (int) config('connecttef.refund_stale_after_minutes', 7));
                    @endphp
                    <div class="mt-3 bg-blue-50 border border-blue-200 rounded-xl p-3 dark:bg-blue-900/20 dark:border-blue-700" role="status" wire:key="terminal-refund-waiting-{{ $waitingRefund->id }}" wire:poll.5s>
                        <p class="flex items-center gap-2 text-sm font-semibold text-blue-800 dark:text-blue-300">
                            <flux:icon.loading class="size-4" />
                            Estorno aguardando a maquininha · R$ {{ number_format($waitingRefund->amount, 2, ',', '.') }} · {{ intdiv($waited, 60) }}min {{ str_pad((string) ($waited % 60), 2, '0', STR_PAD_LEFT) }}s
                        </p>
                        <p class="mt-1 text-xs text-blue-700 dark:text-blue-400">
                            {{ $waitingRefund->external_status === \App\Models\PaymentRefund::TERMINAL_RECEIVED ? 'A maquininha recebeu o estorno.' : 'Estorno enviado.' }}
                            Olhe a tela dela e conclua (senha e comprovante). O retorno pode levar alguns minutos; o pedido só muda quando ela confirmar.
                            Se a máquina travar, reinicie, estorne pelo menu dela e confirme abaixo. Sem retorno em {{ $limit }} minutos, você também pode marcar como não devolvido. Não repita o estorno.
                        </p>
                        @if ($canUpdate && ! $userStation && ! $order->isMarketplaceOrder())
                            <button type="button" wire:click="resolveTerminalRefund({{ $waitingRefund->id }}, true)"
                                    wire:confirm="Você conferiu na maquininha que o valor FOI devolvido ao cliente? O pedido passa para estornado."
                                    data-confirm-title="Confirmar valor devolvido?"
                                    data-confirm-action="Confirmar estorno"
                                    data-confirm-variant="primary"
                                    wire:loading.attr="disabled"
                                    class="mt-3 w-full text-sm bg-white text-blue-800 border border-blue-200 hover:bg-blue-100 dark:bg-blue-900/30 dark:text-blue-300 dark:border-blue-700 px-4 py-2 rounded-lg transition-colors">
                                Já estornei na máquina
                            </button>
                        @endif
                    </div>
                @endforeach
                @php
                    // Só o estorno mais recente de cada cobrança que continua paga: é o que pede ação.
                    $unconfirmedRefunds = $order->refunds()->where('gateway', 'connecttef')->orderBy('id')->get()
                        ->keyBy('payment_id')
                        ->filter(fn ($refund) => in_array($refund->status, ['failed', 'canceled'], true)
                            && $order->payments->contains(fn ($payment) => $payment->id === $refund->payment_id && $payment->status === 'paid'));
                @endphp
                @foreach ($unconfirmedRefunds as $unconfirmedRefund)
                    <div class="mt-3 bg-red-50 border border-red-200 rounded-xl p-3 dark:bg-red-900/20 dark:border-red-700" role="alert" wire:key="terminal-refund-failed-{{ $unconfirmedRefund->id }}">
                        <p class="text-sm font-semibold text-red-800 dark:text-red-300">Estorno de R$ {{ number_format($unconfirmedRefund->amount, 2, ',', '.') }} não confirmado</p>
                        @if ($unconfirmedRefund->failure_message)
                            <p class="mt-1 text-xs text-red-700 dark:text-red-400">{{ $unconfirmedRefund->failure_message }}</p>
                        @endif
                        <p class="mt-1 text-xs text-red-700 dark:text-red-400">
                            Confira na maquininha (comprovante de estorno ou histórico de vendas) antes de qualquer coisa. Se o valor já saiu, use Iniciar Reembolso › offline (não aciona a máquina). Se não saiu, tente de novo na maquininha.
                        </p>
                    </div>
                @endforeach
                @foreach ($overdueRefunds as $overdueRefund)
                    <div class="mt-3 bg-yellow-50 border border-yellow-200 rounded-xl p-3 dark:bg-yellow-900/20 dark:border-yellow-700" role="alert" wire:key="terminal-refund-overdue-{{ $overdueRefund->id }}">
                        <p class="text-sm font-semibold text-yellow-800 dark:text-yellow-300">Sem retorno da maquininha no estorno de R$ {{ number_format($overdueRefund->amount, 2, ',', '.') }}</p>
                        <p class="mt-1 text-xs text-yellow-700 dark:text-yellow-400">Confira na maquininha (comprovante de estorno ou histórico de vendas) se o valor foi devolvido antes de marcar o resultado.</p>
                        @if ($canUpdate && ! $userStation && ! $order->isMarketplaceOrder())
                            <div class="mt-3 flex flex-col gap-2">
                                <button type="button" wire:click="resolveTerminalRefund({{ $overdueRefund->id }}, true)"
                                        wire:confirm="Você conferiu que o valor FOI devolvido ao cliente? O pedido passa para estornado."
                                        data-confirm-title="Confirmar valor devolvido?"
                                        data-confirm-action="Confirmar estorno"
                                        data-confirm-variant="primary"
                                        wire:loading.attr="disabled"
                                        class="w-full text-sm bg-green-100 text-green-700 hover:bg-green-200 dark:bg-green-900/30 dark:text-green-400 dark:hover:bg-green-900/50 px-4 py-2 rounded-lg transition-colors">
                                    O valor foi devolvido
                                </button>
                                <button type="button" wire:click="resolveTerminalRefund({{ $overdueRefund->id }}, false)"
                                        wire:confirm="Você conferiu que o valor NÃO foi devolvido? Cancele a operação na máquina antes de tentar de novo: se o primeiro estorno ainda sair, o cliente recebe em dobro."
                                        data-confirm-title="Confirmar que não foi devolvido?"
                                        data-confirm-action="Confirmar"
                                        data-confirm-variant="danger"
                                        wire:loading.attr="disabled"
                                        class="w-full text-sm bg-red-100 text-red-700 hover:bg-red-200 dark:bg-red-900/30 dark:text-red-400 dark:hover:bg-red-900/50 px-4 py-2 rounded-lg transition-colors">
                                    Não foi devolvido
                                </button>
                                <button type="button" wire:click="$refresh" class="inline-flex min-h-8 items-center text-xs font-medium text-neutral-600 hover:text-brand-600 hover:underline dark:text-neutral-400 max-sm:min-h-11">
                                    Verificar de novo
                                </button>
                            </div>
                        @endif
                    </div>
                @endforeach
                @if ($pendingTerminalRefunds->isEmpty() && $order->payments->where('status', 'paid')->isNotEmpty() && ! $order->isMarketplaceOrder())
                    <button wire:click="openManualRefundModal"
                            class="mt-3 w-full text-sm bg-red-100 text-red-700 hover:bg-red-200 dark:bg-red-900/30 dark:text-red-400 dark:hover:bg-red-900/50 px-4 py-2 rounded-lg transition-colors">
                        Iniciar Reembolso
                    </button>
                @endif
            </x-admin.form-card>
            @endif

            {{-- Refund Timeline --}}
            @php $refunds = ! $userStation ? $order->refunds()->latest()->get() : collect(); @endphp
            @if ($refunds->isNotEmpty())
                <x-admin.form-card padding="p-4">
                    <p class="font-semibold text-neutral-700 mb-3 dark:text-neutral-200">Histórico de Estornos</p>
                    <div class="space-y-3">
                        @foreach ($refunds as $refund)
                            @php
                                $statusColor = match($refund->status) {
                                    'succeeded' => 'bg-green-100 text-green-700 dark:bg-green-900/50 dark:text-green-400',
                                    'failed' => 'bg-red-100 text-red-700 dark:bg-red-900/50 dark:text-red-400',
                                    'in_progress' => 'bg-blue-100 text-blue-700 dark:bg-blue-900/50 dark:text-blue-400',
                                    default => 'bg-yellow-100 text-yellow-700 dark:bg-yellow-900/50 dark:text-yellow-400',
                                };
                            @endphp
                            <div class="border rounded-lg p-3 dark:border-zinc-700">
                                <div class="flex items-center justify-between mb-1">
                                    <span class="text-xs font-medium text-neutral-500 dark:text-neutral-400">
                                        #{{ $refund->id }} · {{ ucfirst($refund->gateway) }}
                                    </span>
                                    <span class="px-2 py-0.5 rounded-full text-xs {{ $statusColor }}">
                                        {{ $refund->status_label }}
                                    </span>
                                </div>
                                <div class="grid grid-cols-2 gap-1 text-xs text-neutral-600 dark:text-neutral-400">
                                    <span>Valor</span>
                                    <span class="font-semibold text-neutral-800 dark:text-neutral-100">R$ {{ number_format($refund->amount, 2, ',', '.') }}</span>
                                    <span>Solicitado por</span>
                                    <span>{{ ucfirst($refund->requested_by_type ?? '—') }}</span>
                                    @if ($refund->requested_at)
                                        <span>Solicitado em</span>
                                        <span>{{ $refund->requested_at->format('d/m/Y H:i') }}</span>
                                    @endif
                                    @if ($refund->processed_at)
                                        <span>Processado em</span>
                                        <span>{{ $refund->processed_at->format('d/m/Y H:i') }}</span>
                                    @endif
                                    @if ($refund->external_refund_id)
                                        <span>ID externo</span>
                                        <span class="font-mono truncate">{{ $refund->external_refund_id }}</span>
                                    @endif
                                    @if ($refund->failure_message)
                                        <span class="text-red-600 dark:text-red-400 col-span-2">{{ $refund->failure_message }}</span>
                                    @endif
                                    @if (in_array($refund->status, ['failed', 'canceled'], true) && $refund->gateway === 'connecttef')
                                        <span class="col-span-2">Confira na maquininha (comprovante de estorno ou histórico de vendas) se o valor foi devolvido antes de tentar de novo.</span>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                </x-admin.form-card>
            @endif

            {{-- Histórico do pedido (auditoria) — visível apenas para admin --}}
            @if ($canViewHistory)
                <x-admin.form-card padding="p-4">
                    <p class="font-semibold text-neutral-700 mb-1 dark:text-neutral-200">Histórico do Pedido</p>
                    <p class="text-xs text-neutral-500 dark:text-neutral-400 mb-3">Auditoria completa das mudanças — visível apenas para administradores.</p>

                    @if ($order->statusHistories->isEmpty())
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">Nenhum registro de auditoria ainda.</p>
                    @else
                        <div class="space-y-3 max-h-96 overflow-y-auto">
                            @foreach ($order->statusHistories as $history)
                                <div class="border rounded-lg p-3 dark:border-zinc-700">
                                    <div class="flex items-center justify-between gap-2 mb-1">
                                        <span class="text-sm font-medium text-neutral-800 dark:text-neutral-100">
                                            @if ($history->from_status)
                                                {{-- Pagar ao receber nunca "aguardou pagamento" para a loja: aguardava o aceite. --}}
                                                {{ $order->payment_on_delivery && $history->from_status === 'awaiting_payment' ? 'Aguardando aceite' : \App\Models\Order::statusLabel($history->from_status) }} →
                                            @endif
                                            {{ \App\Models\Order::statusLabel($history->to_status) }}
                                        </span>
                                        <span class="text-xs text-neutral-500 dark:text-neutral-400 shrink-0">{{ $history->created_at->format('d/m/Y H:i') }}</span>
                                    </div>
                                    <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                        Por {{ $history->user->name ?? (match ($history->metadata['source'] ?? '') { 'ifood_event' => 'iFood', 'food99_event' => '99Food', 'keeta_event', 'keeta_reconcile' => 'Keeta', default => 'Cliente' }) }}
                                    </p>
                                    @if ($history->reason)
                                        <p class="text-xs text-neutral-600 dark:text-neutral-300 mt-1">Motivo: {{ $history->reason }}</p>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                </x-admin.form-card>
            @endif

            {{-- Notificações WhatsApp enviadas ao cliente --}}
            @if ($this->whatsappMessages->isNotEmpty())
                <x-admin.form-card padding="p-4">
                    <p class="font-semibold text-neutral-700 mb-1 dark:text-neutral-200">Notificações WhatsApp</p>
                    <p class="text-xs text-neutral-500 dark:text-neutral-400 mb-3">Avisos enviados ao cliente sobre este pedido.</p>

                    <div class="space-y-2">
                        @foreach ($this->whatsappMessages as $message)
                            @php
                                $messageColors = [
                                    'queued' => 'bg-neutral-100 text-neutral-600 dark:bg-zinc-700 dark:text-neutral-300',
                                    'sent' => 'bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-300',
                                    'delivered' => 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300',
                                    'read' => 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300',
                                    'failed' => 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300',
                                ];
                                $messageAt = $message->read_at ?? $message->delivered_at ?? $message->sent_at ?? $message->created_at;
                            @endphp
                            <div class="border rounded-lg p-3 dark:border-zinc-700">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $message->eventLabel() }}</span>
                                    <span class="px-2 py-0.5 rounded-full text-xs font-medium {{ $messageColors[$message->status] ?? $messageColors['queued'] }}">
                                        {{ $message->statusLabel() }}
                                    </span>
                                </div>
                                <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-1">{{ $messageAt->format('d/m/Y H:i') }}</p>
                                @if ($message->friendlyError())
                                    <p class="text-xs text-red-600 dark:text-red-400 mt-1">{{ $message->friendlyError() }}</p>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </x-admin.form-card>
            @endif
        </div>
    </div>

    {{-- Fiscal Note Section --}}
    @php
        $activeFiscalNote = $order->activeFiscalNote;
        $fiscalCompany = app()->bound('current.company') ? app('current.company') : null;
        $fiscalEnabled = $fiscalCompany?->canUseFiscalNotes();
        $canShowFiscal = $fiscalEnabled && in_array($order->status, \App\Models\Order::FISCAL_ISSUABLE_STATUSES, true);
    @endphp
    @if($canShowFiscal || $activeFiscalNote)
        <div class="mt-6" @if($fiscalPendingAfterNoteId !== null) wire:poll.2s="refreshFiscalStatus" @endif>
            <x-admin.form-card padding="p-4">
                <p class="font-semibold text-neutral-700 mb-3 dark:text-neutral-200">Nota Fiscal{{ $activeFiscalNote ? ' ('.$activeFiscalNote->model_label.')' : ($this->fiscalDocumentPreview?->model ? ' ('.\App\DTOs\FiscalEmissionDecision::label($this->fiscalDocumentPreview->model).')' : '') }}</p>

                @php
                    $cardIssues = $activeFiscalNote ? null : $this->fiscalCardIssues;
                @endphp
                @if($cardIssues)
                    {{-- Pendências de agora; a mensagem da última tentativa (fiscal_error) pode estar velha. --}}
                    <div class="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800/60 dark:bg-amber-900/20 dark:text-amber-200">
                        <p class="font-medium">Antes de emitir, resolva:</p>
                        <ul class="mt-1 list-disc space-y-0.5 pl-5 text-xs">
                            @foreach($cardIssues as $cardIssue)
                                @if($cardIssue['group'] === 'products' && ! empty($cardIssue['products']))
                                    <li>Dados fiscais incompletos em {{ count($cardIssue['products']) }} produto(s): {{ collect($cardIssue['products'])->pluck('product_name')->implode(', ') }}.</li>
                                @else
                                    <li>{{ $cardIssue['message'] }}</li>
                                @endif
                            @endforeach
                        </ul>
                    </div>
                @elseif(! $activeFiscalNote && $order->fiscal_error)
                    <p class="mb-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800 dark:border-red-800/60 dark:bg-red-900/20 dark:text-red-200">
                        Última tentativa de emissão falhou: {{ $order->fiscal_error }}
                    </p>
                @endif
                @if($fiscalPendingAfterNoteId !== null)
                    <p role="status" class="mb-3 text-sm text-neutral-600 dark:text-neutral-300">Emissão solicitada. Aguardando autorização da nota fiscal…</p>
                @endif
                @if($activeFiscalNote)
                    @php
                        $noteStatusColors = [
                            'pending'    => 'bg-yellow-100 text-yellow-800 dark:bg-yellow-900/40 dark:text-yellow-300',
                            'authorized' => 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300',
                            'error'      => 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300',
                        ];
                        $noteStatusLabels = ['pending' => 'Pendente', 'authorized' => 'Autorizada', 'error' => 'Erro'];
                    @endphp
                    <div class="flex items-center gap-3 flex-wrap">
                        <span class="px-2 py-1 rounded-full text-xs font-medium {{ $noteStatusColors[$activeFiscalNote->status] ?? '' }}">
                            {{ $noteStatusLabels[$activeFiscalNote->status] ?? $activeFiscalNote->status }}
                        </span>
                        @include('livewire.admin.fiscal._print-button', [
                            'note' => $activeFiscalNote,
                            'label' => 'Imprimir nota',
                            'class' => 'tap inline-flex items-center text-xs font-medium bg-purple-100 text-purple-700 hover:bg-purple-200 dark:bg-purple-900/30 dark:text-purple-300 dark:hover:bg-purple-900/50 px-3 py-1.5 rounded-lg transition-colors',
                        ])
                        @if($activeFiscalNote->danfe_url)
                            <a href="{{ route('admin.fiscal.document', ['note' => $activeFiscalNote->id, 'type' => 'danfe']) }}" target="_blank"
                                class="tap text-xs text-blue-600 dark:text-blue-400 hover:underline font-medium">
                                {{ $activeFiscalNote->model === '55' ? 'Baixar DANFE' : 'Ver DANFE' }}
                            </a>
                        @endif
                        @if($activeFiscalNote->xml_url)
                            <a href="{{ route('admin.fiscal.document', ['note' => $activeFiscalNote->id, 'type' => 'xml']) }}" target="_blank"
                                class="tap text-xs text-blue-600 dark:text-blue-400 hover:underline font-medium">
                                Baixar XML
                            </a>
                        @endif
                        @if($activeFiscalNote->error_message)
                            <span class="text-xs text-red-500 dark:text-red-400">{{ $activeFiscalNote->error_message }}</span>
                        @endif
                    </div>
                @elseif($fiscalPendingAfterNoteId !== null)
                    <button type="button" wire:click="refreshFiscalStatus" class="text-xs font-medium text-blue-600 dark:text-blue-400">Consultar situação</button>
                @elseif($canShowFiscal && $canIssueFiscal)
                    @include('livewire.admin.orders._fiscal-card')
                @elseif($canShowFiscal)
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">Nenhuma nota emitida.</p>
                @endif
            </x-admin.form-card>
        </div>
    @endif

    {{-- Fiscal Note Modal: comprador -> documento -> pendências -> emitir --}}
    @if($canIssueFiscal)
        @include('livewire.admin.orders._fiscal-modal')
    @endif

    {{-- Confirm Payment Modal --}}
    <flux:modal wire:model.self="showConfirmPaymentModal" class="max-w-md">
        <div class="space-y-5">
            <div class="flex items-start gap-4">
                <div class="w-10 h-10 rounded-full bg-green-100 dark:bg-green-900/30 flex items-center justify-center shrink-0">
                    <svg class="w-5 h-5 text-green-600 dark:text-green-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                </div>
                <div>
                    <flux:heading size="lg">Confirmar pagamento</flux:heading>
                    @if ($order->channel === 'totem')
                        <p class="text-sm text-neutral-600 dark:text-neutral-300 mt-1">Senha <strong>{{ str_pad((string) $order->pickup_code, 3, '0', STR_PAD_LEFT) }}</strong> · {{ 'R$ '.number_format((float) $order->total, 2, ',', '.') }}. Como você recebeu?</p>
                    @else
                        <p class="text-sm text-neutral-600 dark:text-neutral-300 mt-1">Confirmar que o pagamento foi recebido {{ $order->order_type === 'pickup' ? 'na retirada' : 'na entrega' }}?</p>
                    @endif
                </div>
            </div>
            @if ($order->channel === 'totem')
                <flux:radio.group wire:model="receivedAs" label="Forma de recebimento">
                    <flux:radio value="cash" label="Dinheiro" />
                    <flux:radio value="credit_card" label="Cartão (maquininha do PDV)" />
                    <flux:radio value="pix" label="Pix direto para a loja" />
                </flux:radio.group>
            @endif

            <div class="flex justify-end gap-3 pt-1">
                <flux:button variant="ghost" wire:click="closeConfirmPaymentModal">Cancelar</flux:button>
                <x-admin.button wire:click="confirmPayment"
                             wire:loading.attr="disabled"
                             wire:target="confirmPayment">
                    <span wire:loading.remove wire:target="confirmPayment">Confirmar pagamento</span>
                    <span wire:loading wire:target="confirmPayment">Confirmando...</span>
                </x-admin.button>
            </div>
        </div>
    </flux:modal>

    <flux:modal wire:model.self="showCancelModal" class="max-w-md">
        <div class="space-y-5">
            <div class="flex items-start gap-4">
                <div class="w-10 h-10 rounded-full bg-red-100 dark:bg-red-900/30 flex items-center justify-center shrink-0">
                    <svg class="w-5 h-5 text-red-600 dark:text-red-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </div>
                <div>
                    <flux:heading size="lg">{{ $rejectingOrder ? 'Recusar pedido' : 'Cancelar pedido' }}</flux:heading>
                    <p class="text-sm text-neutral-600 dark:text-neutral-300 mt-1">Informe o motivo do cancelamento. Essa ação fica registrada no histórico do pedido com seu usuário como operador.</p>
                </div>
            </div>

            <div>
                <label for="order-show-cancel-reason" class="text-sm font-medium text-neutral-700 dark:text-neutral-300">Motivo <span class="text-red-500">*</span></label>
                <textarea id="order-show-cancel-reason"
                          wire:model="cancelReason"
                          rows="3"
                          placeholder="Descreva o motivo do cancelamento..."
                          class="mt-1 w-full text-sm border rounded-lg px-3 py-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-500 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-100 dark:placeholder-neutral-400"></textarea>
                @error('cancelReason')
                    <p role="alert" class="text-xs text-red-600 dark:text-red-400 mt-1">{{ $message }}</p>
                @enderror
            </div>

            <div class="flex justify-end gap-3 pt-1">
                <flux:button variant="ghost" wire:click="closeCancelModal">Voltar</flux:button>
                <flux:button wire:click="confirmCancel"
                             variant="danger"
                             wire:loading.attr="disabled"
                             wire:target="confirmCancel">
                    <span wire:loading.remove wire:target="confirmCancel">Confirmar cancelamento</span>
                    <span wire:loading wire:target="confirmCancel">Cancelando...</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal wire:model.self="showProductionKeptModal" class="max-w-md">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">Já foi produzido?</flux:heading>
                <p class="text-sm text-neutral-600 dark:text-neutral-300 mt-1">
                    O pedido já foi enviado para produção. Os insumos já foram consumidos?
                </p>
            </div>
            <p class="text-sm text-neutral-600 dark:text-neutral-300">
                Responda para que o estoque seja ajustado corretamente ao cancelar.
            </p>
            <div class="flex flex-col gap-2 sm:flex-row sm:justify-end">
                <flux:button variant="ghost" wire:click="closeProductionKeptModal">Voltar</flux:button>
                <flux:button wire:click="confirmCancelWithoutProductionKept" variant="filled">
                    Não, devolver ao estoque
                </flux:button>
                <flux:button wire:click="confirmCancelWithProductionKept" variant="danger">
                    Sim, já produziu (manter consumo)
                </flux:button>
            </div>
        </div>
    </flux:modal>

    @if ($food99CancelOrderId)
        @include('livewire.admin.orders.partials.food99-cancel-modal')
    @endif

    @if ($keetaCancelOrderId)
        @include('livewire.admin.orders.partials.keeta-cancel-modal')
    @endif

    @if ($showIfoodCancelModal)
        @include('livewire.admin.orders.partials.ifood-cancel-modal', ['accepted' => ! $order->ifoodDetails()?->awaitingConfirmation()])
    @endif

    <flux:modal wire:model.self="showManualRefundModal" class="max-w-md">
        @if ($showManualRefundModal)
        <div class="space-y-5">
            <div class="flex items-start gap-4">
                <div class="w-10 h-10 rounded-full bg-red-100 dark:bg-red-900/30 flex items-center justify-center shrink-0">
                    <svg class="w-5 h-5 text-red-600 dark:text-red-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
                    </svg>
                </div>
                <div>
                    <flux:heading size="lg">Iniciar Reembolso</flux:heading>
                    <p class="text-sm text-neutral-600 dark:text-neutral-300 mt-1">Escolha como o reembolso será processado.</p>
                </div>
            </div>

            {{-- Só dinheiro, PIX ou cartão passado por fora: não há o que pedir a gateway nem à máquina. --}}
            @php $refundByGateway = $order->payments->where('status', 'paid')->whereNotIn('payment_gateway', \App\Models\Payment::OFFLINE_GATEWAYS)->isNotEmpty(); @endphp
            <div class="space-y-3">
                @if ($refundByGateway)
                <label class="flex items-start gap-3 p-3 border rounded-lg cursor-pointer {{ $manualRefundType === 'gateway' ? 'border-blue-500 bg-blue-50 dark:bg-blue-900/20' : 'dark:border-zinc-600' }}">
                    <input type="radio" wire:model.live="manualRefundType" value="gateway" class="mt-0.5">
                    <div>
                        @if ($order->payments->contains('payment_gateway', 'connecttef'))
                            <p class="font-medium text-sm text-neutral-800 dark:text-neutral-100">Na maquininha</p>
                            <p class="text-xs text-neutral-600 dark:text-neutral-400">Envia o estorno para a mesma maquininha da venda. A máquina pode pedir a senha do lojista; o resultado chega sozinho.</p>
                        @else
                            <p class="font-medium text-sm text-neutral-800 dark:text-neutral-100">Via gateway</p>
                            <p class="text-xs text-neutral-600 dark:text-neutral-400">Solicita o estorno diretamente ao gateway de pagamento (Asaas/Vindi).</p>
                        @endif
                    </div>
                </label>
                @endif
                <label class="flex items-start gap-3 p-3 border rounded-lg cursor-pointer {{ $manualRefundType === 'offline' ? 'border-amber-500 bg-amber-50 dark:bg-amber-900/20' : 'dark:border-zinc-600' }}">
                    <input type="radio" wire:model.live="manualRefundType" value="offline" class="mt-0.5">
                    <div>
                        <p class="font-medium text-sm text-neutral-800 dark:text-neutral-100">Reembolso offline</p>
                        <p class="text-xs text-neutral-600 dark:text-neutral-400">Registra como reembolsado sem acionar o gateway (devolução manual, espécie, etc.).</p>
                    </div>
                </label>
            </div>

            @if ($manualRefundType === 'offline')
                <div>
                    <label for="order-show-refund-justification" class="text-sm font-medium text-neutral-700 dark:text-neutral-300">Justificativa <span class="text-red-500">*</span></label>
                    <textarea id="order-show-refund-justification"
                              wire:model="manualRefundJustification"
                              rows="3"
                              placeholder="Descreva como o reembolso foi realizado offline..."
                              class="mt-1 w-full text-sm border rounded-lg px-3 py-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-100 dark:placeholder-neutral-400"></textarea>
                    @error('manualRefundJustification')
                        <p role="alert" class="text-xs text-red-600 dark:text-red-400 mt-1">{{ $message }}</p>
                    @enderror
                </div>
            @endif

            @if ($manualRefundAsksProduction)
                <div class="rounded-lg border border-yellow-300 bg-yellow-50 p-3 dark:border-yellow-700 dark:bg-yellow-950/30">
                    <p class="text-xs font-semibold text-yellow-900 dark:text-yellow-200 mb-2">Estoque de insumos — já foi produzido?</p>
                    <div class="space-y-2 text-xs text-neutral-800 dark:text-neutral-200">
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="radio" wire:model.live="manualRefundProductionKept" value="1">
                            <span>Sim, já produziu (manter consumo de insumos)</span>
                        </label>
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="radio" wire:model.live="manualRefundProductionKept" value="0">
                            <span>Não, devolver insumos ao estoque</span>
                        </label>
                    </div>
                </div>
            @endif

            <div class="flex justify-end gap-3 pt-1">
                <flux:button variant="ghost" wire:click="closeManualRefundModal">Cancelar</flux:button>
                <flux:button wire:click="manualRefund"
                             variant="danger"
                             wire:loading.attr="disabled"
                             wire:target="manualRefund">
                    <span wire:loading.remove wire:target="manualRefund">Confirmar reembolso</span>
                    <span wire:loading wire:target="manualRefund">Processando...</span>
                </flux:button>
            </div>
        </div>
        @endif
    </flux:modal>

    {{-- Barra de status fixa embaixo (mobile) — ação principal sempre na zona do polegar --}}
    @if ($userStation === 'entrega')
        <div class="lg:hidden fixed inset-x-0 bottom-0 z-30 bg-white border-t dark:bg-zinc-800 dark:border-zinc-700 px-3 py-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] shadow-[0_-4px_12px_rgba(0,0,0,0.06)]">
            <div class="flex gap-2">
                @foreach ($this->visibleStatusMap as $status => $meta)
                    <button wire:click="updateStatus('{{ $status }}')"
                        wire:loading.attr="disabled"
                        class="flex-1 py-3.5 rounded-xl text-sm font-bold transition-colors disabled:opacity-50 {{ $order->status === $status ? $meta['active'] : $meta['inactive'] }}">
                        {{ $meta['label'] }}
                    </button>
                @endforeach
            </div>
        </div>
    @endif
</div>
