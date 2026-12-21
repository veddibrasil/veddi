<div class="space-y-6">
    <x-admin.page-header
        title="Rateio de gorjetas"
        subtitle="Calcule e feche o repasse da taxa de serviço por atendente, turno ou peso por função."
    />

    @if (session('status'))
        <x-admin.alert type="success">{{ session('status') }}</x-admin.alert>
    @endif

    <div class="grid gap-6 lg:grid-cols-2">
        <div class="rounded-xl border border-zinc-200 bg-white p-5 space-y-4 dark:border-zinc-700 dark:bg-zinc-900">
            <h2 class="text-base font-semibold">Regra da filial</h2>
            @if ($branches->count() > 1)
                <flux:select wire:model.live="branchId" label="Filial">
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                    @endforeach
                </flux:select>
            @endif

            <flux:select wire:model="distributionMode" label="Modo de rateio">
                @foreach (\App\Models\ServiceChargePayoutRule::MODES as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </flux:select>

            <flux:input wire:model="houseRetentionPct" type="number" step="0.01" min="0" max="100" label="Retenção da casa (%)" />

            <div class="grid grid-cols-3 gap-3">
                <flux:input wire:model="weightGarcom" type="number" min="0" max="100" label="Peso Garçom" />
                <flux:input wire:model="weightCozinha" type="number" min="0" max="100" label="Peso Cozinha" />
                <flux:input wire:model="weightBar" type="number" min="0" max="100" label="Peso Bar" />
            </div>

            <flux:button variant="primary" wire:click="saveRule">Salvar regra</flux:button>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-5 space-y-4 dark:border-zinc-700 dark:bg-zinc-900">
            <h2 class="text-base font-semibold">Gerar acerto do período</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <flux:input wire:model.live="periodStart" type="datetime-local" label="Início" />
                <flux:input wire:model.live="periodEnd" type="datetime-local" label="Fim" />
            </div>

            @if ($preview)
                <div class="grid grid-cols-3 gap-3 rounded-lg bg-zinc-50 p-3 text-sm dark:bg-zinc-800/50">
                    <div>
                        <span class="text-xs text-zinc-500">Arrecadado</span>
                        <div class="num font-semibold">R$ {{ number_format($preview['total_collected_cents'] / 100, 2, ',', '.') }}</div>
                    </div>
                    <div>
                        <span class="text-xs text-zinc-500">Retido casa</span>
                        <div class="num font-semibold">R$ {{ number_format($preview['house_retained_cents'] / 100, 2, ',', '.') }}</div>
                    </div>
                    <div>
                        <span class="text-xs text-zinc-500">A distribuir</span>
                        <div class="num font-semibold text-emerald-600">R$ {{ number_format($preview['distributed_cents'] / 100, 2, ',', '.') }}</div>
                    </div>
                </div>
            @endif

            @if ($hasFinance)
                <flux:checkbox wire:model="postToFinance" label="Lançar contas a pagar no Financeiro ao fechar" />
            @endif

            <flux:button variant="primary" wire:click="generateSettlement">Gerar rascunho de acerto</flux:button>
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
                        <td class="px-4 py-3 num font-semibold" data-label="Distribuído">
                            R$ {{ number_format($settlement->distributed_cents / 100, 2, ',', '.') }}
                        </td>
                        <td class="px-4 py-3 text-xs" data-label="Participantes">
                            @foreach ($settlement->lines as $line)
                                <div>{{ $line->user?->name ?? 'Equipe' }} ({{ $line->role }}): <span class="num font-medium">R$ {{ number_format($line->finalAmountCents() / 100, 2, ',', '.') }}</span></div>
                            @endforeach
                        </td>
                        <td class="px-4 py-3" data-label="Status">
                            {{ $settlement->status === 'closed' ? 'Fechado' : 'Rascunho' }}
                        </td>
                        <td class="px-4 py-3 text-right" data-label="Ações">
                            @if ($settlement->status === 'draft')
                                <flux:button size="sm" variant="primary" wire:click="closeSettlement({{ $settlement->id }})">Fechar acerto</flux:button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-4 py-8 text-center text-zinc-500">Nenhum acerto gerado ainda.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
