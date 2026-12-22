@props([
    'method' => 'handleBarcodeScan',
    'placeholder' => 'Bipe ou digite o código de barras e pressione Enter...',
    'continuousCamera' => false,
    'compact' => false,
])

<div
    x-data="stockScanner({ method: @js($method), continuousCamera: @js((bool) $continuousCamera) })"
    class="flex flex-wrap items-center gap-2 {{ $compact ? '' : 'bg-white border rounded-xl shadow-sm p-3 dark:bg-zinc-800 dark:border-zinc-700' }}"
>
    <div class="relative flex-1 min-w-[200px]">
        <input
            type="text"
            x-model="manualCode"
            x-on:keydown.enter.prevent="submitManual()"
            data-barcode-input
            autocomplete="off"
            inputmode="text"
            aria-label="Código de barras"
            placeholder="{{ $placeholder }}"
            class="w-full min-h-11 pl-9 pr-3 py-2 text-sm border border-neutral-200 rounded-lg bg-white text-neutral-800 placeholder:text-neutral-400 focus:outline-none focus:ring-2 focus:ring-brand-400 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-100"
        />
        <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-neutral-500 dark:text-neutral-400" aria-hidden="true">
            <flux:icon name="qr-code" class="size-4" aria-hidden="true" />
        </span>
    </div>

    <div class="flex items-center gap-1.5">
        <button
            type="button"
            x-on:click="openCamera()"
            class="inline-flex items-center justify-center gap-1.5 min-h-11 min-w-11 px-3 rounded-lg text-sm font-medium bg-brand-500 text-white hover:bg-brand-600 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
            aria-label="Ler código pela câmera"
        >
            <flux:icon name="camera" class="size-4" aria-hidden="true" />
            <span class="hidden sm:inline">Câmera</span>
        </button>

        <div class="relative" x-data="{ showHelp: false }">
            <button
                type="button"
                x-on:click="showHelp = !showHelp"
                x-bind:aria-expanded="showHelp ? 'true' : 'false'"
                aria-label="Configurações e ajuda do leitor"
                class="inline-flex items-center gap-1.5 min-h-11 px-2.5 py-1 rounded-full text-xs font-medium bg-emerald-50 text-emerald-700 border border-emerald-200 hover:bg-emerald-100 dark:bg-emerald-900/20 dark:text-emerald-300 dark:border-emerald-800 dark:hover:bg-emerald-900/40 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
            >
                <span class="size-2 rounded-full bg-emerald-500 shrink-0" aria-hidden="true"></span>
                <span class="hidden sm:inline">Leitor pronto</span>
                <span x-show="!muted" aria-hidden="true"><flux:icon name="speaker-wave" class="size-3.5 opacity-70" aria-hidden="true" /></span>
                <span x-show="muted" x-cloak aria-hidden="true"><flux:icon name="speaker-x-mark" class="size-3.5 opacity-40" aria-hidden="true" /></span>
            </button>

            <div
                x-show="showHelp"
                x-cloak
                x-on:click.outside="showHelp = false"
                x-on:keydown.escape.window="showHelp = false"
                role="dialog"
                aria-label="Configurações e ajuda do leitor"
                class="absolute left-0 sm:left-auto sm:right-0 mt-2 w-[min(20rem,calc(100vw-2rem))] rounded-xl border border-neutral-200 bg-white p-3.5 text-xs text-neutral-600 shadow-lg z-30 space-y-3 dark:bg-zinc-800 dark:border-zinc-700 dark:text-neutral-300"
            >
                <div class="flex items-center justify-between gap-2">
                    <p class="font-semibold text-neutral-800 dark:text-neutral-100">Leitor de código de barras</p>
                    <button type="button" x-on:click="showHelp = false" aria-label="Fechar" class="rounded text-neutral-500 hover:text-neutral-700 dark:text-neutral-400 dark:hover:text-neutral-200 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500">
                        <flux:icon name="x-mark" class="size-4" aria-hidden="true" />
                    </button>
                </div>

                <div class="flex items-center justify-between gap-2 py-1.5 border-t border-neutral-100 dark:border-zinc-700">
                    <span class="text-neutral-700 dark:text-neutral-200">Som ao bipar</span>
                    <button
                        type="button"
                        x-on:click.stop="toggleMute()"
                        x-bind:aria-pressed="muted ? 'true' : 'false'"
                        class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg border text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                        :class="muted
                            ? 'border-neutral-200 text-neutral-600 dark:border-zinc-600 dark:text-neutral-400'
                            : 'border-emerald-300 bg-emerald-50 text-emerald-700 dark:border-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300'"
                    >
                        <span x-show="!muted" aria-hidden="true"><flux:icon name="speaker-wave" class="size-3.5" aria-hidden="true" /></span>
                        <span x-show="muted" x-cloak aria-hidden="true"><flux:icon name="speaker-x-mark" class="size-3.5" aria-hidden="true" /></span>
                        <span x-text="muted ? 'Mudo' : 'Ligado'"></span>
                    </button>
                </div>

                <ul class="space-y-1.5 list-disc pl-4 border-t border-neutral-100 dark:border-zinc-700 pt-2">
                    <li><strong>Leitor USB / Bluetooth:</strong> não precisa cadastrar. Plugue ou pareie em <em>modo teclado (HID)</em> e bipe direto.</li>
                    <li><strong>Câmera:</strong> toque em <strong>Câmera</strong> quando quiser ler pelo celular.</li>
                    <li><strong>Cadastrar códigos:</strong> em <em>Itens → Novo/Editar</em>, via XML NF-e ou ao bipar um código novo.</li>
                </ul>
                <p class="text-[11px] text-neutral-500 dark:text-neutral-400 pt-1 border-t border-neutral-100 dark:border-zinc-700">
                    Atalhos: <kbd class="px-1 py-0.5 rounded bg-neutral-100 dark:bg-zinc-700 font-mono">/</kbd> focar código · <kbd class="px-1 py-0.5 rounded bg-neutral-100 dark:bg-zinc-700 font-mono">Alt+N</kbd> novo registro.
                </p>
            </div>
        </div>
    </div>

    <div class="w-full" aria-live="polite" role="status">
        <template x-if="statusMessage">
            <p
                class="text-xs font-medium px-2.5 py-1.5 rounded-lg"
                :class="{
                    'bg-emerald-50 text-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-300': statusType === 'ok',
                    'bg-amber-50 text-amber-800 dark:bg-amber-900/30 dark:text-amber-300': statusType === 'warn',
                    'bg-red-50 text-red-800 dark:bg-red-900/30 dark:text-red-300': statusType === 'error',
                }"
                x-text="statusMessage"
            ></p>
        </template>
    </div>

    <x-admin.camera-scanner-modal />
</div>
