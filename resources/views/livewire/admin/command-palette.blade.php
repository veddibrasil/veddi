<div x-data="{
    pages: [], term: '', index: 0,
    open() {
        // O índice escondido (abas de módulo, seções de filial) vem primeiro: o rótulo com o caminho vence o da sidebar.
        this.pages = Array.from(document.querySelectorAll('[data-palette-index] a[href], [data-flux-sidebar] a[href]'))
            .filter(a => a.textContent.trim() && a.origin === location.origin)
            .map(a => ({label:a.textContent.trim(), href:a.href}))
            .filter((p,i,all) => all.findIndex(q => q.href === p.href) === i)
        this.index = 0
        this.$refs.dialog.showModal()
        this.$refs.search.focus()
    },
    get matches() { return this.pages.filter(p => p.label.toLowerCase().includes(this.term.toLowerCase())).slice(0,10) },
    move(n) {
        const items = this.$refs.dialog.querySelectorAll('a')
        this.index = (this.index+n+items.length) % (items.length || 1)
        items[this.index]?.scrollIntoView({block:'nearest'})
    }
}" @keydown.window="if (($event.metaKey || $event.ctrlKey) && $event.key.toLowerCase() === 'k') { $event.preventDefault(); open() }">
    {{-- Fica na barra do topo: campo de busca no computador, só a lupa no celular. --}}
    <button type="button" @click="open()" aria-label="Buscar no painel" aria-keyshortcuts="Control+K Meta+K"
        class="flex h-9 items-center gap-2 rounded-lg border border-zinc-200 bg-white px-2.5 text-sm text-zinc-500 transition hover:border-zinc-300 hover:text-zinc-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-600 sm:w-64 lg:w-80 dark:border-white/10 dark:bg-white/5 dark:text-zinc-400 dark:hover:text-white">
        <flux:icon.magnifying-glass variant="mini" class="shrink-0" />
        <span class="truncate max-sm:sr-only">Buscar telas, pedidos e produtos</span>
        <kbd class="ms-auto shrink-0 rounded border border-zinc-200 px-1.5 font-sans text-xs text-zinc-500 max-sm:hidden dark:border-white/15 dark:text-zinc-400" x-text="/Mac|iP(hone|ad)/.test(navigator.platform) ? '⌘ K' : 'Ctrl K'">Ctrl K</kbd>
    </button>
    <dialog x-ref="dialog" aria-label="Buscar no painel" class="m-auto w-full max-w-lg rounded-xl border border-neutral-200 bg-white p-4 text-neutral-900 shadow-xl backdrop:bg-black/50 dark:border-[#1e2f4f] dark:bg-[#131f30] dark:text-white"
        wire:ignore.self @keydown.down.prevent="move(1)" @keydown.up.prevent="move(-1)"
        @keydown.enter.prevent="$refs.dialog.querySelectorAll('a')[index]?.click()" @click.self="$el.close()">
        <div class="flex gap-3">
            <input aria-label="Buscar telas, pedidos ou produtos" placeholder="Telas, pedidos ou produtos" x-ref="search"
                class="w-full rounded-lg border bg-transparent p-2" wire:model.live.debounce.200ms="search" x-model="term" @input="index=0">
            <button type="button" @click="$refs.dialog.close()">Esc</button>
        </div>
        <div class="mt-3 max-h-[60vh] overflow-auto">
            <template x-for="(page,i) in matches" :key="page.href">
                <a :href="page.href" x-text="page.label" :class="{'bg-brand-600 text-white':index===i}" class="block rounded p-2"></a>
            </template>
            @foreach($results as $url=>$text)
                <a href="{{ $url }}" :class="{'bg-brand-600 text-white':index===matches.length+{{ $loop->index }}}" class="block rounded p-2">{{ $text }}</a>
            @endforeach
            @if(!$results)<p x-show="!matches.length" class="p-2">Nenhum resultado.</p>@endif
        </div>
    </dialog>
</div>
