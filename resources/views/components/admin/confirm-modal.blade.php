{{-- Modal global padronizado de confirmação (substitui window.confirm / wire:confirm nativo). --}}
<div x-data="veddiConfirmModal()" data-test="veddi-confirm-wrapper">
    <flux:modal
        name="veddi-confirm"
        class="max-w-sm"
        x-on:close="handleDialogClose()"
        data-test="veddi-confirm-modal"
    >
        <div class="space-y-5">
            <div class="flex items-start gap-4">
                {{-- Ícone Danger --}}
                <div
                    x-show="variant === 'danger'"
                    class="w-10 h-10 rounded-full bg-red-100 dark:bg-red-900/30 flex items-center justify-center shrink-0"
                >
                    <svg class="w-5 h-5 text-red-600 dark:text-red-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
                    </svg>
                </div>

                {{-- Ícone Warning --}}
                <div
                    x-show="variant === 'warning'"
                    x-cloak
                    class="w-10 h-10 rounded-full bg-amber-100 dark:bg-amber-900/30 flex items-center justify-center shrink-0"
                >
                    <svg class="w-5 h-5 text-amber-600 dark:text-amber-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
                    </svg>
                </div>

                {{-- Ícone Primary --}}
                <div
                    x-show="variant === 'primary'"
                    x-cloak
                    class="w-10 h-10 rounded-full bg-purple-100 dark:bg-purple-900/30 flex items-center justify-center shrink-0"
                >
                    <svg class="w-5 h-5 text-[#7A00A3] dark:text-purple-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                </div>

                <div class="min-w-0 pr-5">
                    <flux:heading size="lg" x-text="title" data-test="veddi-confirm-title"></flux:heading>
                    <flux:subheading
                        class="mt-1 whitespace-pre-line"
                        x-show="message"
                        x-text="message"
                        data-test="veddi-confirm-message"
                    ></flux:subheading>
                </div>
            </div>

            <div x-show="promptExpected" x-cloak class="space-y-1.5">
                <label for="veddi-confirm-prompt-input" class="block text-xs font-medium text-neutral-600 dark:text-neutral-300">
                    Digite <strong x-text="promptExpected"></strong> para confirmar:
                </label>
                <input
                    id="veddi-confirm-prompt-input"
                    x-ref="promptInput"
                    x-model="promptInput"
                    x-on:keydown.enter.prevent="confirm()"
                    type="text"
                    autocomplete="off"
                    class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-900 focus:border-[#7A00A3] focus:outline-none focus:ring-2 focus:ring-[#7A00A3]/20 dark:border-zinc-600 dark:bg-zinc-900 dark:text-white"
                />
            </div>

            <div class="flex justify-end gap-3 pt-1">
                <flux:button
                    type="button"
                    variant="ghost"
                    x-on:click="cancel()"
                    data-test="veddi-confirm-cancel"
                >
                    <span x-text="cancelLabel">Cancelar</span>
                </flux:button>

                <flux:button
                    type="button"
                    variant="danger"
                    x-show="variant === 'danger'"
                    x-on:click="confirm()"
                    x-bind:disabled="!canConfirm"
                    data-test="veddi-confirm-accept-danger"
                >
                    <span x-text="confirmLabel">Confirmar</span>
                </flux:button>

                <flux:button
                    type="button"
                    variant="primary"
                    x-show="variant !== 'danger'"
                    x-cloak
                    x-on:click="confirm()"
                    x-bind:disabled="!canConfirm"
                    data-test="veddi-confirm-accept-primary"
                >
                    <span x-text="confirmLabel">Confirmar</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
