<div class="space-y-6">
    <x-admin.page-header
        :title="$announcement ? 'Editar novidade' : 'Nova novidade'"
        description="Markdown suportado com sanitização automática."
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

        <flux:textarea wire:model="body_markdown" label="Conteúdo (Markdown)" rows="8" description="Aceita **negrito**, listas e links. HTML e scripts são removidos." required />

        <fieldset class="space-y-2">
            <legend class="text-sm font-medium">Quem vê <span class="font-normal text-zinc-600 dark:text-zinc-400">(vazio = todos)</span></legend>
            <div class="grid grid-cols-2 gap-1 sm:grid-cols-4">
                @foreach (\App\Livewire\SuperAdmin\Announcements\Form::ROLE_OPTIONS as $key => $label)
                    <flux:checkbox wire:model="target_roles" value="{{ $key }}" label="{{ $label }}" />
                @endforeach
            </div>
        </fieldset>

        <fieldset class="space-y-2">
            <legend class="text-sm font-medium">Só empresas com o módulo <span class="font-normal text-zinc-600 dark:text-zinc-400">(vazio = todas)</span></legend>
            <div class="grid grid-cols-2 gap-1 sm:grid-cols-4">
                @foreach ($moduleOptions as $key => $meta)
                    <flux:checkbox wire:model="target_modules" value="{{ $key }}" label="{{ $meta['label'] }}" />
                @endforeach
            </div>
        </fieldset>

        <flux:checkbox wire:model="publishNow" label="Publicar imediatamente" />

        <div class="flex justify-end gap-2">
            <flux:button variant="ghost" class="max-sm:min-h-11" :href="route('superadmin.announcements.index')" wire:navigate>Cancelar</flux:button>
            <flux:button type="submit" variant="primary" class="max-sm:min-h-11" wire:loading.attr="disabled" wire:target="save">Salvar novidade</flux:button>
        </div>
    </form>
</div>
