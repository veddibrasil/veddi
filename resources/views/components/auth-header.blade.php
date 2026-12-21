@props([
    'title',
    'description',
])

<div class="flex w-full flex-col text-center">
    <flux:heading level="1" size="xl">{{ $title }}</flux:heading>
    <flux:subheading>{{ $description }}</flux:subheading>
</div>
