{{-- Módulos por filial na migração para o plano VEDDI (ver App\Livewire\Concerns\ManagesPlanMigration).
     Slot principal: ações, abaixo do total. Slot "extra": abaixo das filiais. --}}
@props(['migration', 'terms', 'allowComplimentary' => false, 'extra' => null])

@php
    $money = fn (float $value) => 'R$ '.number_format($value, 2, ',', '.');
    $short = fn (string $label) => \Illuminate\Support\Str::after($label, 'Módulo ');
    $options = ['paid' => 'Manter', ...($allowComplimentary ? ['complimentary' => 'Cortesia'] : []), 'off' => 'Remover'];
    $difference = round($migration['total'] - $terms['current_amount'], 2);
@endphp

<div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_19rem]">
    <div class="min-w-0 space-y-3">
        <p class="text-sm text-neutral-600 dark:text-neutral-400">Escolha o que continua em cada filial. Remover desliga o módulo nela.</p>

        @foreach ($migration['branches'] as $branch)
            @php
                $owned = array_filter($migration['columns'], fn (string $module) => $branch['cells'][$module] !== null, ARRAY_FILTER_USE_KEY);
                $missing = array_diff_key($migration['columns'], $owned);
                $subtotal = collect($owned)->filter(fn (array $column, string $module) => $branch['cells'][$module]['state'] === 'paid')->sum('price');
            @endphp
            <section wire:key="migration-branch-{{ $branch['id'] }}" aria-label="{{ $branch['name'] }}" class="rounded-xl border border-zinc-200 dark:border-zinc-700">
                <header class="flex flex-wrap items-baseline justify-between gap-2 border-b border-zinc-100 px-4 py-3 dark:border-zinc-700">
                    <h3 class="font-semibold text-neutral-800 dark:text-neutral-100">{{ $branch['name'] }}</h3>
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">Módulos {{ $money($subtotal) }}/mês</p>
                </header>

                <ul class="divide-y divide-zinc-100 px-4 dark:divide-zinc-700">
                    @forelse ($owned as $module => $column)
                        @php $cell = $branch['cells'][$module]; @endphp
                        <li wire:key="migration-cell-{{ $branch['id'] }}-{{ $module }}" @class(['flex justify-between gap-3 py-3', 'items-center' => ! $allowComplimentary, 'flex-col items-start sm:flex-row sm:items-center' => $allowComplimentary])>
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-neutral-800 dark:text-neutral-100">{{ $short($column['label']) }}</p>
                                <p class="flex flex-wrap items-center gap-x-1.5 gap-y-0.5 text-xs text-neutral-500 dark:text-neutral-400">
                                    @if ($cell['state'] === 'paid')
                                        {{ $money($column['price']) }}/mês
                                    @else
                                        <span><s>{{ $money($column['price']) }}</s> R$ 0,00</span>
                                    @endif
                                    @if ($cell['complimentary'])
                                        <span class="whitespace-nowrap rounded-full bg-amber-100 px-1.5 py-0.5 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300">{{ $allowComplimentary ? 'hoje: cortesia' : 'hoje grátis' }}</span>
                                    @endif
                                </p>
                            </div>

                            @if ($cell['state'] === 'included')
                                <span class="rounded-full bg-emerald-100 px-3 py-1 text-xs font-medium text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300">Incluso com PDV + Fiscal</span>
                            @elseif ($cell['state'] === 'follows_pdv')
                                <span class="text-xs text-neutral-500 dark:text-neutral-400">Sai junto com o PDV</span>
                            @elseif ($cell['state'] === 'follows_combo')
                                <span class="text-xs text-neutral-500 dark:text-neutral-400">Sai junto com o combo PDV + Fiscal</span>
                            @else
                                <fieldset class="inline-flex shrink-0 rounded-lg bg-zinc-100 p-1 dark:bg-zinc-900">
                                    <legend class="sr-only">{{ $column['label'] }} em {{ $branch['name'] }}</legend>
                                    @foreach ($options as $value => $label)
                                        <label class="cursor-pointer">
                                            <input type="radio" class="peer sr-only" value="{{ $value }}"
                                                   name="migration-{{ $branch['id'] }}-{{ $module }}"
                                                   wire:model.live="migrationGrid.{{ $branch['id'] }}.{{ $module }}">
                                            <span @class([
                                                'flex min-h-9 items-center rounded-md px-3 text-sm text-neutral-600 transition-colors peer-checked:font-semibold peer-checked:shadow-sm peer-focus-visible:ring-2 peer-focus-visible:ring-[#7A00A3] dark:text-neutral-300',
                                                'peer-checked:bg-[#7A00A3] peer-checked:text-white dark:peer-checked:text-white' => $value !== 'off',
                                                'peer-checked:bg-white peer-checked:text-red-600 dark:peer-checked:bg-zinc-700 dark:peer-checked:text-red-400' => $value === 'off',
                                            ])>{{ $label }}</span>
                                        </label>
                                    @endforeach
                                </fieldset>
                            @endif
                        </li>
                    @empty
                        <li class="py-3 text-sm text-neutral-500 dark:text-neutral-400">Nenhum módulo contratado.</li>
                    @endforelse
                </ul>

                @if ($missing !== [])
                    <p class="rounded-b-xl bg-neutral-50 px-4 py-2 text-xs text-neutral-500 dark:bg-zinc-700/40 dark:text-neutral-400">
                        Contrate depois em Módulos: {{ implode(', ', array_map(fn (array $column) => $short($column['label']), $missing)) }}.
                    </p>
                @endif
            </section>
        @endforeach

        {{ $extra }}
    </div>

    <aside aria-label="Resumo da nova mensalidade" class="space-y-4 rounded-xl border border-zinc-200 bg-neutral-50 p-4 lg:sticky lg:top-4 dark:border-zinc-700 dark:bg-zinc-900/50">
        <div aria-live="polite">
            <p class="text-xs font-medium uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Nova mensalidade</p>
            <p class="text-3xl font-bold text-neutral-900 dark:text-neutral-100">{{ $money($migration['total']) }}</p>
            <p class="text-xs text-neutral-500 dark:text-neutral-400">
                Hoje {{ $money($terms['current_amount']) }}
                @if ($difference !== 0.0)
                    · {{ $difference > 0 ? '+' : '−' }}{{ $money(abs($difference)) }}/mês
                @endif
            </p>
        </div>

        <dl class="space-y-1.5 border-t border-zinc-200 pt-3 text-sm dark:border-zinc-700">
            @foreach ($migration['lines'] as $line)
                <div class="flex justify-between gap-3">
                    <dt class="text-neutral-600 dark:text-neutral-300">{{ $short($line['label']) }}{{ $line['quantity'] > 1 ? ' × '.$line['quantity'] : '' }}</dt>
                    <dd class="whitespace-nowrap tabular-nums text-neutral-800 dark:text-neutral-100">{{ $money($line['total']) }}</dd>
                </div>
            @endforeach
        </dl>

        @if ($terms['path'] !== 'local_only' && $terms['next_due_date'])
            <p class="rounded-lg bg-emerald-50 px-3 py-2 text-xs text-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-300">
                Nada é cobrado hoje. A mensalidade de {{ $terms['next_due_date'] }} já vem no novo valor.
            </p>
        @endif

        @if ($migration['error'])
            <p role="alert" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-800 dark:bg-red-900/20 dark:text-red-400">{{ $migration['error'] }}</p>
        @endif

        {{ $slot }}
    </aside>
</div>
