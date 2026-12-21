@props(['branch' => null])
<div wire:key="printer-panel-{{ $branch ?? 'orders' }}" wire:ignore
     x-data="printerPanel(@js(\App\Models\BranchPrinter::STATIONS))">
    <flux:button type="button" size="sm" icon="printer" variant="outline" aria-haspopup="dialog"
                 x-on:click="showPanel()" x-bind:disabled="loading">Impressão</flux:button>
    <span class="sr-only" role="status" x-text="saved ? 'Preferências de impressão salvas.' : ''"></span>

    <dialog x-ref="panel" aria-labelledby="printer-panel-title" x-on:close="destroy()"
            class="fixed inset-0 m-auto max-h-[90dvh] w-[min(28rem,94vw)] overflow-y-auto rounded-2xl bg-white p-0 text-neutral-900 shadow-xl backdrop:bg-black/50 dark:border dark:border-[#1e2f4f] dark:bg-[#131f30] dark:text-white">
        <div class="flex items-center justify-between border-b border-neutral-200 px-5 py-4 dark:border-zinc-700">
            <h2 id="printer-panel-title" class="text-lg font-semibold">Impressão neste computador</h2>
            <flux:button type="button" size="sm" variant="ghost" icon="x-mark" aria-label="Fechar" x-on:click="$refs.panel.close()" />
        </div>
        <div class="space-y-4 p-5 text-sm">
            <div class="rounded-xl bg-neutral-50 p-3 dark:bg-zinc-800">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div role="status" class="flex items-center gap-2 font-medium">
                        <span class="size-2 rounded-full" :class="busy ? 'bg-amber-500' : status === 'ready' ? 'bg-emerald-500' : 'bg-red-500'"></span>
                        <span x-text="busy ? 'Verificando QZ Tray…' : status === 'ready' ? 'QZ Tray conectado' : 'QZ Tray indisponível'"></span>
                    </div>
                    <flux:button type="button" size="xs" variant="outline" x-bind:disabled="busy" x-on:click="check()">Verificar novamente</flux:button>
                </div>
                <p class="mt-1 text-xs text-neutral-600 dark:text-neutral-300" x-show="checkedAt && !busy" x-text="'Última verificação às ' + checkedAt"></p>
                <p class="mt-2" x-show="status === 'offline'" x-text="reason"></p>
            </div>
            <details class="rounded-xl border border-neutral-200 dark:border-zinc-700">
                <summary class="cursor-pointer px-3 py-2.5 font-semibold">Como configurar o QZ Tray e a impressora</summary>
                <div class="px-3 pb-3">
                    <x-admin.printer-setup-guide :in-panel="true" />
                </div>
            </details>
            <p x-show="loading">Carregando estações…</p>
            <p role="alert" class="text-red-700 dark:text-red-300" x-show="error" x-text="error"></p>
            <p x-show="!loading && !error && !branches.length">Esta tela permite verificar a conexão. Para imprimir automaticamente, mantenha o PDV ou a fila da cozinha ou do bar aberta.</p>
            <template x-if="branches.length > 1">
                <label class="block font-medium">Filial
                    <select x-model.number="selectedBranch" class="mt-1 w-full rounded-lg border-neutral-300 bg-white dark:bg-zinc-800">
                        <template x-for="item in branches" :key="item.id">
                            <option :value="item.id" x-text="item.name"></option>
                        </template>
                    </select>
                </label>
            </template>
            <template x-for="branch in branches" :key="branch.id">
                <section x-show="branch.id === selectedBranch" class="space-y-2">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="font-semibold" x-text="branch.name"></h3>
                        <template x-if="branch.settingsUrl">
                            <a class="text-xs font-medium text-brand-600 hover:underline underline-offset-4 dark:text-brand-400" :href="branch.settingsUrl" target="_blank" rel="noopener">Configurar impressoras da filial</a>
                        </template>
                    </div>
                    <p x-show="!branch.printers.length">Nenhuma impressora ativa para esta tela. Peça ao administrador para configurar a filial.</p>
                    <template x-for="printer in branch.printers" :key="printer.station">
                        <div class="space-y-2 rounded-xl border border-neutral-200 p-3 dark:border-zinc-700">
                            <div class="flex items-center justify-between gap-2">
                                <div class="min-w-0">
                                    <p class="font-semibold capitalize" x-text="printer.station"></p>
                                    <p class="break-words text-neutral-600 dark:text-neutral-300" x-text="(printer.usb ? 'USB · ' : 'Rede · ') + (printer.name || 'Sem nome')"></p>
                                    <p class="text-xs text-neutral-600 dark:text-neutral-300" x-text="printer.width + ' mm · ' + printer.columns + ' colunas'"></p>
                                </div>
                                <template x-if="printer.testUrl">
                                    <div x-data="printerTestPrint({ url: printer.testUrl })">
                                        <flux:button type="button" size="xs" variant="outline" x-on:click="print()" x-bind:disabled="state === 'busy' || !available(printer)">Imprimir teste</flux:button>
                                        <p role="status" class="mt-1 max-w-40 text-xs" x-show="message" x-text="message"></p>
                                    </div>
                                </template>
                            </div>
                            <p class="text-amber-800 dark:text-amber-300" x-show="printer.usb && status === 'ready' && !available(printer)">USB não encontrada. Confira o nome na lista de impressoras do sistema e verifique novamente.</p>
                            <label class="flex cursor-pointer items-center gap-2 py-1">
                                <input type="checkbox" class="size-4 accent-amber-600" x-model="printer.enabled" :aria-label="'Imprimir neste navegador · ' + branch.name + ' · ' + printer.station">
                                Imprimir neste navegador
                            </label>
                            <p class="text-xs" x-show="!printer.automatic">A impressão automática está desativada na filial. Peça a ativação ao administrador.</p>
                        </div>
                    </template>
                </section>
            </template>
            <p class="text-xs text-neutral-600 dark:text-neutral-300" x-show="branches.length">A escolha vale para todos que usam este navegador. Para receber vias, mantenha o QZ Tray aberto junto com o PDV, as comandas do caixa ou a fila da estação.</p>
        </div>
        <div class="sticky bottom-0 flex justify-end gap-2 border-t border-neutral-200 bg-white px-5 py-3 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:button type="button" variant="ghost" x-on:click="$refs.panel.close()">Fechar</flux:button>
            <template x-if="branches.some(b => b.printers.length)">
                <flux:button type="button" variant="primary" x-on:click="save()">Salvar</flux:button>
            </template>
        </div>
    </dialog>
</div>
