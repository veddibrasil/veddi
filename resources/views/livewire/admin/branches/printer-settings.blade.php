<div class="w-full space-y-6">
    <x-admin.unsaved-guard :save="['save', 'resetForm', 'edit']" />

    <x-admin.page-header
        :title="'Impressoras — '.$branch->name" description="Impressoras de cupom desta filial, por setor." />

    <x-admin.branch-nav :branch="$branch" current="printer" />

    <x-admin.flash-status />


    <x-admin.form-card title="Como instalar e configurar o QZ Tray">
        <p class="text-sm text-neutral-600 dark:text-neutral-300">
            O QZ Tray é o programa que roda no computador do caixa e conecta o navegador
            à impressora física — sem ele instalado e aberto, nenhuma impressão (rede ou
            USB) funciona, mesmo com a impressora corretamente cadastrada abaixo.
        </p>

        <ol class="list-decimal list-inside text-sm text-neutral-600 dark:text-neutral-300 space-y-2 pt-1">
            <li>
                No computador do caixa, baixe e instale o QZ Tray em
                <a href="https://qz.io/download/" target="_blank" rel="noopener"
                    class="tap text-amber-700 underline dark:text-amber-400">qz.io/download</a>.
            </li>
            <li>
                Abra o QZ Tray (ícone fica na bandeja do sistema, perto do relógio) antes de
                usar o PDV. Ele precisa continuar aberto durante todo o turno de caixa.
            </li>
            <li>
                Se a impressora for <strong>USB</strong>, instale o driver dela no Windows/Mac
                normalmente e depois cadastre abaixo usando exatamente o nome que aparece na
                lista de impressoras do sistema operacional.
            </li>
            <li>
                Sem configurar mais nada, o QZ Tray vai exibir um popup de "Action Required"
                pedindo permissão a cada impressão. Para eliminar esse popup nessa estação:
                <ol class="list-[lower-alpha] list-inside pl-4 pt-1 space-y-1">
                    <li>
                        Baixe o certificado desta empresa clicando em
                        <a href="{{ route('admin.pdv.qz-certificate') }}"
                            class="tap text-amber-700 underline dark:text-amber-400">baixar certificado</a>
                        (já baixa com o nome <code class="px-1 py-0.5 rounded bg-neutral-100 dark:bg-zinc-700">override.crt</code>).
                    </li>
                    <li>Feche o QZ Tray (ícone na bandeja &gt; Exit).</li>
                    <li>
                        Copie o <code class="px-1 py-0.5 rounded bg-neutral-100 dark:bg-zinc-700">override.crt</code>
                        para a pasta de instalação do QZ Tray:
                        Windows <code class="px-1 py-0.5 rounded bg-neutral-100 dark:bg-zinc-700">C:\Program Files\QZ Tray\</code>,
                        macOS <code class="px-1 py-0.5 rounded bg-neutral-100 dark:bg-zinc-700">/Applications/QZ Tray.app/Contents/Resources/</code>
                        (confirme o caminho em QZ Tray &gt; Advanced &gt; About se a versão instalada usar outro local).
                    </li>
                    <li>Abra o QZ Tray de novo. A partir daí a impressão não mostra mais o popup nessa máquina.</li>
                </ol>
            </li>
        </ol>

        <p class="text-xs text-neutral-500 dark:text-neutral-400 pt-1">
            Esse passo a passo é feito uma vez por computador de caixa, não a cada impressão.
            Se o certificado da empresa for trocado, repita o passo 4 em cada estação.
        </p>
    </x-admin.form-card>

    <x-admin.form-card title="Impressoras desta filial">
        @if ($this->printers->isEmpty())
            <x-admin.empty-state icon="printer" title="Nenhuma impressora configurada ainda">
                {{ $canSave ? 'Siga o passo a passo do QZ Tray acima e cadastre a impressora no formulário abaixo.' : 'Peça ao administrador da empresa para cadastrar a impressora.' }}
            </x-admin.empty-state>
        @else
            <div class="space-y-2">
                @foreach ($this->printers as $printer)
                    <div wire:key="printer-{{ $printer->id }}"
                        class="flex flex-wrap items-center justify-between gap-3 border rounded-lg px-4 py-3 dark:border-zinc-700 {{ $editingId === $printer->id ? 'border-amber-400 bg-amber-50/50 dark:bg-amber-900/10' : '' }}">
                        <div class="text-sm">
                            <div class="font-medium text-neutral-800 dark:text-neutral-200">
                                {{ ucfirst($printer->station) }}
                                @if ($printer->name) — {{ $printer->name }} @endif
                                @unless ($printer->active)
                                    <span class="text-xs text-neutral-500 dark:text-neutral-400">(inativa)</span>
                                @endunless
                            </div>
                            <div class="text-xs text-neutral-500 dark:text-neutral-400">
                                @if ($printer->connection_type === 'usb')
                                    USB · {{ $printer->printer_name }}
                                @else
                                    {{ $printer->ip_address }}:{{ $printer->port }}
                                @endif
                                · {{ $printer->paper_width }}mm · {{ $printer->receiptColumns() }} colunas
                                @if ($printer->auto_print) · cupom automático @endif
                                @if ($printer->print_fiscal_note) · nota fiscal automática @endif
                            </div>
                        </div>
                        @if ($canSave)
                            <div class="flex flex-wrap items-center gap-2">
                                <div wire:ignore x-data="printerTestPrint({ url: @js(route('admin.pdv.print.test', $printer)) })" class="flex items-center gap-2">
                                    <span class="text-xs" :class="state === 'error' ? 'text-red-600 dark:text-red-400' : 'text-green-700 dark:text-green-400'" x-text="message" x-show="message" style="display: none;"></span>
                                    <flux:button type="button" variant="outline" size="sm" x-on:click="print()" x-bind:disabled="state === 'busy'">
                                        <span x-text="state === 'busy' ? 'Enviando...' : 'Imprimir teste'">Imprimir teste</span>
                                    </flux:button>
                                </div>
                                <flux:button wire:click="edit({{ $printer->id }})" variant="outline" size="sm">Editar</flux:button>
                                <flux:button wire:click="delete({{ $printer->id }})"
                                    wire:confirm="Esta impressora será removida das configurações da filial."
                                    data-confirm-title="Remover impressora?"
                                    data-confirm-action="Remover"
                                    data-confirm-variant="danger"
                                    variant="outline" size="sm" class="!text-red-600">Remover</flux:button>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </x-admin.form-card>

    @if ($this->printers->where('active', true)->isNotEmpty())
        <x-admin.form-card title="Este computador">
            <div wire:ignore x-data="printerComputer(@js(['branch' => $branch->id, 'printers' => $this->computerPrinters]))" class="space-y-3">
                <p class="text-sm text-neutral-600 dark:text-neutral-300">
                    Cada cupom automático sai <strong>uma vez só</strong>, no computador que tem a impressora da estação.
                    Deixe aberta a tela do PDV ou a fila da cozinha/bar nesses computadores, com o QZ Tray ligado.
                    Impressora USB só imprime no computador onde ela está instalada; impressora de rede, em qualquer computador com o QZ Tray.
                </p>

                <p class="text-sm" x-show="status === 'checking'">Procurando o QZ Tray neste computador...</p>
                <div class="space-y-2" x-show="status === 'offline'" style="display: none;">
                    <p class="text-sm text-red-600 dark:text-red-400">
                        QZ Tray não encontrado neste computador. Este computador não imprime cupom automático.
                        <span class="block" x-show="reason" x-text="reason"></span>
                    </p>
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">Tentando de novo a cada poucos segundos.</p>
                    <flux:button size="sm" variant="outline" type="button" x-on:click="check()" x-bind:disabled="busy">Verificar de novo</flux:button>
                </div>

                <div class="space-y-2" x-show="status === 'ready'" style="display: none;">
                    <template x-for="printer in printers" :key="printer.station">
                        <label class="flex flex-wrap items-center justify-between gap-3 border rounded-lg px-4 py-3 dark:border-zinc-700">
                            <span class="text-sm">
                                <span class="font-medium text-neutral-800 dark:text-neutral-200" x-text="printer.label"></span>
                                <span class="block text-xs" :class="printer.here ? 'text-green-700 dark:text-green-400' : 'text-neutral-500 dark:text-neutral-400'" x-text="printer.hint"></span>
                            </span>
                            <span class="flex items-center gap-2 text-sm text-neutral-700 dark:text-neutral-300">
                                <input type="checkbox" class="rounded border-neutral-300 text-amber-600 focus:ring-amber-500"
                                    :disabled="!printer.here" :checked="printer.here && printer.enabled"
                                    @change="toggle(printer.station, $event.target.checked)">
                                Imprimir neste computador
                            </span>
                        </label>
                    </template>

                    <p class="text-xs text-neutral-500 dark:text-neutral-400" x-show="installed.length">
                        Impressoras instaladas aqui: <span x-text="installed.join(', ')"></span>
                    </p>
                </div>
            </div>
        </x-admin.form-card>
    @endif

    <x-admin.form-card title="Últimas impressões automáticas">
        @if ($this->recentPrintJobs->isEmpty())
            <p class="text-sm text-neutral-500 dark:text-neutral-400">Nenhum cupom automático nesta filial ainda.</p>
        @else
            <div class="overflow-x-auto">
                <table class="table-stack w-full text-sm">
                    <thead class="text-left text-xs text-neutral-500 dark:text-neutral-400">
                        <tr>
                            <th class="py-2 pr-3 font-medium">Quando</th>
                            <th class="py-2 pr-3 font-medium">Pedido</th>
                            <th class="py-2 pr-3 font-medium">Estação</th>
                            <th class="py-2 pr-3 font-medium">Origem</th>
                            <th class="py-2 pr-3 font-medium">Situação</th>
                            <th class="py-2 font-medium"><span class="sr-only">Ações</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-zinc-700">
                        @foreach ($this->recentPrintJobs as $job)
                            <tr wire:key="print-job-{{ $job->id }}">
                                <td class="py-2 pr-3 whitespace-nowrap" data-label="Quando">{{ $job->created_at->format('d/m H:i:s') }}</td>
                                <td class="py-2 pr-3" data-label="Pedido">{{ $job->order?->order_number ?? '#'.$job->order_id }}</td>
                                <td class="py-2 pr-3" data-label="Estação">{{ ucfirst($job->station) }}</td>
                                <td class="py-2 pr-3" data-label="Origem">{{ $job->reasonLabel() }}</td>
                                <td class="py-2 pr-3" data-label="Situação">
                                    <flux:badge size="sm" :color="match ($job->status) { 'printed' => 'green', 'failed', 'expired' => 'red', default => 'amber' }">{{ $job->statusLabel() }}</flux:badge>
                                    @if ($job->status === 'printed' && $job->printer_label)
                                        <span class="block text-xs text-neutral-500 dark:text-neutral-400">{{ $job->printer_label }} · {{ $job->printed_at?->format('H:i:s') }}</span>
                                    @elseif ($job->last_error && $job->status !== 'printed')
                                        <span class="block text-xs text-red-600 dark:text-red-400">{{ $job->last_error }}</span>
                                    @endif
                                </td>
                                <td class="py-2 text-right" data-label="">
                                    @if ($canSave && $job->isNotPrinted())
                                        <flux:button size="sm" variant="outline" wire:click="reprint({{ $job->id }})">Imprimir de novo</flux:button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-admin.form-card>

    @if ($canSave)
    <x-admin.form-card :title="$editingId ? 'Editar impressora' : 'Adicionar impressora'" x-reveal="editingId" x-enter-next="$wire.save()">
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
                <label class="block text-sm font-medium text-neutral-700 dark:text-neutral-300 mb-1">Estação</label>
                <flux:select aria-label="Estação" wire:model="station">
                    @if ($editingId)
                        <option value="{{ $station }}">{{ ucfirst($station) }}</option>
                    @endif
                    @foreach ($this->availableStations as $availableStation)
                        <option value="{{ $availableStation }}">{{ ucfirst($availableStation) }}</option>
                    @endforeach
                </flux:select>
                @error('station') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
            </div>
            <div>
                <flux:input wire:model="name" label="Nome (opcional)" placeholder="Ex: Impressora cozinha" />
            </div>
        </div>

        <div>
            <label class="block text-sm font-medium text-neutral-700 dark:text-neutral-300 mb-1">Tipo de conexão</label>
            <flux:select aria-label="Tipo de conexão" wire:model.live="connectionType">
                <option value="network">Rede (IP)</option>
                <option value="usb">USB (impressora instalada no computador do caixa)</option>
            </flux:select>
            @error('connectionType') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
        </div>

        @if ($connectionType === 'usb')
            <div>
                <flux:input wire:model="printerName" label="Nome da impressora" placeholder="Ex: EPSON TM-T20" />
                <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-1">
                    Use exatamente o nome como aparece na lista de impressoras do Windows/Mac do computador do caixa
                    (o QZ Tray precisa estar instalado e a impressora, com driver instalado nesse computador).
                </p>
            </div>
        @else
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <flux:input wire:model="ipAddress" label="Endereço IP" placeholder="Ex: 192.168.0.50" />
                </div>
                <div>
                    <flux:input wire:model="port" type="number" min="1" max="65535"
                        label="Porta" placeholder="9100" />
                </div>
            </div>
        @endif

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
                <label class="block text-sm font-medium text-neutral-700 dark:text-neutral-300 mb-1">Largura do papel</label>
                <flux:select aria-label="Largura do papel" wire:model="paperWidth">
                    <option value="58">58mm</option>
                    <option value="80">80mm</option>
                </flux:select>
                @error('paperWidth') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="block text-sm font-medium text-neutral-700 dark:text-neutral-300 mb-1">Colunas por linha</label>
                <flux:select aria-label="Colunas por linha" wire:model="columns">
                    <option value="">Automático ({{ \App\Support\Printing\ThermalWriter::columnsFor((int) $paperWidth) }} colunas)</option>
                    @foreach (\App\Models\BranchPrinter::COLUMN_OPTIONS as $option)
                        <option value="{{ $option }}">{{ $option }} colunas</option>
                    @endforeach
                </flux:select>
                @error('columns') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                <p class="text-xs text-neutral-500 dark:text-neutral-400 mt-1">
                    Cada modelo imprime um tanto de caracteres por linha (alguns de 80mm imprimem 42, e não 48).
                    Salve e use "Imprimir teste": se a régua quebrar ou perder a ponta, diminua; se sobrar espaço, aumente.
                </p>
            </div>
            <div class="flex items-end sm:pb-2.5">
                <flux:checkbox wire:model="active" label="Impressora ativa" />
            </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <flux:checkbox wire:model="autoPrint" label="Imprimir cupom automaticamente ao finalizar pagamento" />
            <flux:checkbox wire:model="printFiscalNote" label="Imprimir nota fiscal (NFC-e) automaticamente ao autorizar" />
        </div>

        @if ($connectionType === 'usb')
            <p class="text-xs text-neutral-500 dark:text-neutral-400 pt-2">
                Não dá pra testar impressora USB por aqui — o teste depende do computador do caixa, não do servidor.
                Confira se o QZ Tray está aberto e se o nome digitado acima bate com a lista de impressoras do sistema.
            </p>
        @else
            <div class="flex items-center gap-3 flex-wrap pt-2">
                <flux:button wire:click="testConnection" type="button" size="sm" wire:loading.attr="disabled" wire:target="testConnection">
                    <span wire:loading.remove wire:target="testConnection">Testar conexão</span>
                    <span wire:loading wire:target="testConnection">Testando...</span>
                </flux:button>

                @if ($testResult === true)
                    <span class="text-xs text-green-700 dark:text-green-400">✓ Impressora respondeu no IP:porta informados.</span>
                @elseif ($testResult === false)
                    <span class="text-xs text-red-500">✗ Não foi possível conectar. Verifique IP, porta e rede.</span>
                @endif
            </div>
        @endif

        <div class="flex gap-3 pt-2">
            <x-admin.button wire:click="save" wire:loading.attr="disabled">
                <span wire:loading.remove wire:target="save">{{ $editingId ? 'Salvar alterações' : 'Adicionar impressora' }}</span>
                <span wire:loading wire:target="save">Salvando...</span>
            </x-admin.button>

            @if ($editingId)
                <flux:button wire:click="resetForm" variant="outline">Cancelar edição</flux:button>
            @endif
        </div>
    </x-admin.form-card>
    @endif

    <div data-setup-hide class="pb-8">
        <a href="{{ route('admin.branches.index') }}"
            class="inline-flex items-center gap-2 rounded-lg border border-neutral-300 bg-white px-4 py-2 text-sm font-medium text-neutral-700 hover:bg-neutral-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-500 dark:border-zinc-600 dark:bg-zinc-700 dark:text-neutral-100 dark:hover:bg-zinc-600">
            Voltar à lista
        </a>
    </div>
</div>
