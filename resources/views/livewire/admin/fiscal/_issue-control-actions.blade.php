{{-- Ações da linha do Controle de notas (coluna Ações). --}}
@if($canIssue && $selectable[$order->id])
    <button type="button" wire:click="openIssueOne({{ $order->id }})" wire:loading.attr="disabled" class="inline-flex min-h-8 max-sm:min-h-11 items-center rounded-md px-2 text-xs font-medium text-amber-700 hover:bg-amber-50 dark:text-amber-400 dark:hover:bg-amber-900/20">
        {{ in_array($situation, ['none', 'not_sent'], true) ? 'Emitir' : 'Reemitir' }}
    </button>
@endif
@include('livewire.admin.fiscal._print-button', [
    'note' => $note,
    'class' => 'inline-flex min-h-8 max-sm:min-h-11 items-center rounded-md px-2 text-xs font-medium text-amber-700 hover:bg-amber-50 dark:text-amber-400 dark:hover:bg-amber-900/20',
])
@if($note?->danfe_url || $note?->xml_url)
    <x-admin.row-menu label="Documentos da nota">
        @if($note->danfe_url)
            <flux:menu.item icon="document-text" :href="route('admin.fiscal.document', ['note' => $note->id, 'type' => 'danfe'])" target="_blank">DANFE</flux:menu.item>
        @endif
        @if($note->xml_url)
            <flux:menu.item icon="code-bracket" :href="route('admin.fiscal.document', ['note' => $note->id, 'type' => 'xml'])" target="_blank">XML</flux:menu.item>
        @endif
    </x-admin.row-menu>
@endif
