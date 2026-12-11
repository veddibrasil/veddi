<div x-enter-next="$wire.save()" class="w-full space-y-6">
    <x-admin.unsaved-guard :dirty-on="['addBlock', 'removeBlock', 'moveBlock']" :ignore="['previewCompanyId']" />
    <x-admin.page-header
        :back-route="route('superadmin.marketing.templates.index')"
        back-label="Voltar para templates"
        :title="$templateId ? 'Editar template' : 'Novo template'"
        description="Monte o layout com blocos; as campanhas copiam o conteúdo."
    />

    <div class="grid grid-cols-1 xl:grid-cols-2 gap-6 items-start">
        <div class="space-y-6">
            <div class="bg-white border rounded-xl shadow-sm p-6 space-y-4 dark:bg-zinc-800 dark:border-zinc-700">
                <div>
                    <flux:input wire:model="name" label="Nome" placeholder="Ex.: Novidade do produto" />
                </div>
                <div>
                    <flux:input wire:model="subjectDefault" label="Assunto padrão (opcional)" />
                </div>
                <div>
                    <flux:input wire:model.live.debounce.600ms="preheaderDefault" label="Pré-cabeçalho padrão (opcional)" />
                </div>
            </div>

            <div class="bg-white border rounded-xl shadow-sm p-6 dark:bg-zinc-800 dark:border-zinc-700">
                @include('livewire.super-admin.marketing.partials.block-editor')
            </div>

            <div class="flex justify-end gap-2">
                <flux:button :href="route('superadmin.marketing.templates.index')" wire:navigate variant="ghost">Cancelar</flux:button>
                <flux:button variant="primary" wire:click="save" wire:loading.attr="disabled">Salvar template</flux:button>
            </div>
        </div>

        <div class="bg-white border rounded-xl shadow-sm p-6 space-y-3 dark:bg-zinc-800 dark:border-zinc-700 xl:sticky xl:top-4">
            <h2 class="font-semibold text-neutral-700 text-sm uppercase tracking-wide dark:text-neutral-300">Preview</h2>
            @include('livewire.super-admin.marketing.partials.preview', ['previewCompanies' => $this->previewCompanies])
        </div>
    </div>
</div>
