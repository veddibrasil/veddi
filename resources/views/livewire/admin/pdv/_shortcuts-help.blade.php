{{-- Lista de atalhos do checkout (F1). Estado `shortcutsHelp` e teclas: resources/js/admin/pdv-app.js. --}}
@php
    $shortcuts = array_filter([
        'F7 / F8 / F9' => 'Dinheiro, Pix, Cartão',
        'F9 de novo' => 'Crédito ou Débito',
        'F10' => 'Confirmar',
        'Esc' => 'Sair do campo; de novo, voltar',
        'Tab / Shift+Tab' => 'Próximo campo / anterior',
        'Setas, Espaço' => 'Trocar opção ou marcar',
        'Alt+1 / 2 / 3' => ! empty($orderType) ? 'Balcão, Entrega, Retirar' : null,
        'Alt+C' => 'Cliente (Enter busca)',
        'Alt+X' => 'Desconto',
        'Alt+V' => 'Dividir pagamento',
        'Alt+N' => 'Nota fiscal',
        'Alt+O' => 'Observação',
        'F1' => 'Abrir ou fechar esta lista',
    ]);
@endphp
<div class="relative ml-auto [@media(pointer:coarse)]:hidden">
    <flux:button size="sm" variant="ghost" x-on:click="shortcutsHelp = ! shortcutsHelp" x-bind:aria-expanded="shortcutsHelp" aria-controls="pdv-shortcuts-list">
        Atalhos <x-pdv.kbd>F1</x-pdv.kbd>
    </flux:button>
    <div id="pdv-shortcuts-list" x-show="shortcutsHelp" x-cloak x-on:click.outside="shortcutsHelp = false"
         class="absolute right-0 top-full z-10 mt-1 w-80 rounded-xl border border-neutral-200 bg-white p-3 text-xs shadow-xl dark:border-zinc-700 dark:bg-zinc-900">
        <dl class="space-y-1.5">
            @foreach ($shortcuts as $keys => $action)
                <div class="flex justify-between gap-3">
                    <dt class="font-mono font-semibold text-neutral-800 dark:text-neutral-100">{{ $keys }}</dt>
                    <dd class="text-right text-neutral-600 dark:text-neutral-300">{{ $action }}</dd>
                </div>
            @endforeach
        </dl>
    </div>
</div>
