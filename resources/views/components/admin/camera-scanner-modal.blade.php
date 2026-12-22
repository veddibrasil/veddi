<dialog
    x-data="cameraScannerModal()"
    x-ref="dialog"
    x-on:open-stock-camera.window="open($event.detail)"
    x-on:cancel.prevent="close()"
    x-on:click.self="close()"
    aria-label="Leitor de código de barras por câmera"
    class="m-auto w-[calc(100%-2rem)] max-w-md max-h-[90dvh] overflow-y-auto rounded-2xl bg-white dark:bg-zinc-900 shadow-2xl border border-neutral-200 dark:border-zinc-700 p-0 backdrop:bg-black/75"
>
    <div class="w-full">
        <div class="flex items-center justify-between px-4 py-3 border-b border-neutral-200 dark:border-zinc-700">
            <div>
                <h2 class="text-base font-semibold text-neutral-900 dark:text-neutral-100">Leitor pela câmera</h2>
                <p class="text-xs text-neutral-500 dark:text-neutral-400" x-text="continuous ? 'Modo contínuo: mantém câmera aberta' : 'Modo único: fecha após ler'"></p>
            </div>
            <button
                type="button"
                x-on:click="close()"
                class="inline-flex items-center justify-center min-h-11 min-w-11 rounded-lg text-neutral-500 hover:bg-neutral-100 dark:text-neutral-300 dark:hover:bg-zinc-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                aria-label="Fechar leitor de câmera"
            >
                <flux:icon name="x-mark" class="size-5" aria-hidden="true" />
            </button>
        </div>

        <div class="p-4 space-y-3">
            <template x-if="errorMessage">
                <div role="alert" class="rounded-lg bg-red-50 border border-red-200 text-red-700 p-3 text-sm dark:bg-red-900/30 dark:border-red-700 dark:text-red-300" x-text="errorMessage"></div>
            </template>

            <div class="relative aspect-video w-full overflow-hidden rounded-xl bg-black">
                <video x-ref="video" class="h-full w-full object-cover" autoplay playsinline muted></video>
                {{-- Moldura de mira com flash de confirmação --}}
                <div class="pointer-events-none absolute inset-0 flex items-center justify-center">
                    <div
                        class="w-3/4 h-1/2 border-2 rounded-lg shadow-[0_0_0_9999px_rgba(0,0,0,0.35)] transition-colors duration-150"
                        :class="aimFlash
                            ? (lastFeedback?.status === 'error' ? 'border-red-400 bg-red-500/20' : (lastFeedback?.status === 'warn' ? 'border-amber-300 bg-amber-400/20' : 'border-emerald-400 bg-emerald-500/20'))
                            : 'border-amber-400/90'"
                    ></div>
                </div>
                <template x-if="loading">
                    <div class="absolute inset-0 flex items-center justify-center bg-black/60 text-white text-sm">
                        Iniciando câmera...
                    </div>
                </template>
                <template x-if="scanCount > 0 && continuous">
                    <div class="absolute top-2 left-2 rounded-full bg-emerald-600 px-2.5 py-1 text-xs font-semibold text-white shadow">
                        <span x-text="scanCount"></span> lido(s)
                    </div>
                </template>
                <template x-if="lastFeedback">
                    <div
                        role="status"
                        aria-live="polite"
                        class="absolute inset-x-2 bottom-2 rounded-lg px-3 py-2 text-xs font-medium shadow-lg border"
                        :class="lastFeedback.status === 'error'
                            ? 'bg-red-950/90 border-red-400 text-red-100'
                            : (lastFeedback.status === 'warn'
                                ? 'bg-amber-950/90 border-amber-400 text-amber-100'
                                : 'bg-emerald-950/90 border-emerald-400 text-emerald-100')"
                        x-text="lastFeedback.message"
                    ></div>
                </template>
            </div>

            <template x-if="zoomSupported">
                <div class="flex items-center gap-3 px-1">
                    <label for="camera-zoom-range" class="text-xs font-medium text-neutral-600 dark:text-neutral-300 whitespace-nowrap">
                        Zoom <span x-text="Number(zoomValue).toFixed(1) + '×'"></span>
                    </label>
                    <input
                        id="camera-zoom-range"
                        type="range"
                        :min="zoomMin"
                        :max="zoomMax"
                        :step="zoomStep"
                        :value="zoomValue"
                        x-on:input="setZoom($event.target.value)"
                        class="w-full accent-brand-600"
                    />
                </div>
            </template>

            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="inline-flex rounded-lg border border-neutral-200 dark:border-zinc-700 p-0.5 bg-neutral-50 dark:bg-zinc-800">
                    <button
                        type="button"
                        x-on:click="continuous = false"
                        x-bind:aria-pressed="!continuous ? 'true' : 'false'"
                        class="min-h-11 px-3 rounded-md text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                        :class="!continuous ? 'bg-brand-500 text-white' : 'text-neutral-600 dark:text-neutral-300'"
                    >
                        Bip único
                    </button>
                    <button
                        type="button"
                        x-on:click="continuous = true"
                        x-bind:aria-pressed="continuous ? 'true' : 'false'"
                        class="min-h-11 px-3 rounded-md text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                        :class="continuous ? 'bg-brand-500 text-white' : 'text-neutral-600 dark:text-neutral-300'"
                    >
                        Contínuo
                    </button>
                </div>

                <div class="flex items-center gap-2">
                    <template x-if="torchSupported">
                        <button
                            type="button"
                            x-on:click="toggleTorch()"
                            x-bind:aria-pressed="torchOn ? 'true' : 'false'"
                            aria-label="Alternar lanterna"
                            class="inline-flex items-center justify-center gap-1.5 min-h-11 min-w-11 px-3 rounded-lg text-xs font-medium border transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                            :class="torchOn ? 'bg-brand-100 border-brand-400 text-brand-900 dark:bg-brand-900/40 dark:text-brand-200' : 'border-neutral-200 text-neutral-700 dark:border-zinc-700 dark:text-neutral-300'"
                        >
                            <flux:icon name="bolt" class="size-4" aria-hidden="true" />
                            <span>Lanterna</span>
                        </button>
                    </template>
                    <button
                        type="button"
                        x-on:click="close()"
                        class="inline-flex items-center justify-center min-h-11 px-4 rounded-lg text-xs font-medium bg-neutral-100 text-neutral-700 hover:bg-neutral-200 dark:bg-zinc-800 dark:text-neutral-200 dark:hover:bg-zinc-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500"
                    >
                        Concluir
                    </button>
                </div>
            </div>
        </div>
    </div>
</dialog>
