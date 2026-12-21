<div class="space-y-6">
    <x-admin.page-header
        :title="$announcement ? 'Editar novidade' : 'Nova novidade'"
        subtitle="Markdown suportado com sanitização automática."
    />

    <form wire:submit="save" class="max-w-3xl space-y-4 rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-700 dark:bg-zinc-900">
        <flux:input wire:model="title" label="Título" required />
        <flux:input wire:model="summary" label="Resumo curto" required />

        <div class="grid gap-4 md:grid-cols-2">
            <flux:select wire:model="category" label="Categoria">
                @foreach (\App\Models\PlatformAnnouncement::CATEGORIES as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </flux:select>
            <flux:input wire:model="help_url" label="Link de ajuda (opcional)" type="url" />
        </div>

        <flux:textarea wire:model="body_markdown" label="Conteúdo (Markdown)" rows="8" required />

        <flux:checkbox wire:model="publishNow" label="Publicar imediatamente" />

        <div class="flex justify-end gap-2">
            <flux:button variant="ghost" :href="route('superadmin.announcements.index')" wire:navigate>Cancelar</flux:button>
            <flux:button type="submit" variant="primary">Salvar novidade</flux:button>
        </div>
    </form>
</div>
