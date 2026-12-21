@php $roleLabels = ['garcom' => 'Garçom', 'cozinha' => 'Cozinha', 'bar' => 'Bar', 'caixa' => 'Caixa', 'entrega' => 'Entrega', 'branch_manager' => 'Gerente', 'company_admin' => 'Administrador']; @endphp
<div class="space-y-6">
    <x-admin.page-header
        title="Rateio de gorjetas"
        description="Calcule e feche o repasse da taxa de serviço por atendente, turno ou peso por função."
    />

    @if ($branches->count() > 1)
        <div class="max-w-sm" data-unsaved-ignore>
            <flux:select wire:model.live="branchId" label="Filial">
                @foreach ($branches as $b)
                    <option value="{{ $b->id }}">{{ $b->name }}</option>
                @endforeach
            </flux:select>
        </div>
    @endif

    @if (session('status'))
        <x-admin.alert type="success">{{ session('status') }}</x-admin.alert>
    @endif

    <div class="grid gap-6 lg:grid-cols-2">
        <div class="rounded-xl border border-zinc-200 bg-white p-5 space-y-4 dark:border-zinc-700 dark:bg-zinc-900">
            <h2 class="text-base font-semibold">Regra da filial</h2>
            <flux:select wire:model.live="distributionMode" label="Modo de rateio">
                @foreach (\App\Models\ServiceChargePayoutRule::MODES as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </flux:select>

            <flux:input wire:model="houseRetentionPct" type="number" step="0.01" min="0" max="100" label="Retenção da casa (%)" />

            <p class="text-xs text-zinc-600 dark:text-zinc-400">
                @if ($distributionMode === \App\Models\ServiceChargePayoutRule::MODE_BY_ATTENDANT)
                    Cada atendente recebe a taxa dos pedidos que lançou.
                @elseif ($distributionMode === \App\Models\ServiceChargePayoutRule::MODE_EQUAL_SHIFT)
                    Divide igualmente entre quem fez check-in no período (em Escalas da equipe) ou, sem check-in, entre os atendentes dos pedidos.
                @else
                    Cada função recebe a sua fatia; dentro da função, divide igualmente entre quem fez check-in.
                @endif
            </p>

            @if ($distributionMode === \App\Models\ServiceChargePayoutRule::MODE_WEIGHTED_ROLE)
                <div class="grid grid-cols-3 gap-3">
                    <flux:input wire:model="weightGarcom" type="number" min="0" max="100" label="Peso Garçom" />
                    <flux:input wire:model="weightCozinha" type="number" min="0" max="100" label="Peso Cozinha" />
                    <flux:input wire:model="weightBar" type="number" min="0" max="100" label="Peso Bar" />
                </div>
            @endif

            <x-admin.button wire:click="saveRule" wire:loading.attr="disabled" wire:target="saveRule">Salvar regra</x-admin.button>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-5 space-y-4 dark:border-zinc-700 dark:bg-zinc-900">
            <h2 class="text-base font-semibold">Gerar acerto do período</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <flux:input wire:model.live="periodStart" type="datetime-local" label="Início" />
                <flux:input wire:model.live="periodEnd" type="datetime-local" label="Fim" />
            </div>

            @if ($preview)
                @if ($preview['orders_count'] === 0)
                    <p class="rounded-lg bg-zinc-50 p-3 text-sm text-zinc-600 dark:bg-zinc-800/50 dark:text-zinc-300">Nenhum pedido com taxa de serviço neste período. Ajuste as datas ou ative a taxa em Filiais &gt; Taxa de serviço.</p>
                @else
                    <div class="grid grid-cols-3 gap-3 rounded-lg bg-zinc-50 p-3 text-sm dark:bg-zinc-800/50">
                        <div>
                            <span class="text-xs text-zinc-600 dark:text-zinc-400">Arrecadado</span>
                            <div class="num font-semibold">R$ {{ number_format($preview['total_collected_cents'] / 100, 2, ',', '.') }}</div>
                        </div>
                        <div>
                            <span class="text-xs text-zinc-600 dark:text-zinc-400">Retido casa</span>
                            <div class="num font-semibold">R$ {{ number_format($preview['house_retained_cents'] / 100, 2, ',', '.') }}</div>
                        </div>
                        <div>
                            <span class="text-xs text-zinc-600 dark:text-zinc-400">A distribuir</span>
                            <div class="num font-semibold text-emerald-700 dark:text-emerald-400">R$ {{ number_format($preview['distributed_cents'] / 100, 2, ',', '.') }}</div>
                        </div>
                    </div>
                    @if (! empty($preview['lines']))
                        <ul class="divide-y divide-zinc-200 rounded-lg border border-zinc-200 text-sm dark:divide-zinc-700 dark:border-zinc-700" aria-label="Prévia por pessoa">
                            @foreach ($preview['lines'] as $line)
                                <li class="flex items-center justify-between gap-3 px-3 py-2">
                                    <span class="min-w-0 truncate">{{ $line['user_name'] }} <span class="text-xs text-zinc-600 dark:text-zinc-400">({{ $roleLabels[$line['role']] ?? $line['role'] }})</span></span>
                                    <span class="num shrink-0 font-semibold">R$ {{ number_format($line['amount_cents'] / 100, 2, ',', '.') }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @endif
            @endif

            @error('periodStart') <p role="alert" class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            @error('periodEnd') <p role="alert" class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror

            @if ($hasFinance)
                <flux:checkbox wire:model="postToFinance" label="Lançar contas a pagar no Financeiro ao fechar" />
            @endif

            <x-admin.button wire:click="generateSettlement" wire:loading.attr="disabled" wire:target="generateSettlement" :disabled="! $preview || $preview['orders_count'] === 0">Gerar rascunho de acerto</x-admin.button>
        </div>
    </div>

    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <table class="table-stack w-full text-left text-sm">
            <thead class="border-b border-zinc-200 bg-zinc-50 text-xs uppercase text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800/50">
                <tr>
                    <th class="px-4 py-3">Período</th>
                    <th class="px-4 py-3">Distribuído</th>
                    <th class="px-4 py-3">Participantes</th>
                    <th class="px-4 py-3">Status</th>
                    <th class="px-4 py-3 text-right">Ações</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                @forelse ($settlements as $settlement)
                    <tr>
                        <td class="px-4 py-3" data-label="Período">
                            {{ $settlement->period_start?->format('d/m H:i') }} — {{ $settlement->period_end?->format('d/m H:i') }}
                        </td>
                        @php $finalTotal = $settlement->lines->sum(fn ($l) => $l->finalAmountCents()); @endphp
                        <td class="px-4 py-3 num font-semibold" data-label="Distribuído">
                            R$ {{ number_format($finalTotal / 100, 2, ',', '.') }}
                            @if ($finalTotal !== (int) $settlement->distributed_cents)
                                <div class="text-xs font-normal text-zinc-600 dark:text-zinc-400">Calculado: R$ {{ number_format($settlement->distributed_cents / 100, 2, ',', '.') }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-xs" data-label="Participantes">
                            @foreach ($settlement->lines as $line)
                                <div wire:key="line-{{ $line->id }}" class="py-0.5">
                                    <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                        <span>{{ $line->user?->name ?? 'Equipe' }} ({{ $roleLabels[$line->role] ?? $line->role }}): <span class="num font-medium">R$ {{ number_format($line->finalAmountCents() / 100, 2, ',', '.') }}</span></span>
                                        @if ($settlement->status === 'draft' && $adjustLineId !== $line->id)
                                            <button type="button" class="inline-flex min-h-8 items-center font-medium text-brand-700 underline-offset-2 hover:underline dark:text-brand-300 max-sm:min-h-11" wire:click="startAdjust({{ $line->id }})" aria-label="Ajustar valor de {{ $line->user?->name ?? 'Equipe' }}">Ajustar</button>
                                        @endif
                                    </div>
                                    @if ($line->adjusted_cents !== 0)
                                        <div class="text-zinc-600 dark:text-zinc-400">
                                            Ajuste de {{ $line->adjusted_cents > 0 ? '+' : '−' }}R$ {{ number_format(abs($line->adjusted_cents) / 100, 2, ',', '.') }}
                                            (calculado R$ {{ number_format($line->amount_cents / 100, 2, ',', '.') }}): {{ $line->adjustment_reason }}
                                        </div>
                                    @endif
                                    @if ($adjustLineId === $line->id)
                                        <form wire:submit="saveAdjust" class="mt-2 space-y-2 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                                            <flux:input wire:model="adjustAmount" label="Ajuste em R$ (use − para reduzir)" inputmode="decimal" placeholder="Ex.: 5,00 ou -5,00" />
                                            <flux:input wire:model="adjustReason" label="Motivo" maxlength="255" />
                                            <div class="flex flex-wrap gap-2">
                                                <flux:button type="submit" size="sm" variant="primary" class="max-sm:min-h-11" wire:loading.attr="disabled" wire:target="saveAdjust">Salvar ajuste</flux:button>
                                                <flux:button type="button" size="sm" variant="ghost" class="max-sm:min-h-11" wire:click="cancelAdjust">Cancelar</flux:button>
                                            </div>
                                        </form>
                                    @endif
                                </div>
                            @endforeach
                        </td>
                        <td class="px-4 py-3" data-label="Status">
                            {{ $settlement->status === 'closed' ? 'Fechado' : 'Rascunho' }}
                        </td>
                        <td class="px-4 py-3 text-right" data-label="Ações">
                            @if ($settlement->status === 'draft')
                                <div class="flex flex-wrap items-center justify-end gap-2">
                                    <flux:button size="sm" variant="ghost" class="max-sm:min-h-11" wire:click="discardDraft({{ $settlement->id }})" wire:confirm="Descartar este rascunho?">Descartar</flux:button>
                                    <flux:button size="sm" variant="primary" class="max-sm:min-h-11" wire:click="closeSettlement({{ $settlement->id }})" wire:confirm="Fechar o acerto? Depois de fechado ele não pode ser alterado e o período não pode ser repartido de novo.">Fechar acerto</flux:button>
                                </div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-4 py-8 text-center text-zinc-600 dark:text-zinc-400">Nenhum acerto gerado ainda. Escolha o período acima e gere o primeiro rascunho.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
