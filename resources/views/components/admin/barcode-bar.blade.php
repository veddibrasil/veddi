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
            class="w-full min-h-11 pl-9 pr-3 py-2 text-sm border border-neutral-200 rounded-lg bg-white text-neutral-800 placeholder:text-neutral-400 focus:outline-none focus:ring-2 focus:ring-amber-400 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-100"
        />
        <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-neutral-400" aria-hidden="true">
            <flux:icon name="qr-code" class="size-4" />
        </span>
    </div>

    <div class="flex items-center gap-1.5">
        <button
            type="button"
            x-on:click="submitManual()"
            class="inline-flex items-center justify-center min-h-11 px-3 rounded-lg text-sm font-medium border border-neutral-200 bg-neutral-50 text-neutral-700 hover:bg-neutral-100 dark:bg-zinc-700 dark:border-zinc-600 dark:text-neutral-200 dark:hover:bg-zinc-600 transition-colors"
            aria-label="Ler código digitado"
        >
            Ler
        </button>

        <button
            type="button"
            x-on:click="openCamera()"
            class="inline-flex items-center justify-center gap-1.5 min-h-11 min-w-11 px-3 rounded-lg text-sm font-medium bg-amber-500 text-white hover:bg-amber-600 transition-colors"
            aria-label="Ler código pela câmera"
            title="Ler pela câmera"
        >
            <flux:icon name="camera" class="size-4" />
            <span class="hidden sm:inline">Câmera</span>
        </button>

        <button
            type="button"
            x-on:click="toggleMute()"
            x-bind:aria-pressed="muted ? 'true' : 'false'"
            x-bind:aria-label="muted ? 'Ativar som do leitor' : 'Silenciar som do leitor'"
            x-bind:title="muted ? 'Som desligado' : 'Som ligado'"
            class="inline-flex items-center justify-center min-h-11 min-w-11 rounded-lg border border-neutral-200 text-neutral-600 hover:bg-neutral-100 dark:border-zinc-600 dark:text-neutral-300 dark:hover:bg-zinc-700 transition-colors"
        >
            <span x-show="!muted" aria-hidden="true"><flux:icon name="speaker-wave" class="size-4" /></span>
            <span x-show="muted" x-cloak aria-hidden="true"><flux:icon name="speaker-x-mark" class="size-4 text-neutral-400" /></span>
        </button>

        <div class="relative" x-data="{ showHelp: false }">
            <button
                type="button"
                x-on:click="showHelp = !showHelp"
                x-bind:aria-expanded="showHelp ? 'true' : 'false'"
                aria-label="Como funciona o leitor de código de barras"
                class="inline-flex items-center gap-1.5 min-h-11 sm:min-h-9 px-2.5 py-1 rounded-full text-xs font-medium bg-emerald-50 text-emerald-700 border border-emerald-200 hover:bg-emerald-100 dark:bg-emerald-900/20 dark:text-emerald-300 dark:border-emerald-800 dark:hover:bg-emerald-900/40 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500"
            >
                <span class="size-2 rounded-full bg-emerald-500 shrink-0" aria-hidden="true"></span>
                <span>Leitor pronto</span>
                <flux:icon name="question-mark-circle" class="size-3.5 opacity-80 shrink-0" />
            </button>

            <div
                x-show="showHelp"
                x-cloak
                x-on:click.outside="showHelp = false"
                x-on:keydown.escape.window="showHelp = false"
                role="dialog"
                aria-label="Ajuda do leitor de código de barras"
                class="absolute right-0 mt-2 w-80 max-w-[calc(100vw-2rem)] rounded-xl border border-neutral-200 bg-white p-3.5 text-xs text-neutral-600 shadow-lg z-30 space-y-2 dark:bg-zinc-800 dark:border-zinc-700 dark:text-neutral-300"
            >
                <div class="flex items-center justify-between gap-2">
                    <p class="font-semibold text-neutral-800 dark:text-neutral-100">Como funciona o leitor?</p>
                    <button type="button" x-on:click="showHelp = false" aria-label="Fechar ajuda" class="text-neutral-400 hover:text-neutral-600 dark:hover:text-neutral-200">
                        <flux:icon name="x-mark" class="size-4" />
                    </button>
                </div>
                <ul class="space-y-1.5 list-disc pl-4">
                    <li><strong>Leitor USB / Bluetooth:</strong> não precisa cadastrar no sistema. Plugue na USB ou pareie no Bluetooth em <em>modo teclado (HID)</em> e bipe direto em qualquer tela.</li>
                    <li><strong>Câmera do celular:</strong> não abre sozinha para não travar a tela. Toque em <strong>Câmera</strong> quando quiser ler.</li>
                    <li><strong>Códigos dos itens:</strong> cadastre em <em>Itens → Novo/Editar</em>, via XML NF-e ou ao bipar um código novo.</li>
                </ul>
                <p class="text-[11px] text-neutral-400 dark:text-neutral-500 pt-1 border-t border-neutral-100 dark:border-zinc-700">
                    Atalho: pressione <kbd class="px-1 py-0.5 rounded bg-neutral-100 dark:bg-zinc-700 font-mono">/</kbd> para focar o campo.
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
