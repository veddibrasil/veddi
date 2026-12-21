<div @if ($this->enabled) wire:poll.8s.visible @endif>
    @if ($this->enabled && ($this->pending->isNotEmpty() || $notice || $error))
        <section class="rounded-xl border border-amber-300 bg-amber-50 p-3 shadow-sm dark:border-amber-500/40 dark:bg-amber-950/30" aria-label="Pedidos pelo QR da mesa">
            <div class="flex items-center justify-between gap-2">
                <h2 class="flex items-center gap-2 text-sm font-semibold text-amber-900 dark:text-amber-200">
                    <flux:icon.qr-code class="size-4" aria-hidden="true" />
                    Pedidos pelo QR aguardando confirmação
                    @if ($this->pending->isNotEmpty())
                        <span class="rounded-full bg-amber-600 px-2 py-0.5 text-xs font-bold text-white">{{ $this->pending->count() }}</span>
                    @endif
                </h2>
            </div>

            <div aria-live="polite">
                @if ($error)
                    <p class="mt-2 text-sm text-red-700 dark:text-red-400" role="alert">{{ $error }}</p>
                @endif
                @if ($notice)
                    <p class="mt-2 text-sm text-green-800 dark:text-green-400">{{ $notice }}</p>
                @endif
            </div>

            @if ($this->pending->isNotEmpty())
                <ul class="mt-3 grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
                    @foreach ($this->pending as $request)
                        <li class="rounded-lg border border-amber-200 bg-white p-3 dark:border-zinc-700 dark:bg-zinc-900" wire:key="tqr-req-{{ $request->id }}">
                            <div class="flex items-baseline justify-between gap-2">
                                <p class="font-semibold">Mesa {{ $request->table?->number }}@if ($request->customer_name) · {{ $request->customer_name }}@endif</p>
                                <p class="text-xs text-neutral-600 dark:text-neutral-400">{{ $request->created_at->format('H:i') }}</p>
                            </div>
                            <ul class="mt-1 text-sm text-neutral-700 dark:text-neutral-300">
                                @foreach ((array) $request->items as $line)
                                    <li>
                                        {{ (int) ($line['qty'] ?? 1) }}× {{ $line['name'] ?? 'Item' }}
                                        @if (! empty($line['summary']))
                                            <span class="text-xs text-neutral-600 dark:text-neutral-400">({{ $line['summary'] }})</span>
                                        @endif
                                        @if (! empty($line['notes']))
                                            <span class="block text-xs italic text-neutral-600 dark:text-neutral-400">{{ $line['notes'] }}</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                            <div class="mt-3 flex gap-2">
                                <x-admin.button size="sm" wire:click="approve({{ $request->id }})" wire:loading.attr="disabled" wire:target="approve({{ $request->id }})">Confirmar</x-admin.button>
                                <flux:button size="sm" variant="ghost" wire:click="reject({{ $request->id }})" wire:loading.attr="disabled" wire:target="reject({{ $request->id }})"
                                    wire:confirm="Recusar o pedido da mesa {{ $request->table?->number }}?">Recusar</flux:button>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif
</div>
