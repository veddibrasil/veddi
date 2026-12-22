@php
    $quote = $invite->quote;
    $alreadyAnswered = $invite->responded_at !== null;
@endphp
<div class="mx-auto max-w-2xl space-y-5 px-4 py-6 sm:py-10"
     x-on:quote-submitted.window="$nextTick(() => { window.scrollTo({ top: 0, behavior: 'smooth' }); $refs.done?.focus() })">
    <header class="space-y-1">
        <p class="text-xs font-semibold uppercase tracking-wide text-neutral-500">Pedido de cotação</p>
        <h1 class="text-2xl font-bold leading-tight">{{ $quote->title }}</h1>
        <p class="text-sm text-neutral-600">
            <strong>{{ $quote->company?->name }}</strong>@if ($quote->branch?->name) · {{ $quote->branch->name }}@endif
        </p>
        <p class="text-sm text-neutral-600">Proposta de: <strong>{{ $invite->supplier?->name }}</strong></p>
        @if ($quote->expires_at)
            <p class="text-xs text-neutral-500">Você pode responder e alterar a proposta até {{ $quote->expires_at->format('d/m/Y \à\s H:i') }}.</p>
        @endif
    </header>

    @if ($unavailableReason)
        <div role="status" class="rounded-xl border border-amber-300 bg-amber-50 p-5 text-sm text-amber-950 space-y-2">
            <p class="text-base font-semibold">
                @switch($unavailableReason)
                    @case('converted')
                        Esta cotação já foi encerrada e convertida em pedido de compra
                        @break
                    @case('cancelled')
                        Esta cotação foi cancelada pela empresa
                        @break
                    @case('closed')
                        Esta cotação foi encerrada pela empresa
                        @break
                    @default
                        O prazo desta cotação expirou
                @endswitch
            </p>
            <p class="text-amber-900">
                @if ($unavailableReason === 'expired' && $quote->expires_at)
                    O envio de propostas estava aberto até {{ $quote->expires_at->format('d/m/Y \à\s H:i') }}.
                @else
                    Não é mais possível enviar ou alterar preços por este link.
                @endif
                Caso precise atualizar alguma condição, entre em contato diretamente com <strong>{{ $quote->company?->name }}</strong>.
            </p>
            @if ($alreadyAnswered)
                <p class="text-xs text-amber-800 pt-1">
                    Sua última proposta foi registrada em {{ $invite->responded_at->format('d/m/Y \à\s H:i') }}.
                </p>
            @endif
        </div>
    @else
    @if ($submitted)
        <div x-ref="done" tabindex="-1" role="status" class="rounded-xl border border-emerald-300 bg-emerald-50 p-4 text-sm text-emerald-900 outline-none">
            <p class="font-semibold">Proposta enviada. Obrigado!</p>
            <p class="mt-1">A empresa já pode ver seus preços. Se precisar corrigir algum preço, altere abaixo e envie de novo.</p>
        </div>
    @elseif ($alreadyAnswered)
        <div role="status" class="rounded-xl border border-blue-200 bg-blue-50 p-3 text-sm text-blue-900">
            Você já respondeu em {{ $invite->responded_at->format('d/m H:i') }}. Pode corrigir os valores e enviar de novo.
        </div>
    @else
        <p class="rounded-xl bg-white p-3 text-sm text-neutral-700 ring-1 ring-neutral-200">
            Informe o <strong>preço por unidade</strong> de cada item. Se não tiver o item, desmarque "Tenho este item".
        </p>
    @endif

    <form wire:submit="submit" class="space-y-5" novalidate>
        <ul class="space-y-3">
            @foreach ($quote->items as $item)
                <li wire:key="pqi-{{ $item->id }}" class="space-y-3 rounded-xl border border-neutral-200 bg-white p-4">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="font-semibold leading-snug">{{ $item->stockItem?->name }}</p>
                            <p class="text-sm text-neutral-600">Quantidade: <span class="font-medium">{{ rtrim(rtrim(number_format((float) $item->quantity, 3, ',', '.'), '0'), ',') }} {{ $item->unit_name }}</span></p>
                        </div>
                        <label class="flex min-h-11 shrink-0 cursor-pointer items-center gap-2 rounded-lg px-1 text-sm">
                            <input type="checkbox" wire:model.live="available.{{ $item->id }}" class="size-5 rounded border-neutral-400 text-brand-600" />
                            <span>Tenho este item</span>
                        </label>
                    </div>
                    @if ($available[$item->id] ?? true)
                        <div>
                            <label for="price-{{ $item->id }}" class="mb-1 block text-sm font-medium">Preço por {{ $item->unit_name ?: 'unidade' }} (R$)</label>
                            <input id="price-{{ $item->id }}" type="number" step="0.01" min="0" inputmode="decimal" placeholder="0,00"
                                   wire:model="prices.{{ $item->id }}"
                                   aria-invalid="{{ $errors->has('prices.'.$item->id) ? 'true' : 'false' }}"
                                   class="h-12 w-full rounded-lg border border-neutral-300 bg-white px-3 text-base text-neutral-900 focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-500/40 {{ $errors->has('prices.'.$item->id) ? 'border-red-500' : '' }}" />
                            @error('prices.'.$item->id) <p role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="brand-{{ $item->id }}" class="mb-1 block text-sm font-medium">Marca ou observação <span class="font-normal text-neutral-500">(opcional)</span></label>
                            <input id="brand-{{ $item->id }}" type="text" maxlength="120" wire:model="brands.{{ $item->id }}"
                                   class="h-11 w-full rounded-lg border border-neutral-300 bg-white px-3 text-base text-neutral-900 focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-500/40" />
                        </div>
                    @else
                        <p class="rounded-lg bg-neutral-100 px-3 py-2 text-sm text-neutral-600">Marcado como indisponível: este item não entra na comparação.</p>
                    @endif
                </li>
            @endforeach
        </ul>

        <div class="grid gap-3 rounded-xl border border-neutral-200 bg-white p-4 sm:grid-cols-2">
            <div>
                <label for="freight" class="mb-1 block text-sm font-medium">Frete total (R$)</label>
                <input id="freight" type="number" step="0.01" min="0" inputmode="decimal" wire:model="freight"
                       class="h-12 w-full rounded-lg border border-neutral-300 bg-white px-3 text-base text-neutral-900 focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-500/40" />
                @error('freight') <p role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="delivery-days" class="mb-1 block text-sm font-medium">Prazo de entrega (dias)</label>
                <input id="delivery-days" type="number" min="0" max="90" inputmode="numeric" wire:model="deliveryDays"
                       class="h-12 w-full rounded-lg border border-neutral-300 bg-white px-3 text-base text-neutral-900 focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-500/40" />
                @error('deliveryDays') <p role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</p> @enderror
            </div>
            <div class="sm:col-span-2">
                <label for="notes" class="mb-1 block text-sm font-medium">Observações <span class="font-normal text-neutral-500">(validade da proposta, forma de pagamento...)</span></label>
                <textarea id="notes" rows="3" maxlength="1000" wire:model="notes"
                          class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-base text-neutral-900 focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-500/40"></textarea>
                @error('notes') <p role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</p> @enderror
            </div>
        </div>

        <button type="submit" wire:loading.attr="disabled" wire:target="submit"
                class="h-12 w-full rounded-xl bg-brand-600 text-base font-semibold text-white hover:bg-brand-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-600 disabled:opacity-60">
            <span wire:loading.remove wire:target="submit">{{ $submitted || $alreadyAnswered ? 'Atualizar proposta' : 'Enviar proposta' }}</span>
            <span wire:loading wire:target="submit">Enviando...</span>
        </button>
    </form>
    @endif
</div>
