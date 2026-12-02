@props(['label', 'value'])

{{-- Campo somente leitura com botão "Copiar" (cai para execCommand fora de HTTPS). --}}
<div x-data="{
        copied: false,
        async copy() {
            try { await navigator.clipboard.writeText(@js($value)); }
            catch (e) { this.$refs.field.select(); document.execCommand('copy'); }
            this.copied = true;
            setTimeout(() => this.copied = false, 2000);
        },
    }" {{ $attributes->class('space-y-1') }}>
    <label class="block text-sm font-medium text-neutral-800 dark:text-neutral-200">{{ $label }}</label>
    <div class="flex flex-wrap gap-2">
        <input x-ref="field" type="text" aria-label="{{ $label }}" readonly value="{{ $value }}" onfocus="this.select()"
               class="min-w-0 flex-1 basis-48 rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 font-mono text-sm text-neutral-800 dark:border-zinc-600 dark:bg-zinc-900 dark:text-neutral-100">
        <flux:button type="button" size="sm" x-on:click="copy()" class="shrink-0">
            <span x-show="!copied">Copiar</span>
            <span x-show="copied" x-cloak>Copiado!</span>
        </flux:button>
        {{ $slot }}
    </div>
</div>
