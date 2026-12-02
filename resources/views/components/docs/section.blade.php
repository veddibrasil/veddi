@props(['id', 'title', 'icon' => 'book-open', 'subtitle' => null, 'path' => null, 'roles' => []])

<section id="{{ $id }}" class="scroll-mt-20">
    <div class="section-card">
        <div class="section-head">
            <div class="p-2.5 rounded-xl bg-purple-100 shrink-0">
                <flux:icon :name="$icon" class="size-6 text-purple-700" />
            </div>
            <div class="min-w-0">
                <h2 class="text-xl font-bold text-zinc-900">{{ $title }}</h2>
                @if ($subtitle || $path)
                    <p class="mt-1 text-sm text-zinc-500">
                        {{ $subtitle }}
                        @if ($path)
                            <span class="font-mono text-purple-700 text-xs">{{ $path }}</span>
                        @endif
                    </p>
                @endif
                @if ($roles)
                    <div class="flex flex-wrap gap-2 mt-2">
                        @foreach ($roles as $role)
                            <span class="badge bg-purple-100 text-purple-700">{{ $role }}</span>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
        <div class="mt-5 space-y-3">
            {{ $slot }}
        </div>
    </div>
</section>
