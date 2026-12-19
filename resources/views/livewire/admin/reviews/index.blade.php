<div class="space-y-6">
    <x-admin.page-header title="Avaliações" description="Notas dos clientes depois da entrega. Registre a tratativa das notas baixas." />

    <div class="flex flex-wrap items-end gap-4">
        <div class="w-40">
            <flux:select wire:model.live="days" label="Período">
                @foreach (\App\Livewire\Admin\Reviews\Index::PERIODS as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </flux:select>
        </div>
        <flux:checkbox wire:model.live="pending" label="Só sem tratativa" />
    </div>

    <div class="grid gap-4 sm:grid-cols-3">
        <x-admin.stat-card label="Nota média" :value="$avg ? number_format($avg, 1, ',', '.').' / 5' : '—'" :hint="$total.' avaliação(ões)'" />
        <x-admin.stat-card label="NPS estimado" :value="$nps ?? '—'" hint="5 estrelas promovem; 1 a 3 detraem" />
        <x-admin.form-card padding="p-4 space-y-1">
            <p class="text-xs font-medium uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Distribuição</p>
            @foreach (range(5, 1) as $n)
                @php($share = $total ? round(100 * ($counts[$n] ?? 0) / $total) : 0)
                <div class="flex items-center gap-2 text-sm">
                    <span class="w-8 tabular-nums">{{ $n }} ★</span>
                    <span class="h-2 flex-1 rounded-full bg-neutral-100 dark:bg-zinc-700"><span class="block h-2 rounded-full bg-brand-500" style="width: {{ $share }}%"></span></span>
                    <span class="w-8 text-right tabular-nums">{{ $counts[$n] ?? 0 }}</span>
                </div>
            @endforeach
        </x-admin.form-card>
    </div>

    <div class="grid gap-4 md:grid-cols-3">
        @foreach ($rankings as $label => $rows)
            <x-admin.form-card :title="$label" padding="p-4 space-y-2">
                @forelse ($rows as $row)
                    <p class="text-sm text-neutral-700 dark:text-neutral-300">{{ $row }}</p>
                @empty
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">Sem notas no período.</p>
                @endforelse
            </x-admin.form-card>
        @endforeach
    </div>

    <div class="space-y-3">
        @forelse ($reviews as $review)
            <x-admin.form-card padding="p-4 space-y-2" wire:key="review-{{ $review->id }}">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                    <a class="inline-flex min-h-8 items-center font-semibold text-brand-600 hover:underline dark:text-brand-400" href="{{ route('admin.orders.show', $review->order_id) }}" wire:navigate>Pedido {{ $review->order?->displayNumber() ?? $review->order_id }}</a>
                    <span @class(['font-semibold', 'text-red-600 dark:text-red-400' => $review->rating <= 2])>{{ $review->rating }} ★</span>
                    @if ($review->delivery_rating)<span class="text-neutral-600 dark:text-neutral-400">entrega {{ $review->delivery_rating }} ★</span>@endif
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
                    <p class="rounded-lg bg-neutral-50 p-3 text-sm text-neutral-700 dark:bg-zinc-900 dark:text-neutral-300"><strong>Tratativa:</strong> {{ $review->manager_reply }}</p>
                @elseif ($canReply)
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-end">
                        <div class="flex-1"><flux:input wire:model="reply.{{ $review->id }}" label="Tratativa interna" placeholder="Ex.: liguei e mandei um cupom" /></div>
                        <flux:button wire:click="respond({{ $review->id }})">Registrar</flux:button>
                    </div>
                @endif
            </x-admin.form-card>
        @empty
            <x-admin.empty-state title="Nenhuma avaliação neste filtro" icon="star">
                O link de avaliação aparece para o cliente no acompanhamento depois que o pedido é entregue.
            </x-admin.empty-state>
        @endforelse
    </div>

    {{ $reviews->links() }}
</div>
