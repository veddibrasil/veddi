@php
    $roleLabels = [
        'garcom' => 'Garçom',
        'cozinha' => 'Cozinha',
        'bar' => 'Bar',
        'caixa' => 'Caixa',
        'entrega' => 'Entrega',
        'branch_manager' => 'Gerente',
        'company_admin' => 'Administrador',
    ];

    $formatFee = static function (string $type, float|string $value): string {
        $num = (float) str_replace(',', '.', (string) $value);

        return $type === 'percent'
            ? rtrim(rtrim(number_format($num, 2, ',', '.'), '0'), ',').'%'
            : 'R$ '.number_format($num, 2, ',', '.');
    };

    $savedServiceEnabled = (bool) ($savedCharge?->service_fee_enabled ?? false);
    $savedServiceType = (string) ($savedCharge?->service_fee_type ?? 'percent');
    $savedServiceValue = (float) ($savedCharge?->service_fee_value ?? 0);
    $savedCouvertEnabled = (bool) ($savedCharge?->couvert_enabled ?? false);
    $savedCouvertType = (string) ($savedCharge?->couvert_type ?? 'fixed');
    $savedCouvertValue = (float) ($savedCharge?->couvert_value ?? 0);
@endphp
<div class="space-y-6">
    <x-admin.unsaved-guard
        :save="['saveCharges', 'saveRule']"
        :ignore="['branchId', 'periodStart', 'periodEnd', 'postToFinance', 'adjustLineId', 'adjustAmount', 'adjustReason']"
    />

    <x-admin.page-header
        :title="$pageTitle"
        :description="$splitFeatureEnabled
            ? 'Configure a taxa de serviço e o couvert cobrados no PDV e faça o rateio da taxa de serviço entre a equipe.'
            : 'Configure a taxa de serviço e o couvert cobrados nos pedidos do PDV desta filial.'"
    >
        @if ($branch && $canViewBranch)
            <x-slot:actions>
                <flux:button size="sm" variant="ghost" icon="building-storefront" class="max-sm:min-h-11" :href="route('admin.branches.edit', $branch)" wire:navigate>
                    Configurações da filial
                </flux:button>
            </x-slot:actions>
        @endif
    </x-admin.page-header>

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

    @if (! $branch)
        <div class="rounded-xl border border-zinc-200 bg-white p-6 text-sm text-zinc-600 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300">
            Nenhuma filial ativa disponível para configurar taxa de serviço ou rateio.
        </div>
    @else
        <section aria-labelledby="charges-heading" class="rounded-xl border border-zinc-200 bg-white p-5 space-y-5 dark:border-zinc-700 dark:bg-zinc-900">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="space-y-1">
                    <h2 id="charges-heading" class="text-base font-semibold text-zinc-900 dark:text-zinc-100">
                        Cobrança no PDV — {{ $branch->name }}
                    </h2>
                    <p class="text-sm text-zinc-600 dark:text-zinc-400">
                        Somadas aos pedidos do PDV (balcão, retirada e mesas) desta filial. Não afetam o cardápio público nem o totem.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <span class="inline-flex items-center rounded-full px-2.5 py-1 font-medium {{ $savedServiceEnabled ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300' }}">
                        Taxa de serviço: {{ $savedServiceEnabled ? $formatFee($savedServiceType, $savedServiceValue) : 'Desativada' }}
                    </span>
                    <span class="inline-flex items-center rounded-full px-2.5 py-1 font-medium {{ $savedCouvertEnabled ? 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300' : 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300' }}">
                        Couvert: {{ $savedCouvertEnabled ? $formatFee($savedCouvertType, $savedCouvertValue) : 'Desativado' }}
                    </span>
                </div>
            </div>

            @if ($canEditCharges)
                <div class="grid gap-5 lg:grid-cols-2">
                    <fieldset class="min-w-0 rounded-lg border border-zinc-200 p-4 space-y-4 dark:border-zinc-700">
                        <legend class="sr-only">Taxa de serviço</legend>
                        <div class="space-y-1">
                            <h3 class="text-sm font-semibold text-zinc-900 dark:text-zinc-100">Taxa de serviço (gorjeta)</h3>
                            <p class="text-xs text-zinc-600 dark:text-zinc-400">Valor arrecadado aqui alimenta o rateio da equipe abaixo.</p>
                        </div>

                        <flux:checkbox wire:model.live="service_fee_enabled" label="Cobrar taxa de serviço" />

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <flux:select wire:model.live="service_fee_type" label="Tipo" aria-label="Tipo da taxa de serviço">
                                    <option value="percent">Percentual (%)</option>
                                    <option value="fixed">Valor fixo (R$)</option>
                                </flux:select>
                            </div>
                            <div>
                                <flux:input
                                    wire:model="service_fee_value"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    :max="$service_fee_type === 'percent' ? 100 : 100000"
                                    label="{{ $service_fee_type === 'percent' ? 'Percentual (%)' : 'Valor (R$)' }}"
                                    aria-label="{{ $service_fee_type === 'percent' ? 'Percentual da taxa de serviço' : 'Valor da taxa de serviço em reais' }}"
                                    placeholder="{{ $service_fee_type === 'percent' ? 'Ex: 10' : 'Ex: 5,00' }}"
                                />
                            </div>
                        </div>
                    </fieldset>

                    <fieldset class="min-w-0 rounded-lg border border-zinc-200 p-4 space-y-4 dark:border-zinc-700">
                        <legend class="sr-only">Couvert artístico</legend>
                        <div class="space-y-1">
                            <h3 class="text-sm font-semibold text-zinc-900 dark:text-zinc-100">Couvert artístico</h3>
                            <p class="text-xs text-zinc-600 dark:text-zinc-400">Cobrança separada no PDV — <strong>não entra no rateio de gorjetas</strong>.</p>
                        </div>

                        <flux:checkbox wire:model.live="couvert_enabled" label="Cobrar couvert artístico" />

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <flux:select wire:model.live="couvert_type" label="Tipo" aria-label="Tipo do couvert">
                                    <option value="fixed">Valor fixo (R$)</option>
                                    <option value="percent">Percentual (%)</option>
                                </flux:select>
                            </div>
                            <div>
                                <flux:input
                                    wire:model="couvert_value"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    :max="$couvert_type === 'percent' ? 100 : 100000"
                                    label="{{ $couvert_type === 'percent' ? 'Percentual (%)' : 'Valor (R$)' }}"
                                    aria-label="{{ $couvert_type === 'percent' ? 'Percentual do couvert artístico' : 'Valor do couvert artístico em reais' }}"
                                    placeholder="{{ $couvert_type === 'percent' ? 'Ex: 10' : 'Ex: 5,00' }}"
                                />
                            </div>
                        </div>
                    </fieldset>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
                    <p class="text-xs text-zinc-600 dark:text-zinc-400">
                        No fechamento no PDV, o operador ainda pode remover a taxa de serviço ou o couvert de um pedido específico.
                    </p>
                    <x-admin.button wire:click="saveCharges" wire:loading.attr="disabled" wire:target="saveCharges" class="max-sm:w-full max-sm:min-h-11">
                        Salvar cobrança
                    </x-admin.button>
                </div>
            @else
                <p class="rounded-lg bg-zinc-50 px-3.5 py-2.5 text-sm text-zinc-600 dark:bg-zinc-800/50 dark:text-zinc-300">
                    @if (! $branch->hasModule('pdv'))
                        O módulo PDV não está ativo nesta filial.
                    @else
                        Somente leitura — apenas quem tem permissão para editar filiais pode alterar a cobrança da taxa de serviço e do couvert. Couvert artístico não entra no rateio.
                    @endif
                </p>
            @endif
        </section>
    @endif

    @if ($branch && $splitEnabled)
        <section aria-labelledby="split-heading" class="space-y-4">
            <div class="space-y-1">
                <h2 id="split-heading" class="text-base font-semibold text-zinc-900 dark:text-zinc-100">Rateio da taxa de serviço</h2>
                <p class="text-sm text-zinc-600 dark:text-zinc-400">
                    Distribui apenas a taxa de serviço arrecadada nos pedidos confirmados do período (couvert artístico não entra no rateio).
                </p>
            </div>

            <div class="grid gap-6 lg:grid-cols-2">
                <div class="rounded-xl border border-zinc-200 bg-white p-5 space-y-4 dark:border-zinc-700 dark:bg-zinc-900">
                    <h3 class="text-base font-semibold">Regra de rateio da filial</h3>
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

                    <x-admin.button wire:click="saveRule" wire:loading.attr="disabled" wire:target="saveRule" class="max-sm:w-full max-sm:min-h-11">Salvar regra</x-admin.button>
                </div>

                <div class="rounded-xl border border-zinc-200 bg-white p-5 space-y-4 dark:border-zinc-700 dark:bg-zinc-900" data-unsaved-ignore>
                    <h3 class="text-base font-semibold">Gerar acerto do período</h3>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <flux:input wire:model.live="periodStart" type="datetime-local" label="Início" />
                        <flux:input wire:model.live="periodEnd" type="datetime-local" label="Fim" />
                    </div>

                    @if ($preview)
                        @if ($preview['orders_count'] === 0)
                            <p class="rounded-lg bg-zinc-50 p-3 text-sm text-zinc-600 dark:bg-zinc-800/50 dark:text-zinc-300">
                                @if (! $savedServiceEnabled)
                                    @if ($canEditCharges)
                                        A taxa de serviço está desativada nesta filial. Ative em <strong>Cobrança no PDV</strong> acima para passar a cobrar e ratear.
                                    @else
                                        A taxa de serviço está desativada nesta filial. Peça a um administrador para ativá-la ou ajuste as datas para consultar períodos anteriores.
                                    @endif
                                @else
                                    Nenhum pedido com taxa de serviço neste período. Ajuste as datas para consultar outro intervalo.
                                @endif
                            </p>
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

                    @if ($canPostToFinance)
                        <flux:checkbox wire:model="postToFinance" label="Lançar contas a pagar no Financeiro ao fechar" />
                    @endif

                    <x-admin.button wire:click="generateSettlement" wire:loading.attr="disabled" wire:target="generateSettlement" :disabled="! $preview || $preview['orders_count'] === 0" class="max-sm:w-full max-sm:min-h-11">Gerar rascunho de acerto</x-admin.button>
                </div>
            </div>

            <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900" data-unsaved-ignore>
                <table class="table-stack w-full text-left text-sm">
                    <caption class="sr-only">Acertos de taxa de serviço</caption>
                    <thead class="border-b border-zinc-200 bg-zinc-50 text-xs uppercase text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-zinc-400">
                        <tr>
                            <th scope="col" class="px-4 py-3">Período</th>
                            <th scope="col" class="px-4 py-3">Distribuído</th>
                            <th scope="col" class="px-4 py-3">Participantes</th>
                            <th scope="col" class="px-4 py-3">Status</th>
                            <th scope="col" class="px-4 py-3 text-right">Ações</th>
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
                                                    <button type="button" class="inline-flex min-h-8 items-center rounded px-1.5 font-medium text-brand-700 underline-offset-2 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-500 dark:text-brand-300 max-sm:min-h-11" wire:click="startAdjust({{ $line->id }})" aria-label="Ajustar valor de {{ $line->user?->name ?? 'Equipe' }}">Ajustar</button>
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
        </section>
    @endif
</div>
