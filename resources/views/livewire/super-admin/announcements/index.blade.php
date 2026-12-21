<div class="space-y-6">
    <x-admin.page-header
        title="Novidades da Plataforma"
        description="Publique comunicados e atualizações segmentadas por papel ou módulo."
    >
        <x-slot:actions>
            <flux:button variant="primary" :href="route('superadmin.announcements.create')" wire:navigate>
                Nova novidade
            </flux:button>
        </x-slot:actions>
    </x-admin.page-header>

    @if (session('status'))
        <x-admin.alert type="success">{{ session('status') }}</x-admin.alert>
    @endif

    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <table class="table-stack w-full text-left text-sm">
            <thead class="border-b border-zinc-200 bg-zinc-50 text-xs uppercase text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800/50">
                <tr>
                    <th class="px-4 py-3">Título</th>
                    <th class="px-4 py-3">Categoria</th>
                    <th class="px-4 py-3">Status</th>
                    <th class="px-4 py-3">Leituras</th>
                    <th class="px-4 py-3 text-right">Ações</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-800">
                @forelse ($announcements as $item)
                    <tr>
                        <td class="px-4 py-3" data-label="Título">
                            <div class="font-medium">{{ $item->title }}</div>
                            <div class="text-xs text-zinc-600 dark:text-zinc-400">{{ $item->summary }}</div>
                        </td>
                        <td class="px-4 py-3" data-label="Categoria">
                            {{ \App\Models\PlatformAnnouncement::CATEGORIES[$item->category] ?? $item->category }}
                        </td>
                        <td class="px-4 py-3" data-label="Status">
                            @if ($item->published_at)
                                <span class="text-emerald-700 dark:text-emerald-400">Publicado em {{ $item->published_at->format('d/m/Y') }}</span>
                            @else
                                <span class="text-zinc-600 dark:text-zinc-400">Rascunho</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 num" data-label="Leituras">{{ $item->reads_count }}</td>
                        <td class="px-4 py-3 text-right space-x-2" data-label="Ações">
                            <a href="{{ route('superadmin.announcements.edit', $item) }}" wire:navigate class="inline-flex min-h-11 items-center px-2 text-brand-700 hover:underline sm:min-h-8 dark:text-brand-300">Editar</a>
                            <button type="button" wire:click="togglePublish({{ $item->id }})" class="inline-flex min-h-11 items-center px-2 text-zinc-700 hover:underline sm:min-h-8 dark:text-zinc-300">
                                {{ $item->published_at ? 'Despublicar' : 'Publicar' }}
                            </button>
                            <button type="button" wire:click="deleteAnnouncement({{ $item->id }})" wire:confirm="Remover esta novidade?" class="inline-flex min-h-11 items-center px-2 text-red-700 hover:underline sm:min-h-8 dark:text-red-400">
                                Remover
                            </button>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-4 py-8 text-center text-zinc-600 dark:text-zinc-400">Nenhuma novidade cadastrada. Clique em "Nova novidade" para publicar a primeira.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
