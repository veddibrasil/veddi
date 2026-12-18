@if (auth()->user()?->canPauseProducts(app('current.company')))
    <flux:button :href="route('admin.products.pauses')" target="_blank" rel="noopener" variant="outline" size="sm" icon="pause-circle" title="Pausar produtos">
        <span class="max-sm:sr-only">Pausar produtos</span><span class="sr-only"> (abre em nova aba)</span>
    </flux:button>
@endif
