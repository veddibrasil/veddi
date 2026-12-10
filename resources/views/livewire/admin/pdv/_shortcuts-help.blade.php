{{-- Lista de atalhos do PDV (F1). Estado `shortcutsHelp` e teclas: resources/js/admin/pdv-app.js.
     Aceita $context = 'checkout' (padrão) | 'tables' | 'table-choice' | 'tab-catalog' | 'direct-catalog'. --}}
@php
    $context = $context ?? 'checkout';
    $shortcuts = match ($context) {
        'tables' => array_filter([
            'Digitar nº + Enter' => 'Abrir mesa ou comanda',
            'Shift+Enter' => empty($isWaiter) ? 'Ir direto para fechar mesa/comanda' : null,
            '/' => 'Focar busca rápida de mesa',
            'Alt+1 / 2 / 3' => 'Filtrar: Todas, Ocupadas, Livres',
            'Alt+4' => 'Filtrar: Conta pedida',
            'Alt+K' => empty($isWaiter) ? 'Pular para senhas do totem' : null,
            'Setas + Enter' => 'Navegar entre mesas e abrir',
            'Alt+D' => empty($isWaiter) ? 'Ir para Venda Direta' : null,
            'F1' => 'Abrir ou fechar esta lista',
            'Tab / Enter' => 'Acessar e acionar os demais botões',
        ]),
        'table-choice' => array_filter([
            '1..9' => 'Abrir comanda correspondente',
            'N' => 'Abrir nova comanda nesta mesa',
            'F2' => empty($isWaiter) ? 'Pagar todas as comandas da mesa' : null,
            'Esc' => 'Voltar para o mapa de mesas',
            'F1' => 'Abrir ou fechar esta lista',
            'Tab / Enter' => 'Acessar e acionar os demais botões',
        ]),
        'tab-catalog' => array_filter([
            '/' => 'Buscar produto (use 3*nome para qtd)',
            '↑ / ↓ + Enter' => 'Selecionar e lançar produto da busca',
            'Alt+0..9' => 'Trocar categoria (0 = Todos)',
            '+ / −' => 'Ajustar qtd do último item lançado',
            'Alt+O' => 'Observação de preparo da comanda',
            'Alt+B' => 'Solicitar / imprimir pré-conta',
            'Alt+U' => 'Transferir mesa ou unir comandas',
            'Alt+E' => empty($isWaiter) ? 'Receber e fechar a comanda' : null,
            'Alt+N' => 'Abrir nova comanda nesta mesa',
            'F10' => 'Enviar itens novos à produção',
            'F2' => empty($isWaiter) ? 'Fechar comanda (pagamento)' : null,
            'Esc' => 'Limpar busca/opções; de novo, voltar às mesas',
            'F1' => 'Abrir ou fechar esta lista',
            'Tab / Enter' => 'Acessar e acionar os demais botões',
        ]),
        'direct-catalog' => array_filter([
            '/' => 'Buscar produto (use 3*nome para qtd)',
            '↑ / ↓ + Enter' => 'Selecionar e lançar produto da busca',
            'Alt+0..9' => 'Trocar categoria (0 = Todos)',
            '+ / −' => 'Ajustar qtd do último item lançado',
            'F2' => 'Ir para pagamento',
            'Alt+L' => 'Limpar carrinho',
            'Alt+M' => ! empty($canOpenTabs) ? 'Ir para Mesas/Comandas' : null,
            'Alt+= / Alt+-' => 'Suprimento / Sangria',
            'Alt+F' => 'Fechar caixa',
            'Esc' => 'Limpar busca / fechar opções',
            'F1' => 'Abrir ou fechar esta lista',
            'Tab / Enter' => 'Acessar e acionar os demais botões',
        ]),
        'checkout-table' => [
            'F7 / F8' => 'Dinheiro, Pix para quem paga agora',
            'F9 / F4' => 'Crédito, Débito na maquininha',
            'Alt+M' => 'Maquininha integrada ou registro manual',
            'F10' => 'Receber o valor da pessoa atual',
            'Tab / Shift+Tab' => 'Próximo campo ou campo anterior',
            'Esc' => 'Voltar',
            'F1' => 'Abrir ou fechar esta lista',
        ],
        'checkout-tab-unified', 'checkout-tab-part' => [
            'F7 / F8 / F9 / F4' => 'Dinheiro, Pix, Crédito, Débito',
            'Alt+M' => 'Maquininha integrada ou registro manual',
            'F10' => 'Confirmar recebimento',
            'Esc' => 'Sair do campo; de novo, fechar a janela',
            'Tab / Shift+Tab' => 'Próximo campo ou campo anterior',
            'F1' => 'Abrir ou fechar esta lista',
        ],
        'checkout-tab-split' => [
            'F7 / F8 / F9' => 'Dinheiro, Pix, Cartão para quem paga agora',
            'Alt+M' => 'Maquininha integrada ou registro manual',
            'F10' => 'Receber a pessoa atual; com saldo zero, concluir comanda',
            'Alt+V' => 'Dividir pagamento',
            'Esc' => 'Voltar ao catálogo',
            'Tab / Enter' => 'Acessar e acionar os demais botões',
            'F1' => 'Abrir ou fechar esta lista',
        ],
        default => array_filter([
            'F7 / F8' => 'Dinheiro, Pix',
            'F9 / F4' => 'Cartão de crédito, Cartão de débito',
            'F3' => empty($hideStaff) ? 'Consumo de funcionário' : null,
            'F10' => 'Confirmar (na comanda, também Enviar à produção)',
            'Esc' => 'Sair do campo; de novo, voltar',
            'Tab / Shift+Tab' => 'Próximo campo / anterior',
            'Setas, Espaço' => 'Trocar opção ou marcar',
            'Alt+1 / 2 / 3' => ! empty($orderType) ? 'Balcão, Entrega, Retirar' : null,
            'Alt+2 / 3 / 4' => empty($orderType) ? 'Dividindo: dividir igual em 2, 3 ou 4' : null,
            'Alt+4' => ! empty($orderType) ? 'Dividindo: dividir igual em 4' : null,
            'Alt+C' => 'Cliente (Enter busca)',
            'Alt+X' => 'Desconto',
            'Alt+M' => 'Maquininha integrada ou manual',
            'Alt+P' => ! empty($orderType) ? 'Já pago ou receber na entrega/retirada' : null,
            'Alt+A' => ! empty($orderType) ? 'Agendar pedido' : null,
            'Alt+S / Alt+T' => 'Remover taxa de serviço, couvert',
            'Alt+V' => 'Dividir pagamento',
            'Alt+= / Alt+R' => 'Dividindo: mais uma forma, completar valor',
            'Alt+↓ / Alt+↑' => 'Dividindo: próximo / anterior pagamento',
            'Enter' => 'Nos campos: avançar. Dividindo: próximo pagamento. Na busca: buscar cliente.',
            'F7/F8/F9/F4' => 'Dividindo: valem para o pagamento destacado (F7 de novo: troco)',
            'Alt+N' => 'Nota fiscal',
            'Alt+O' => 'Observação',
            'F1' => 'Abrir ou fechar esta lista',
        ]),
    };
    if (in_array($context, ['checkout', 'checkout-table', 'checkout-tab-split', 'checkout-tab-part', 'checkout-tab-unified'], true)) {
        $shortcuts += [
            'Alt+W / Alt+H' => 'Focar valor atual / dinheiro recebido, quando disponíveis',
            'Alt+K / Alt+B' => 'Cobrança pendente: cancelar na máquina / confirmar que não pagou',
        ];
    }
    if ($context === 'checkout-tab-unified') {
        $shortcuts += [
            'Alt+Q / Alt+I / Alt+G' => 'Quitar comanda / escolher produtos / informar valor',
            'Alt+E' => 'Receber seleção e fechar comanda',
        ];
    }
    if (in_array($context, ['checkout-tab-unified', 'checkout-table'], true)) {
        $shortcuts += ['Alt+← / Alt+→' => 'Comanda anterior / próxima'];
    }
    if ($context === 'checkout-tab-unified') {
        $shortcuts += ['Alt+0' => 'Receber mesa inteira'];
    }
    if ($context === 'awaiting-terminal') {
        $shortcuts = [
            'Alt+K' => 'Cancelar cobrança, quando disponível',
            'Alt+B' => 'Confirmar que cliente não pagou, após conferir',
            'Alt+J' => 'Voltar a aguardar',
            'Alt+D' => 'Deixar para conciliação, quando disponível',
            'Tab / Shift+Tab' => 'Próximo botão / anterior',
            'Enter / Espaço' => 'Acionar botão focado',
            'F1' => 'Abrir ou fechar esta lista',
        ];
    }
