{{-- Sugestão de tributação (M-Fiscal-2): prévia por campo, só grava depois de confirmar. --}}
<div class="space-y-3" data-test="tax-suggestions">
    <div class="flex flex-wrap items-center gap-3">
        <flux:button type="button" size="sm" icon="sparkles" wire:click="suggestTax" wire:loading.attr="disabled" wire:target="suggestTax">
            {{ $batch ? 'Sugerir para produtos sem NCM (até 20)' : 'Sugerir tributação' }}
        </flux:button>
        <span class="text-xs text-neutral-600 dark:text-neutral-400">Sugestão pelo código de barras, notas já autorizadas ou catálogo. Confira com a contabilidade.</span>
    </div>

    @error('tax')
        <p role="alert" class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
    @enderror

    @foreach ($taxPreview as $row)
        <div class="space-y-2 rounded-lg border border-neutral-200 p-3 dark:border-zinc-700" wire:key="tax-preview-{{ $loop->index }}">
            <p class="text-sm font-semibold text-neutral-900 dark:text-neutral-100">
                {{ $row['name'] }}
                <span class="font-normal text-neutral-600 dark:text-neutral-400">· confiança {{ ['low' => 'baixa', 'medium' => 'média', 'high' => 'alta'][$row['confidence']] ?? $row['confidence'] }}</span>
            </p>
            <p class="text-xs text-neutral-600 dark:text-neutral-400">{{ $row['reason'] }}</p>
            <table class="table-stack w-full text-left text-sm">
                <thead class="text-xs uppercase text-neutral-500 dark:text-neutral-400">
                    <tr><th class="py-1 pr-3">Campo</th><th class="py-1 pr-3">Atual</th><th class="py-1">Sugerido</th></tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                    @foreach ($row['fields'] as $key => $value)
                        <tr>
                            <td data-label="Campo" class="py-1 pr-3">{{ strtoupper(str_replace('_', ' ', $key)) }}</td>
                            <td data-label="Atual" class="py-1 pr-3">{{ $row['current'][$key] ?? '—' }}</td>
                            <td data-label="Sugerido" @class(['py-1', 'font-semibold' => ($row['current'][$key] ?? null) !== $value])>{{ $value }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endforeach

    @if ($taxPreview)
        <flux:button type="button" variant="primary" size="sm" wire:click="confirmTax" wire:confirm="{{ $batch ? 'Gravar a tributação sugerida nos produtos listados?' : 'Aplicar os campos sugeridos ao formulário?' }}">
            {{ $batch ? 'Salvar nos produtos' : 'Aplicar ao formulário' }}
        </flux:button>
    @endif
</div>
