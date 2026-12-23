@php
    // Fonte única do menu: usada no celular e na barra lateral.
    $docsNav = [
        'Comece aqui' => [
            'primeiros-passos' => 'Primeiros passos',
            'mapa-do-menu' => 'Onde fica cada coisa',
            'visao-geral' => 'Visão Geral',
            'onboarding' => 'Cadastro de Empresa',
            'planos' => 'Planos',
        ],
        'Loja' => [
            'configuracoes' => 'Configurações da empresa',
            'filiais' => 'Filiais & Entrega',
            'funcionamento' => 'Pagamentos, mesas e pausas',
            'impressora' => 'Impressora',
            'maquininha' => 'Maquininha integrada',
        ],
        'Cardápio' => [
            'cardapio' => 'Categorias e produtos',
            'importacao' => 'Importar cardápio',
            'pausar-produtos' => 'Pausar produtos',
            'estoque' => 'Estoque',
            'estoque-insumos' => 'Estoque de insumos',
            'cupons' => 'Cupons',
        ],
        'Vendas' => [
            'chat-pedidos' => 'Chat de Pedidos',
            'painel-admin' => 'Dashboard & Pedidos',
            'aceite' => 'Aceite e alarme',
            'kanban' => 'Kanban de Pedidos',
            'pdv' => 'PDV',
            'totem' => 'Totem',
            'salao' => 'Reservas, fila e garçom',
            'cozinha' => 'Cozinha e impressão',
            'despacho' => 'Entregas próprias',
            'clientes' => 'Clientes e avaliações',
            'escalas' => 'Escalas da equipe',
            'integracoes' => 'iFood, 99Food e Keeta',
            'whatsapp' => 'WhatsApp',
        ],
        'Gestão' => [
            'relatorios' => 'Relatórios',
            'fiscal' => 'Notas Fiscais',
            'financeiro' => 'Módulo Financeiro',
            'carteira' => 'Carteira',
            'faturamento' => 'Assinatura e módulos',
            'pagamentos' => 'Taxas e pagamentos',
            'usuarios' => 'Usuários & Papéis',
        ],
        'Ajuda' => [
            'problemas' => 'Dúvidas e problemas',
        ],
    ];
@endphp

@foreach ($docsNav as $group => $items)
    <p class="col-span-2 text-xs font-bold text-zinc-500 uppercase tracking-widest px-3 mb-2 mt-4 first:mt-0">{{ $group }}</p>
    @foreach ($items as $anchor => $label)
        <a href="#{{ $anchor }}" class="nav-link">{{ $label }}</a>
    @endforeach
@endforeach
