{{-- Controle das filas e registro de impressão da filial (App\Livewire\Admin\Branches\PrintMonitor). Atualiza sozinho. --}}
<div class="space-y-6" wire:poll.15s.visible>
    <x-admin.form-card title="Computadores e filas">
        <p class="text-sm text-neutral-500 dark:text-neutral-400">Quem está imprimindo cada estação agora. Um computador aparece quando o PDV ou a fila da cozinha/bar está aberto nele.</p>

        @if ($notice)
            <p role="status" class="rounded-lg border border-green-200 bg-green-50 px-3 py-2 text-sm text-green-700 dark:border-green-700 dark:bg-green-900/30 dark:text-green-400">{{ $notice }}</p>
        @endif

        @if ($this->stations->isEmpty())
            <p class="text-sm text-neutral-500 dark:text-neutral-400">Nenhuma impressora ativa nesta filial.</p>
        @else
            <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                @foreach ($this->stations as $row)
                    @php($printer = $row['printer'])
                    <div wire:key="monitor-station-{{ $printer->id }}" class="rounded-lg border p-3 {{ $row['problem'] ? 'border-amber-300 bg-amber-50/60 dark:border-amber-700 dark:bg-amber-900/20' : 'border-neutral-200 dark:border-zinc-700' }}">
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <p class="font-medium text-neutral-900 dark:text-white">{{ ucfirst($printer->station) }}{{ $printer->name ? ' — '.$printer->name : '' }}</p>
                                <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                    {{ $printer->connection_type === 'usb' ? 'USB "'.$printer->printer_name.'"' : 'Rede '.$printer->ip_address.':'.$printer->port }}
                                </p>
                            </div>
                            @if ($row['pending'] > 0)
                                <flux:badge size="sm" color="amber">{{ $row['pending'] }} na fila</flux:badge>
                            @elseif ($row['online']->isNotEmpty())
                                <flux:badge size="sm" color="green">Imprimindo</flux:badge>
                            @else
                                <flux:badge size="sm" color="zinc">Sem computador</flux:badge>
                            @endif
                        </div>

                        <p class="mt-2 text-sm text-neutral-700 dark:text-neutral-300">
                            @if ($row['online']->isEmpty())
                                Nenhum computador ligado imprime esta estação.
                            @else
                                Imprime em:
                                @foreach ($row['online'] as $agent)
                                    <span class="font-mono text-xs">{{ $agent->shortId() }}</span>{{ $agent->user ? ' ('.$agent->user->name.')' : '' }}{{ $loop->last ? '' : ', ' }}
                                @endforeach
                            @endif
                        </p>

                        @if ($row['problem'])
                            <p class="mt-2 text-sm text-amber-800 dark:text-amber-300">{{ $row['problem'] }}</p>
                        @endif

                        @if ($canManage && $row['pending'] > 0)
                            <div class="mt-2">
                                <flux:button size="sm" variant="outline" wire:click="discardPending('{{ $printer->station }}')" wire:confirm="Descartar as vias paradas de {{ ucfirst($printer->station) }}? Elas não vão mais sair (dá para imprimir de novo pela lista abaixo).">
                                    Descartar vias paradas
                                </flux:button>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif

        @if ($this->agents->isNotEmpty())
            <div class="overflow-x-auto">
                <table class="table-stack w-full text-sm">
                    <thead class="text-left text-xs text-neutral-500 dark:text-neutral-400">
                        <tr>
                            <th class="py-2 pr-3 font-medium">Computador</th>
                            <th class="py-2 pr-3 font-medium">Usuário / tela</th>
                            <th class="py-2 pr-3 font-medium">Estações</th>
                            <th class="py-2 pr-3 font-medium">QZ Tray e impressoras</th>
                            <th class="py-2 font-medium">Visto</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($this->agents as $agent)
                            <tr wire:key="monitor-agent-{{ $agent->id }}">
                                <td class="py-2 pr-3" data-label="Computador">
                                    <span class="font-mono text-xs">{{ $agent->shortId() }}</span>
                                    @if ($agent->isOnline())
                                        <flux:badge size="sm" color="green">Ligado</flux:badge>
                                    @else
                                        <flux:badge size="sm" color="zinc">Fora</flux:badge>
                                    @endif
                                </td>
                                <td class="py-2 pr-3" data-label="Usuário / tela">{{ $agent->user?->name ?? '—' }}<span class="block text-xs text-neutral-500 dark:text-neutral-400">{{ $agent->page ?? '' }}</span></td>
                                <td class="py-2 pr-3" data-label="Estações">{{ $agent->stations ? collect($agent->stations)->map(fn ($s) => ucfirst($s))->join(', ') : 'Nenhuma (desligadas neste computador)' }}</td>
                                <td class="py-2 pr-3" data-label="QZ Tray e impressoras">
                                    @if ($agent->qz_connected === true)
                                        <span class="text-green-700 dark:text-green-400">QZ ok</span>
                                    @elseif ($agent->qz_connected === false)
                                        <span class="text-red-600 dark:text-red-400">QZ fechado</span>
                                    @else
                                        <span class="text-neutral-500">QZ não consultado</span>
                                    @endif
                                    @if ($agent->printers)
                                        <span class="block text-xs text-neutral-500 dark:text-neutral-400">{{ implode(', ', $agent->printers) }}</span>
                                    @endif
                                </td>
                                <td class="py-2 whitespace-nowrap" data-label="Visto">{{ $agent->last_seen_at?->format('d/m H:i:s') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-admin.form-card>

    <x-admin.form-card title="Registro de impressão">
        <p class="text-sm text-neutral-500 dark:text-neutral-400">Cada envio ao QZ Tray nesta filial: fila automática, botões de imprimir, nota fiscal e teste. <strong>Repetido</strong> = o mesmo pedido saiu de novo na mesma estação em menos de 30 min.</p>

        @if ($this->logs->isEmpty())
            <p class="text-sm text-neutral-500 dark:text-neutral-400">Nenhum envio registrado ainda. Os computadores começam a registrar depois de atualizar a página (F5).</p>
        @else
            <div class="overflow-x-auto">
                <table class="table-stack w-full text-sm">
                    <thead class="text-left text-xs text-neutral-500 dark:text-neutral-400">
                        <tr>
                            <th class="py-2 pr-3 font-medium">Quando</th>
                            <th class="py-2 pr-3 font-medium">Pedido</th>
                            <th class="py-2 pr-3 font-medium">Origem</th>
                            <th class="py-2 pr-3 font-medium">Estação / impressora</th>
                            <th class="py-2 pr-3 font-medium">Computador</th>
                            <th class="py-2 font-medium">Resultado</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($this->logs as $log)
                            <tr wire:key="monitor-log-{{ $log->id }}" @class(['bg-amber-50/70 dark:bg-amber-900/20' => $log->repeated])>
                                <td class="py-2 pr-3 whitespace-nowrap" data-label="Quando">{{ $log->created_at->format('d/m H:i:s') }}</td>
                                <td class="py-2 pr-3" data-label="Pedido">
                                    {{ $log->order?->order_number ?? ($log->order_id ? '#'.$log->order_id : '—') }}
                                    @if ($log->print_job_id)
                                        <span class="block text-xs text-neutral-500 dark:text-neutral-400">via {{ $log->print_job_id }}</span>
                                    @endif
                                </td>
                                <td class="py-2 pr-3" data-label="Origem">{{ $log->sourceLabel() }}</td>
                                <td class="py-2 pr-3" data-label="Estação / impressora">{{ $log->station ? ucfirst($log->station) : '—' }}<span class="block text-xs text-neutral-500 dark:text-neutral-400">{{ $log->printer }}</span></td>
                                <td class="py-2 pr-3" data-label="Computador"><span class="font-mono text-xs">{{ substr((string) $log->agent_id, 0, 8) }}</span>{{ $log->user ? ' · '.$log->user->name : '' }}</td>
                                <td class="py-2" data-label="Resultado">
                                    @if ($log->outcome === 'sent')
                                        <flux:badge size="sm" color="green">Enviado</flux:badge>
                                    @else
                                        <flux:badge size="sm" color="red">Falhou</flux:badge>
                                    @endif
                                    @if ($log->repeated)
                                        <flux:badge size="sm" color="amber">Repetido</flux:badge>
                                    @endif
                                    @if ($log->error)
                                        <span class="block text-xs text-red-600 dark:text-red-400">{{ $log->error }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-admin.form-card>
</div>