@endphp
<div class="relative [@media(pointer:coarse)]:hidden {{ in_array($context, ['checkout', 'checkout-tab-split', 'checkout-table', 'checkout-tab-part', 'checkout-tab-unified', 'awaiting-terminal'], true) ? 'ml-auto' : '' }}">
    <flux:button size="sm" variant="{{ in_array($context, ['checkout', 'checkout-tab-split', 'checkout-table', 'checkout-tab-part', 'checkout-tab-unified', 'awaiting-terminal'], true) ? 'ghost' : 'outline' }}" x-on:click="shortcutsHelp = ! shortcutsHelp" x-bind:aria-expanded="shortcutsHelp" aria-controls="pdv-shortcuts-list-{{ $context }}">
        Atalhos <x-pdv.kbd>F1</x-pdv.kbd>
    </flux:button>
    <div id="pdv-shortcuts-list-{{ $context }}" x-show="shortcutsHelp" x-cloak x-on:click.outside="shortcutsHelp = false"
         class="fixed inset-x-6 top-24 z-40 mt-1 max-h-[60dvh] overflow-y-auto sm:absolute sm:inset-x-auto sm:right-0 sm:top-full sm:w-80 max-w-[calc(100vw-3rem)] rounded-xl border border-neutral-200 bg-white p-3 text-xs shadow-xl dark:border-zinc-700 dark:bg-zinc-900">
        <dl class="space-y-1.5">
            @foreach ($shortcuts as $keys => $action)
                <div class="flex justify-between gap-3">
                    <dt class="shrink-0 font-mono font-semibold text-neutral-800 dark:text-neutral-100">{{ $keys }}</dt>
                    <dd class="text-right text-neutral-600 dark:text-neutral-300">{{ $action }}</dd>
                </div>
            @endforeach
        </dl>
    </div>
</div>
