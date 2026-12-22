@php
    use App\Support\Money;
    $fmt = fn ($v) => Money::format(Money::toCents($v));
    $labels = ['irpj' => 'IRPJ', 'csll' => 'CSLL', 'cofins' => 'Cofins', 'pis' => 'PIS', 'cpp' => 'CPP', 'icms' => 'ICMS', 'icms_notes' => 'sendo das notas', 'cbs' => 'CBS', 'ibs' => 'IBS', 'das_mei' => 'DAS-MEI', 'quarterly' => 'IRPJ/CSLL do trimestre'];
@endphp
<div class="space-y-4">
    <x-admin.page-header title="Impostos" description="Estimativa do imposto do mês por CNPJ, para provisionar o caixa." />

    <x-admin.finance-nav current="taxes" />

    <x-admin.flash-status />

    <x-admin.alert variant="warning">Estimativa para planejamento, não é apuração. O sistema não gera guia nem transmite declaração. Confirme os valores com seu contador.</x-admin.alert>

    @if ($canEdit || auth()->user()->hasPermission('finance.manage', app('current.company')))
        <x-admin.button icon="arrow-path" wire:click="recalculate">Recalcular</x-admin.button>
    @endif

    @foreach ($profileModels as $profile)
        @php $rows = $estimates->get($profile->id, collect()); @endphp
        <x-admin.form-card padding="p-4 space-y-4" wire:key="profile-{{ $profile->id }}">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <div>
                    <h2 class="font-medium">{{ $profile->name ?: 'Perfil' }} <span class="text-sm text-zinc-600 dark:text-zinc-300">CNPJ raiz {{ $profile->cnpj_root }}</span></h2>
                    <p class="text-xs text-zinc-600 dark:text-zinc-300">Filiais: {{ $profile->branches->pluck('name')->join(', ') ?: 'nenhuma' }}</p>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                <flux:select wire:model.live="profiles.{{ $profile->id }}.regime" label="Regime" :disabled="! $canEdit">
                    @foreach ($regimes as $key => $label)
                        <flux:select.option value="{{ $key }}">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="profiles.{{ $profile->id }}.annex" label="{{ ($profiles[$profile->id]['regime'] ?? '') === 'mei' ? 'Atividade' : 'Anexo' }}" :disabled="! $canEdit">
                    @if (($profiles[$profile->id]['regime'] ?? '') === 'mei')
                        <flux:select.option value="I">Comércio</flux:select.option>
                        <flux:select.option value="IS">Comércio e serviços</flux:select.option>
                    @else
                        <flux:select.option value="I">Anexo I (comércio, restaurantes)</flux:select.option>
                    @endif
                </flux:select>
                <flux:input wire:model="profiles.{{ $profile->id }}.opening" type="month" label="Início da atividade" :disabled="! $canEdit" />
                <flux:input wire:model="profiles.{{ $profile->id }}.state" label="UF" maxlength="2" :disabled="! $canEdit" />
                <flux:input wire:model="profiles.{{ $profile->id }}.icms" label="ICMS padrão (%)" inputmode="decimal" placeholder="Presumido" :disabled="! $canEdit" />
            </div>
            @if (($profiles[$profile->id]['regime'] ?? '') === 'simples')
                <flux:checkbox wire:model="profiles.{{ $profile->id }}.ibs_outside" label="Recolho CBS e IBS fora do DAS (opção feita em setembro de 2026, vale a partir de 01/2027)" :disabled="! $canEdit" />
            @endif
            @if (in_array($profiles[$profile->id]['regime'] ?? '', ['presumido', 'real'], true) && now()->gte('2027-01-01'))
                <x-admin.alert variant="warning">Lucro Presumido e Real não são estimados a partir de 01/2027: o regime muda com a reforma tributária e o sistema ainda não calcula. Use a apuração do seu contador.</x-admin.alert>
            @endif
            @error("profiles.{$profile->id}.*") <p class="text-sm text-red-600">{{ $message }}</p> @enderror
            @if ($canEdit)
                <flux:button size="sm" wire:click="saveProfile({{ $profile->id }})">Salvar perfil</flux:button>
            @endif

            @if ($rows->isEmpty())
                <p class="text-sm text-zinc-600 dark:text-zinc-300">Nenhuma estimativa ainda. Clique em Recalcular.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="table-stack min-w-full divide-y divide-neutral-200 dark:divide-zinc-700">
                        <thead class="bg-neutral-50 dark:bg-zinc-700/50">
                            <tr class="text-xs font-medium text-neutral-600 dark:text-neutral-300 uppercase tracking-wide">
                                <th class="px-3 py-2 text-left">Mês</th>
                                <th class="px-3 py-2 text-right">Receita</th>
                                <th class="px-3 py-2 text-right">RBT12</th>
                                <th class="px-3 py-2 text-left">Faixa</th>
                                <th class="px-3 py-2 text-right">Estimado</th>
                                <th class="px-3 py-2 text-right">Pago</th>
                                <th class="px-3 py-2 text-left">Detalhe</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                            @foreach ($rows as $e)
                                <tr wire:key="est-{{ $e->id }}" class="align-top">
                                    <td data-label="Mês" class="px-3 py-2 text-sm whitespace-nowrap">{{ $e->month->format('m/Y') }}</td>
                                    <td data-label="Receita" class="px-3 py-2 text-sm text-right whitespace-nowrap">{{ $fmt($e->revenue) }}</td>
                                    <td data-label="RBT12" class="px-3 py-2 text-sm text-right whitespace-nowrap">{{ $profile->regime === 'simples' ? $fmt($e->rbt12) : '-' }}</td>
                                    <td data-label="Faixa" class="px-3 py-2 text-sm whitespace-nowrap">
                                        @if ($e->bracket) {{ $e->bracket }}ª · {{ number_format((float) $e->effective_rate * 100, 2, ',', '.') }}% @else - @endif
                                    </td>
                                    <td data-label="Estimado" class="px-3 py-2 text-sm text-right whitespace-nowrap font-medium">{{ $fmt($e->estimated_amount) }}</td>
                                    <td data-label="Pago" class="px-3 py-2 text-sm text-right whitespace-nowrap">{{ $e->paid_amount !== null && (float) $e->paid_amount > 0 ? $fmt($e->paid_amount) : '-' }}</td>
                                    <td data-label="Detalhe" class="px-3 py-2 text-xs text-neutral-600 dark:text-neutral-400">
                                        @foreach ((array) $e->breakdown as $tax => $cents)
                                            @if (isset($labels[$tax]) && $cents > 0)<span class="mr-2 whitespace-nowrap">{{ $labels[$tax] }} {{ Money::format((int) $cents) }}</span>@endif
                                        @endforeach
                                        @php
                                            $meiLimit = (int) ($e->breakdown['annual_limit'] ?? 0);
                                            $meiUsed = (int) ($e->breakdown['year_revenue'] ?? 0);
                                            $meiPct = $meiLimit > 0 ? round($meiUsed * 100 / $meiLimit, 1) : null;
                                        @endphp
                                        @if ($meiPct !== null)
                                            <div class="mt-1 max-w-xs" role="img" aria-label="Limite anual do MEI usado: {{ number_format($meiPct, 1, ',', '.') }}%">
                                                <div class="flex justify-between text-neutral-600 dark:text-neutral-300">
                                                    <span>Limite anual do MEI</span>
                                                    <span>{{ Money::format($meiUsed) }} de {{ Money::format($meiLimit) }} ({{ number_format($meiPct, 1, ',', '.') }}%)</span>
                                                </div>
                                                <div class="mt-1 h-1.5 rounded-full bg-neutral-200 dark:bg-zinc-700 overflow-hidden">
                                                    <div class="h-full rounded-full {{ $meiPct > 100 ? 'bg-red-500' : ($meiPct >= 80 ? 'bg-amber-500' : 'bg-emerald-500') }}" style="width: {{ min(100, $meiPct) }}%"></div>
                                                </div>
                                            </div>
                                        @endif
                                        @foreach ((array) $e->warnings as $warning)
                                            <span class="block text-amber-700 dark:text-amber-400">{{ $warning }}</span>
                                        @endforeach
                                        @if ($e->table_version)<span class="block text-neutral-400">Tabela {{ $e->table_version }}</span>@endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-admin.form-card>
    @endforeach

    @if ($canEdit)
        <x-admin.form-card title="Opções" padding="p-4 space-y-3">
            <flux:checkbox wire:model="provision" label="Provisionar o imposto como conta a pagar (vence dia 20 do mês seguinte)" />
            <flux:checkbox wire:model="excludeServiceFee" label="Tirar a taxa de serviço da receita (só se repassada integralmente aos funcionários)" />
            <flux:checkbox wire:model="segregateMonophasic" label="Separar a receita de bebidas frias monofásicas (vale só até 12/2026)" />
            <p class="text-xs text-zinc-600 dark:text-zinc-300">Desligado por padrão: o imposto estimado fica maior, nunca menor. Ligue só depois de confirmar com seu contador que a empresa é varejista (75% da receita a consumidor final) e que as bebidas estão na lista da Lei 13.097/2015. Taxa de serviço não repassada integralmente aos funcionários conta como receita.</p>
            <flux:button size="sm" wire:click="saveOptions">Salvar opções</flux:button>
        </x-admin.form-card>

        <x-admin.form-card title="Histórico de receita" padding="p-4 space-y-3">
            <p class="text-sm text-zinc-600 dark:text-zinc-300">Receita dos meses antes do Veddi (ou que o Veddi não viu). O Simples soma os 12 meses anteriores; mês com histórico usa este valor no lugar das vendas do sistema.</p>
            <div class="grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
                <flux:select wire:model="histProfileId" label="Perfil">
                    <flux:select.option value="">Escolha</flux:select.option>
                    @foreach ($profileModels as $profile)
                        <flux:select.option value="{{ $profile->id }}">{{ $profile->name ?: $profile->cnpj_root }} ({{ $profile->cnpj_root }})</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="histMonth" type="month" label="Mês" />
                <flux:input wire:model="histAmount" label="Receita bruta (R$)" inputmode="decimal" placeholder="0,00" />
                <flux:button wire:click="addHistory">Registrar</flux:button>
            </div>
            @error('histProfileId') <p class="text-sm text-red-600">Escolha o perfil.</p> @enderror
            @error('histMonth') <p role="alert" class="text-sm text-red-700 dark:text-red-300">Informe um mês válido.</p> @enderror
            @error('histAmount') <p class="text-sm text-red-600">{{ $message }}</p> @enderror

            <div class="border-t border-neutral-100 dark:border-zinc-700 pt-3 space-y-2">
                <p class="text-sm font-semibold">Importar vários meses por CSV</p>
                <p class="text-xs text-zinc-600 dark:text-zinc-300">Duas colunas por linha: mês (MM/AAAA ou AAAA-MM) e receita bruta. Cabeçalho é opcional; separador ; , ou tabulação. Mês já registrado é atualizado.</p>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
                    <flux:select wire:model="csvProfileId" label="Perfil">
                        <flux:select.option value="">Escolha</flux:select.option>
                        @foreach ($profileModels as $profile)
                            <flux:select.option value="{{ $profile->id }}">{{ $profile->name ?: $profile->cnpj_root }} ({{ $profile->cnpj_root }})</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input type="file" class="w-full min-w-0 max-w-full" wire:model="csvUpload" accept=".csv,.txt" label="Arquivo (até 512 KB)" />
                    <flux:button wire:click="importHistoryCsv" wire:loading.attr="disabled" wire:target="csvUpload,importHistoryCsv">Importar</flux:button>
                </div>
                @error('csvProfileId') <p class="text-sm text-red-600">Escolha o perfil.</p> @enderror
                @error('csvUpload') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                @if ($csvErrors)
                    <ul class="text-xs text-amber-700 dark:text-amber-400 list-disc pl-4">
                        @foreach (array_slice($csvErrors, 0, 10) as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>

            @if ($history->isNotEmpty())
                <ul class="divide-y divide-neutral-100 dark:divide-zinc-700 text-sm">
                    @foreach ($history as $row)
                        <li class="flex items-center justify-between py-1.5" wire:key="hist-{{ $row->id }}">
                            <span>{{ $row->month->format('m/Y') }} · raiz {{ $row->cnpj_root }}</span>
                            <span class="flex items-center gap-3">{{ $fmt($row->amount) }}
                                <button type="button" class="text-red-600 hover:underline" wire:click="removeHistory({{ $row->id }})" wire:confirm="Remover este mês do histórico?">Remover</button>
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-admin.form-card>
    @endif
</div>
