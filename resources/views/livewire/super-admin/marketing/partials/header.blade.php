{{-- Cabeçalho das telas de e-mail marketing: título, descrição e ação opcional. --}}
<div class="space-y-4">
    <x-admin.page-header :title="$title" :description="$description ?? null">
        @isset($actionRoute)
            <x-slot:actions>
                <x-admin.button icon="plus" :href="route($actionRoute)" wire:navigate>{{ $actionLabel }}</x-admin.button>
            </x-slot:actions>
        @endisset
    </x-admin.page-header>
    @include('livewire.super-admin.marketing.partials.nav')
</div>
