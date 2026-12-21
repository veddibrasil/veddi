<div x-data="{
    pages: [], term: '', index: 0, isOpen: false,
    norm(s) { return String(s || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase() },
    open() {
        if (this.$refs.dialog.open) {
            this.close()
            return
        }
        // O índice escondido (abas de módulo, seções de filial) vem primeiro: o rótulo com o caminho vence o da sidebar.
        this.pages = Array.from(document.querySelectorAll('[data-palette-index] a[href], [data-flux-sidebar] a[href]'))
            .filter(a => a.textContent.trim() && a.origin === location.origin)
            .map(a => ({label: a.textContent.trim(), normLabel: this.norm(a.textContent.trim()), href: a.href}))
            .filter((p,i,all) => all.findIndex(q => q.href === p.href) === i)
        this.index = 0
        this.isOpen = true
        this.$refs.dialog.showModal()
        this.$refs.search.focus()
    },
    close() {
        this.isOpen = false
        if (this.$refs.dialog.open) this.$refs.dialog.close()
    },
    get matches() {
        const needle = this.norm(this.term)
        return this.pages.filter(p => p.normLabel.includes(needle)).slice(0, 10)
    },
    move(n) {
        const items = this.$refs.dialog.querySelectorAll('a[role=option]')
        this.index = (this.index + n + items.length) % (items.length || 1)
        items[this.index]?.scrollIntoView({block: 'nearest'})
    }
}" @keydown.window="if (($event.metaKey || $event.ctrlKey) && $event.key.toLowerCase() === 'k') { $event.preventDefault(); open() }">
    {{-- Fica na barra do topo: campo de busca no computador, só a lupa no celular. --}}
    <button type="button" @click="open()" aria-label="Buscar no painel" aria-keyshortcuts="Control+K Meta+K"
        class="flex h-9 items-center justify-center gap-2 rounded-lg border border-zinc-200 bg-white px-2.5 text-sm text-zinc-600 transition hover:border-zinc-300 hover:text-zinc-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-600 max-sm:size-11 sm:w-64 sm:justify-start lg:w-80 dark:border-white/10 dark:bg-white/5 dark:text-zinc-300 dark:hover:text-white">
        <flux:icon.magnifying-glass variant="mini" class="shrink-0" aria-hidden="true" />
        <span class="truncate max-sm:sr-only">Buscar telas, pedidos e produtos</span>
        <kbd class="ms-auto shrink-0 rounded border border-zinc-200 px-1.5 font-sans text-xs text-zinc-600 max-sm:hidden dark:border-white/15 dark:text-zinc-300" x-text="/Mac|iP(hone|ad)/.test(navigator.platform) ? '⌘ K' : 'Ctrl K'">Ctrl K</kbd>
    </button>
    <dialog x-ref="dialog" aria-label="Buscar no painel" @close="isOpen = false"
        class="m-auto w-[calc(100%-2rem)] max-w-lg rounded-xl border border-neutral-200 bg-white p-4 text-neutral-900 shadow-xl backdrop:bg-black/50 dark:border-zinc-700 dark:bg-zinc-800 dark:text-neutral-100"
        wire:ignore.self @keydown.down.prevent="move(1)" @keydown.up.prevent="move(-1)"
        @keydown.enter.prevent="$refs.dialog.querySelectorAll('a[role=option]')[index]?.click()" @click.self="close()">
        <div class="flex items-center gap-2">
            <input role="combobox" aria-autocomplete="list" aria-controls="command-palette-list" :aria-expanded="isOpen ? 'true' : 'false'"
                aria-label="Buscar telas, pedidos ou produtos" placeholder="Telas, pedidos ou produtos" x-ref="search"
                class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-900 placeholder:text-neutral-500 focus:border-brand-500 focus:outline-none dark:border-zinc-600 dark:bg-zinc-900 dark:text-neutral-100 dark:placeholder:text-neutral-400"
                wire:model.live.debounce.200ms="search" x-model="term" @input="index=0">
            <button type="button" @click="close()" aria-label="Fechar busca"
                class="inline-flex min-h-10 min-w-10 shrink-0 items-center justify-center rounded-lg border border-neutral-200 px-2.5 text-xs font-medium text-neutral-600 hover:bg-neutral-100 focus-visible:outline-2 focus-visible:outline-brand-600 dark:border-zinc-600 dark:text-neutral-300 dark:hover:bg-zinc-700">Esc</button>
        </div>
        <div wire:loading wire:target="search" class="mt-2 px-2 text-xs text-neutral-600 dark:text-neutral-400">Buscando pedidos e produtos…</div>
        <div id="command-palette-list" role="listbox" aria-label="Resultados da busca" class="mt-3 max-h-[60vh] space-y-0.5 overflow-auto">
            <template x-for="(page,i) in matches" :key="page.href">
                <a role="option" :aria-selected="index===i ? 'true' : 'false'" :href="page.href" x-text="page.label"
                    @mouseenter="index=i"
                    :class="index===i ? 'bg-brand-600 text-white' : 'text-neutral-800 hover:bg-neutral-100 dark:text-neutral-100 dark:hover:bg-zinc-700/60'"
                    class="block rounded-lg px-3 py-2 text-sm transition-colors"></a>
            </template>
            @foreach($results as $url=>$text)
                <a role="option" :aria-selected="index===matches.length+{{ $loop->index }} ? 'true' : 'false'" href="{{ $url }}"
                    @mouseenter="index=matches.length+{{ $loop->index }}"
                    :class="index===matches.length+{{ $loop->index }} ? 'bg-brand-600 text-white' : 'text-neutral-800 hover:bg-neutral-100 dark:text-neutral-100 dark:hover:bg-zinc-700/60'"
                    class="block rounded-lg px-3 py-2 text-sm transition-colors">{{ $text }}</a>
            @endforeach
            @if(!$results)
                <p x-show="!matches.length" role="status" aria-live="polite" class="px-3 py-4 text-center text-sm text-neutral-600 dark:text-neutral-400">Nenhum resultado.</p>
            @endif
        </div>
    </dialog>
</div>
