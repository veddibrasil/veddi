{{-- Sugestão de tributação (M-Fiscal-2): prévia por campo, só grava depois de confirmar. --}}
@php
    $taxFieldLabels = \App\Support\Fiscal\ProductFiscalProfile::FIELDS;
    $confidenceMeta = [
        'high' => ['Alta', 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300'],
        'medium' => ['Média', 'bg-amber-50 text-amber-800 dark:bg-amber-900/30 dark:text-amber-300'],
        'low' => ['Baixa', 'bg-neutral-100 text-neutral-700 dark:bg-zinc-700 dark:text-neutral-200'],
    ];
    $selectedBatchCount = $batch ? count($taxSelectedIds ?? []) : count($taxPreview);
@endphp
<div class="space-y-3" data-test="tax-suggestions">
    <div class="flex flex-wrap items-center gap-3">
        <flux:button type="button" icon="sparkles" class="max-sm:min-h-11" wire:click="suggestTax" wire:loading.attr="disabled" wire:target="suggestTax">
            <span wire:loading.remove wire:target="suggestTax">{{ $batch ? 'Sugerir para produtos sem NCM (até 20)' : 'Sugerir tributação' }}</span>
            <span wire:loading wire:target="suggestTax">Consultando sugestões...</span>
        </flux:button>
        <span class="text-xs text-neutral-600 dark:text-neutral-400">Sugestão pelo código de barras, notas já autorizadas ou catálogo. Nada grava até você confirmar com a contabilidade.</span>
    </div>

    @error('tax')
        <p role="alert" class="text-sm text-red-600 dark:text-red-400">
            {{ $message }}
            @if (str_starts_with($message, 'Configure a tributação'))
                @if (($setupStep ?? null) !== null)
                    <a href="{{ route('admin.setup', array_filter(['passo' => 'fiscal', 'filial' => $setupBranchId ?? null])) }}" class="inline-flex min-h-6 items-center font-medium underline underline-offset-2">Abrir configuração fiscal</a>
                @else
                    <a href="{{ route('admin.fiscal.config') }}" wire:navigate class="inline-flex min-h-6 items-center font-medium underline underline-offset-2">Abrir configuração fiscal</a>
                @endif
            @endif
        </p>
    @enderror

    @if (! empty($taxNotice))
        <p role="status" aria-live="polite" class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:border-emerald-800 dark:bg-emerald-900/20 dark:text-emerald-300">{{ $taxNotice }}</p>
    @endif

    @if ($taxPreview)
        <p role="status" aria-live="polite" class="text-xs font-medium text-neutral-700 dark:text-neutral-300">
            {{ count($taxPreview) }} {{ count($taxPreview) === 1 ? 'sugestão pronta para revisão' : 'sugestões prontas para revisão' }}.@if ($batch) Marque os produtos que quer atualizar; sugestões de confiança baixa vêm desmarcadas.@endif
        </p>
    @endif

    @foreach ($taxPreview as $productKey => $row)
        @php
            [$confLabel, $confClass] = $confidenceMeta[$row['confidence']] ?? [$row['confidence'], 'bg-neutral-100 text-neutral-700 dark:bg-zinc-700 dark:text-neutral-200'];
        @endphp
        <div class="space-y-2 rounded-lg border border-neutral-200 p-3 dark:border-zinc-700" wire:key="tax-preview-{{ $productKey }}">
            <div class="flex flex-wrap items-center gap-2">
                @if ($batch)
                    <label class="inline-flex cursor-pointer items-center gap-2 text-sm font-semibold text-neutral-900 dark:text-neutral-100">
                        <input type="checkbox" wire:model.live="taxSelectedIds" value="{{ $productKey }}" class="size-4 rounded border-neutral-400 text-brand-500 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500 dark:border-zinc-500 dark:bg-zinc-800" />
                        <span>{{ $row['name'] ?: 'Produto' }}</span>
                    </label>
                @else
                    <p class="text-sm font-semibold text-neutral-900 dark:text-neutral-100">{{ $row['name'] ?: 'Produto atual' }}</p>
                @endif
                <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium {{ $confClass }}">Confiança {{ strtolower($confLabel) }}</span>
            </div>
            <p class="text-xs text-neutral-600 dark:text-neutral-400">{{ $row['reason'] }}</p>
            <table class="table-stack w-full text-left text-sm">
                <thead class="text-xs uppercase text-neutral-500 dark:text-neutral-400">
                    <tr><th class="py-1 pr-3">Campo</th><th class="py-1 pr-3">Atual</th><th class="py-1">Sugerido</th></tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($row['fields'] as $key => $value)
                        @php
                            $currentVal = $row['current'][$key] ?? null;
                            $hasCurrent = filled($currentVal);
                            $changed = ($currentVal ?? null) !== $value;
                        @endphp
                        <tr>
                            <td data-label="Campo" class="py-1 pr-3">{{ $taxFieldLabels[$key] ?? strtoupper(str_replace('_', ' ', $key)) }}</td>
                            <td data-label="Atual" class="py-1 pr-3 text-neutral-600 dark:text-neutral-400">{{ $hasCurrent ? $currentVal : '—' }}</td>
                            <td data-label="Sugerido" @class(['py-1', 'font-semibold text-neutral-900 dark:text-neutral-100' => $changed])>
                                {{ $value }}
                                @if ($changed)
                                    <span class="sr-only">(alterado)</span>
                                @endif
                                @if (! $batch && $hasCurrent && $changed)
                                    <span class="ml-1 inline-flex rounded bg-amber-100 px-1.5 py-0.5 text-[11px] font-medium text-amber-800 dark:bg-amber-900/40 dark:text-amber-200">sobrescreve</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endforeach

    @if ($taxPreview)
        <div class="flex flex-wrap items-center gap-2">
            <x-admin.button
                type="button"
                class="max-sm:min-h-11"
                wire:click="confirmTax"
                wire:loading.attr="disabled"
                wire:target="confirmTax"
                :disabled="$batch && $selectedBatchCount === 0"
                wire:confirm="{{ $batch ? 'Gravar a tributação sugerida nos '.$selectedBatchCount.' produto(s) selecionado(s) no cadastro geral?' : 'Aplicar os campos sugeridos ao formulário?' }}"
                data-confirm-title="{{ $batch ? 'Salvar tributação sugerida?' : 'Aplicar sugestão ao formulário?' }}"
                data-confirm-action="{{ $batch ? 'Salvar nos produtos' : 'Aplicar' }}"
            >
                <span wire:loading.remove wire:target="confirmTax">{{ $batch ? 'Salvar em '.$selectedBatchCount.' produto(s)' : 'Aplicar ao formulário' }}</span>
                <span wire:loading wire:target="confirmTax">Salvando...</span>
            </x-admin.button>
            <flux:button type="button" variant="ghost" class="max-sm:min-h-11" wire:click="dismissTaxPreview" wire:loading.attr="disabled" wire:target="confirmTax">
                Descartar prévia
            </flux:button>
        </div>
    @endif
</div>
