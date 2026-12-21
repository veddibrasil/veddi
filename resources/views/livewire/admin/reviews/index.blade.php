<div class="space-y-6">
    <x-admin.page-header title="Avaliações" description="Notas dos clientes depois da entrega. Registre a tratativa das notas baixas." />

    <x-admin.flash-status />

    <x-admin.filter-card :count="$reviews->total()" cols="sm:grid-cols-2 lg:grid-cols-4">
        <div>
            <flux:select wire:model.live="days" label="Período">
                @foreach (\App\Livewire\Admin\Reviews\Index::PERIODS as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </flux:select>
        </div>
        @if ($branches->count() > 1)
            <div>
                <flux:select wire:model.live="branchFilter" label="Filial">
                    <option value="0">Todas as filiais</option>
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                    @endforeach
                </flux:select>
            </div>
        @endif
        <div>
            <flux:select wire:model.live="ratingFilter" label="Nota">
                <option value="">Todas as notas</option>
                <option value="low">Baixas (1 a 2 estrelas)</option>
                <option value="high">Positivas (4 a 5 estrelas)</option>
            </flux:select>
        </div>
        <div class="flex flex-wrap items-end gap-3">
            <div class="flex min-h-11 items-center">
                <flux:checkbox wire:model.live="pending" label="Só sem tratativa" />
            </div>
            @if ($hasActiveFilters)
                <flux:button variant="ghost" class="max-sm:min-h-11" wire:click="resetFilters">Limpar filtros</flux:button>
            @endif
        </div>
    </x-admin.filter-card>

    <div class="grid gap-4 sm:grid-cols-3">
        <x-admin.stat-card label="Nota média" :value="$avg ? number_format($avg, 1, ',', '.').' / 5' : '—'" :hint="$total.' '.($total === 1 ? 'avaliação' : 'avaliações')" />
        <x-admin.stat-card label="NPS estimado" :value="$nps ?? '—'" hint="5 estrelas promovem; 1 a 3 detraem" />
        <x-admin.form-card title="Distribuição" padding="p-4 space-y-1.5">
            @foreach (range(5, 1) as $n)
                @php($share = $total ? round(100 * ($counts[$n] ?? 0) / $total) : 0)
                <div class="flex items-center gap-2 text-sm">
                    <span class="w-10 tabular-nums">{{ $n }} <span aria-hidden="true">★</span><span class="sr-only">{{ $n === 1 ? 'estrela' : 'estrelas' }} ({{ $share }}%)</span></span>
                    <span aria-hidden="true" class="h-2 flex-1 rounded-full bg-neutral-100 dark:bg-zinc-700"><span class="block h-2 rounded-full bg-brand-500" style="width: {{ $share }}%"></span></span>
                    <span class="w-8 text-right tabular-nums">{{ $counts[$n] ?? 0 }}</span>
                </div>
            @endforeach
        </x-admin.form-card>
    </div>

    <div class="grid gap-4 md:grid-cols-3">
        @foreach ($rankings as $label => $rows)
            <x-admin.form-card :title="$label" padding="p-4 space-y-2">
                @if ($rows->isNotEmpty())
                    <ol class="space-y-1 text-sm text-neutral-700 dark:text-neutral-300">
                        @foreach ($rows as $row)
                            <li>{{ $row }}</li>
                        @endforeach
                    </ol>
                @else
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">Sem notas no período.</p>
                @endif
            </x-admin.form-card>
        @endforeach
    </div>

    <div class="space-y-3">
        @forelse ($reviews as $review)
            <x-admin.form-card padding="p-4 space-y-2.5" wire:key="review-{{ $review->id }}">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                    <a class="tap font-semibold text-brand-600 hover:underline dark:text-brand-300" href="{{ route('admin.orders.show', $review->order_id) }}" wire:navigate>Pedido {{ $review->order?->displayNumber() ?? $review->order_id }}</a>
                    <span @class(['font-semibold tabular-nums', 'text-red-700 dark:text-red-400' => $review->rating <= 2])>{{ $review->rating }} <span aria-hidden="true">★</span><span class="sr-only">de 5 estrelas</span></span>
                    @if ($review->rating <= 2)
                        <flux:badge size="sm" color="red">Atenção</flux:badge>
                    @endif
                    @if ($review->delivery_rating)<span class="text-neutral-600 dark:text-neutral-400 tabular-nums">entrega {{ $review->delivery_rating }} <span aria-hidden="true">★</span><span class="sr-only">de 5 estrelas</span></span>@endif
                    @if ($review->branch)<span class="text-neutral-600 dark:text-neutral-400">{{ $review->branch->name }}</span>@endif
                    <span class="text-neutral-500 dark:text-neutral-400">{{ $review->created_at->format('d/m H:i') }}</span>
                </div>
                @if ($review->tags)
                    <div class="flex flex-wrap gap-1">
                        @foreach ($review->tags as $tag)<flux:badge size="sm">{{ $tag }}</flux:badge>@endforeach
                    </div>
                @endif
                @if ($review->comment)
                    <p class="text-sm text-neutral-800 dark:text-neutral-200">{{ $review->comment }}</p>
                @endif
                @if ($review->manager_reply)
                    <div class="rounded-lg bg-neutral-50 p-3 text-sm text-neutral-700 dark:bg-zinc-900 dark:text-neutral-300">
                        <p><strong>Tratativa:</strong> {{ $review->manager_reply }}</p>
                        @if ($review->replied_at)
                            <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">
                                Registrada{{ $review->repliedBy ? ' por '.$review->repliedBy->name : '' }} em {{ $review->replied_at->format('d/m H:i') }}
                            </p>
                        @endif
                    </div>
                @elseif ($canReply)
                    {{-- Nota baixa pede tratativa à vista; nota boa fica recolhida para a lista não virar uma parede de formulários. --}}
                    @if ($review->rating >= 3)
                        <details class="group" wire:ignore.self>
                            <summary class="flex min-h-11 cursor-pointer list-none items-center gap-1.5 rounded-lg text-sm font-medium text-brand-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500 dark:text-brand-300">
                                <span class="transition-transform group-open:rotate-90" aria-hidden="true">›</span> Registrar tratativa
                            </summary>
                    @endif
                    <form wire:submit="respond({{ $review->id }})" class="flex flex-col gap-2 sm:flex-row sm:items-end">
                        <div class="flex-1"><flux:input wire:model="reply.{{ $review->id }}" label="Tratativa interna" description="Registro definitivo; visível apenas para a equipe." placeholder="Ex.: liguei e mandei um cupom" /></div>
                        <x-admin.button type="submit" class="max-sm:min-h-11" wire:loading.attr="disabled" wire:target="respond({{ $review->id }})">
                            <span wire:loading.remove wire:target="respond({{ $review->id }})">Registrar tratativa</span>
                            <span wire:loading wire:target="respond({{ $review->id }})">Registrando...</span>
                        </x-admin.button>
                    </form>
                    @if ($review->rating >= 3)
                        </details>
                    @endif
                @endif
            </x-admin.form-card>
        @empty
            <x-admin.empty-state title="Nenhuma avaliação neste filtro" icon="star">
                O link de avaliação aparece para o cliente no acompanhamento depois que o pedido é entregue.
                @if ($hasActiveFilters)
                    <x-slot:action>
                        <flux:button variant="ghost" wire:click="resetFilters">Limpar filtros</flux:button>
                    </x-slot:action>
                @endif
            </x-admin.empty-state>
        @endforelse
    </div>

    {{ $reviews->links() }}
</div>
