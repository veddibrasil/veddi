<div class="space-y-6">
    <x-admin.page-header
        title="Novidades"
        description="Atualizações recentes, melhorias e avisos fiscais do Veddi."
    >
        <x-slot:actions>
            @if ($announcements->isNotEmpty())
                <flux:button variant="ghost" wire:click="markAllRead">Marcar todas como lidas</flux:button>
            @endif
        </x-slot:actions>
    </x-admin.page-header>

    @if (session('status'))
        <x-admin.alert type="success">{{ session('status') }}</x-admin.alert>
    @endif

    <div class="space-y-4">
        @forelse ($announcements as $item)
            @php $isRead = in_array($item->id, $readIds, true); @endphp
            <article class="rounded-xl border {{ $isRead ? 'border-zinc-200 dark:border-zinc-800' : 'border-brand-300 dark:border-brand-700' }} bg-white p-5 dark:bg-zinc-900">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <span class="inline-flex rounded-full bg-zinc-100 px-2.5 py-0.5 text-xs font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">
                            {{ \App\Models\PlatformAnnouncement::CATEGORIES[$item->category] ?? $item->category }}
                        </span>
                        @if (! $isRead)
                            <span class="ml-1 inline-flex rounded-full bg-brand-100 px-2 py-0.5 text-xs font-medium text-brand-800 dark:bg-brand-900/50 dark:text-brand-200">Nova</span>
                        @endif
                        <h2 class="mt-2 text-lg font-semibold">{{ $item->title }}</h2>
                        <p class="text-xs text-zinc-600 dark:text-zinc-400">{{ $item->published_at?->format('d/m/Y') }}</p>
                    </div>
                    @if (! $isRead)
                        <flux:button size="sm" variant="ghost" class="max-sm:min-h-11" wire:click="markRead({{ $item->id }})">
                            Marcar como lida
                        </flux:button>
                    @endif
                </div>

                <div class="prose prose-sm mt-3 max-w-none dark:prose-invert">
                    {!! \App\Services\Platform\AnnouncementService::renderMarkdown($item->body_markdown) !!}
                </div>

                @if ($item->help_url)
                    <div class="mt-3">
                        <a href="{{ $item->help_url }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center text-sm font-medium text-brand-700 hover:underline sm:min-h-0 dark:text-brand-300">
                            Ver documentação
                        </a>
                    </div>
                @endif
            </article>
        @empty
            <div class="rounded-xl border border-zinc-200 bg-white p-8 text-center text-sm text-zinc-600 dark:border-zinc-800 dark:text-zinc-400 dark:bg-zinc-900">
                Nenhuma novidade publicada no momento. Quando a equipe do Veddi publicar melhorias e avisos, eles aparecem aqui.
            </div>
        @endforelse
    </div>
</div>
