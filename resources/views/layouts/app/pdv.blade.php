<x-layouts::app.sidebar :title="$title ?? null" body-class="h-dvh overflow-hidden" :order-notifications="false">
    <div data-flux-main class="[grid-area:main] overflow-hidden flex flex-col">
        @include('partials.overdue-banner')
        <x-admin.setup-return class="m-4" />

        <div class="flex-1 min-h-0 flex flex-col overflow-hidden">
            {{ $slot }}
        </div>
    </div>
</x-layouts::app.sidebar>
