@props(['context' => 'products', 'expanded' => false])

@php
    $steps = [
        1 => [
            'label' => 'Categorias',
            'title' => 'Organize as categorias',
            'intro' => 'Categoria é a seção do cardápio que reúne produtos parecidos. Comece com poucas: Lanches, Bebidas e Sobremesas.',
            'fields' => [
                'Nome' => 'É o título que o cliente vê. Exemplo: Lanches.',
                'Ordem' => 'Números menores aparecem primeiro. Use 0, 1 e 2 para organizar as seções.',
                'Estação' => 'Define o destino no preparo: Cozinha, Bar ou Ambos. Não altera o preço.',
                'Categoria ativa' => 'Desmarque para esconder a categoria e seus produtos do cardápio sem apagar o cadastro.',
            ],
            'example' => 'Crie a categoria Lanches, deixe ativa e clique em Adicionar. Depois cadastre o primeiro produto.',
        ],
        2 => [
            'label' => 'Produto',
            'title' => 'Cadastre o primeiro produto',
            'intro' => 'Comece pelo básico: nome, categoria e preço. Foto e descrição ajudam o cliente a escolher.',
            'fields' => [
                'Nome do produto' => 'Use um nome claro, como X-salada. Este nome aparece para o cliente e nos pedidos.',
                'Preço base (R$)' => 'Valor de uma unidade, antes dos acréscimos. Exemplo: 20,00 para um lanche de R$ 20.',
                'Preço definido pelas variações' => 'Ative se cada tamanho tem um preço. Ativar zera o preço base atual. O primeiro grupo de opções define o preço total; os demais são acréscimos.',
                'Preço promocional' => 'Por valor: informe o novo preço. Por porcentagem: informe o desconto. Exemplo: 10% sobre R$ 20 resulta em R$ 18.',
                'Categoria' => 'Escolha a seção do cardápio. O botão + cria uma categoria sem sair do produto.',
                'Ordem de exibição' => 'Números menores colocam o produto antes dos demais na categoria. Você também pode usar Reordenar na lista de Produtos.',
                'Código de barras (opcional)' => 'Ajuda a localizar o produto com leitor no PDV e no estoque de revenda. Não é necessário para montar o cardápio.',
                'Descrição (opcional)' => 'Explique ingredientes, tamanho e o que acompanha. Exemplo: pão, hambúrguer, queijo, alface e tomate.',
                'Imagem' => 'Envie uma foto do produto de até 2 MB. Para iFood, use JPG ou PNG. Confira a foto antes de salvar.',
            ],
            'example' => 'X-salada, categoria Lanches, preço R$ 20. Sem variações nem adicionais, uma unidade custa R$ 20.',
        ],
        3 => [
            'label' => 'Opções',
            'title' => 'Adicione opções, se precisar',
            'intro' => 'Grupos são perguntas ao cliente, como “Quer adicionais?”. As opções são as respostas, como Bacon e Queijo. Um produto simples pode ficar sem grupos.',
            'fields' => [
                'Novo grupo / Usar existente' => 'Crie uma pergunta ou reutilize um grupo. Atenção: editar um grupo compartilhado também altera os outros produtos que o usam.',
                'Nome do grupo e da opção' => 'Escreva a pergunta no grupo e cada escolha nas opções. Exemplo: Tamanho; Pequeno, Médio e Grande.',
                'Quantidade mínima / máxima' => 'Limitam a soma das escolhas do grupo. Mínimo 1 exige uma escolha; mínimo 0 permite nenhuma. Máximo 2 permite até duas unidades.',
                'Permitir “Não quero”' => 'Oferece um atalho para pular este grupo no chat. Deixe desligado quando a escolha for obrigatória.',
                'Acréscimo (R$)' => 'Soma ao preço por unidade escolhida. Zero não muda o preço. No primeiro grupo de variações, Preço (R$) é o valor total da variação.',
                'Máx. opção' => 'Limita quantas unidades da mesma opção o cliente pode escolher, respeitando também o máximo do grupo.',
                'Quantidades fixas / Qtd. fixa' => 'Use para quantidades que o cliente não pode alterar. Nesse modo, o preço da opção usa o preço base multiplicado pela quantidade fixa.',
                'Descrição, imagem e opção ativa' => 'Detalham cada escolha. Pause uma opção indisponível sem precisar apagar o cadastro.',
            ],
            'example' => 'X-salada de R$ 20 + 1 Bacon de R$ 3 = R$ 23. Para adicionais opcionais, use mínimo 0 e máximo 2.',
        ],
        4 => [
            'label' => 'Vendas',
            'title' => 'Escolha onde vender',
            'intro' => 'Cadastrar e salvar não basta para aparecer em toda loja. Confira produto, categoria, canais e filiais.',
            'fields' => [
                'Produto ativo' => 'Precisa estar marcado para vender. Desativar impede a venda em todos os canais.',
                'Onde vender' => 'Delivery mostra no chat da loja; PDV libera no caixa; Totem libera no autoatendimento. Os canais aparecem conforme os módulos da empresa.',
                'iFood, 99Food e Keeta' => 'Controlam a disponibilidade nas integrações configuradas. Confira também a sincronização na tela da integração.',
                'Sugerir no Totem' => 'Oferece o produto antes de finalizar o pedido no totem.',
                'Horário na Keeta' => 'Restringe este produto aos dias e horários informados na Keeta.',
                'Disponível nas filiais' => 'Marque cada filial que venderá o produto. Sem vínculo com a filial, ele não aparece no cardápio dela.',
                'Controlar estoque' => 'No cadastro, permite informar o saldo inicial em cada filial marcada. Quantidade mínima define o limite para alerta. Depois, gerencie na tela Estoque.',
            ],
            'example' => 'Para vender no chat da Matriz: categoria ativa, produto ativo, Disponível no Delivery e filial Matriz marcada. Confira também o estoque.',
        ],
        5 => [
            'label' => 'Revisão',
            'title' => 'Salve e confira como cliente',
            'intro' => 'Revise nome, preço, escolhas e disponibilidade. Depois clique em Criar produto ou Salvar alterações, no fim do formulário.',
            'fields' => [
                'Conferência do preço' => 'Teste uma unidade sem adicionais e outra com adicionais. Se usa variações, confira o valor de cada tamanho.',
                'Conferência do cardápio' => 'Abra o link da loja da filial desejada. Confira a categoria, a foto, a descrição e as opções do produto.',
                'Produto não apareceu?' => 'Confira categoria ativa, produto ativo, canal Delivery, filial marcada e estoque disponível. Salve as alterações e abra o cardápio novamente.',
                'Dados fiscais' => 'São usados na emissão de notas e têm instruções na própria seção. O cadastro geral vale para as filiais; exceções ajustam a tributação por filial.',
                'Alterações futuras' => 'Volte a Produtos para editar, pausar ou reordenar. Este guia continua disponível para consulta.',
            ],
            'example' => 'Confira o pedido antes de confirmar. Se enviar um pedido de teste, ele entra na operação da loja e precisa ser tratado pela equipe.',
        ],
    ];
    $initialStep = $context === 'categories' ? 1 : 2;
@endphp

<details @if($expanded) open @endif data-menu-guide data-no-enter-next wire:key="menu-guide-{{ $context }}"
    x-data="{ step: {{ $initialStep }} }"
    class="rounded-xl border border-purple-200 bg-white dark:border-purple-800 dark:bg-zinc-800">
    <summary class="min-h-11 cursor-pointer rounded-xl px-4 py-3 text-sm font-semibold text-purple-900 focus-visible:outline-2 focus-visible:outline-purple-600 dark:text-purple-200">
        <span class="inline-flex flex-col gap-0.5 align-middle">
            <span>Como montar meu cardápio</span>
            <span class="font-normal text-neutral-600 dark:text-neutral-300">Passo a passo e ajuda dos campos</span>
        </span>
    </summary>
    <div class="space-y-4 border-t border-purple-100 p-4 dark:border-purple-900">
        <p class="text-sm text-neutral-600 dark:text-neutral-300">Escolha uma etapa para consultar. O guia não altera nem salva seu cadastro.</p>
        <nav aria-label="Passos para montar o cardápio">
            <ol class="grid grid-cols-5 gap-1 sm:gap-2">
                @foreach($steps as $number => $lesson)
                    <li class="min-w-0">
                        <button type="button" x-on:click="step = {{ $number }}"
                            x-bind:aria-current="step === {{ $number }} ? 'step' : null"
                            x-bind:class="step === {{ $number }} ? 'bg-purple-100 text-purple-950 dark:bg-purple-900 dark:text-purple-100' : 'text-neutral-700 dark:text-neutral-200'"
                            class="flex min-h-16 h-full w-full flex-col items-center justify-center gap-1 rounded-lg border border-neutral-200 px-1 py-2 text-center text-[11px] font-medium sm:text-sm focus-visible:outline-2 focus-visible:outline-purple-600 dark:border-zinc-600">
                            <span class="text-sm font-semibold">{{ $number }}.</span>
                            <span>{{ $lesson['label'] }}</span>
                        </button>
                    </li>
                @endforeach
            </ol>
        </nav>
        <p aria-live="polite" aria-atomic="true" class="text-sm font-medium text-purple-900 dark:text-purple-200">
            Passo <span x-text="step">{{ $initialStep }}</span> de 5
        </p>
        @foreach($steps as $number => $lesson)
            <section x-show="step === {{ $number }}" @if($number !== $initialStep) style="display: none" @endif
                aria-labelledby="menu-lesson-{{ $context }}-{{ $number }}" class="space-y-3">
                <h2 id="menu-lesson-{{ $context }}-{{ $number }}" x-ref="lesson-{{ $number }}" tabindex="-1"
                    class="text-base font-semibold text-neutral-900 focus-visible:outline-2 focus-visible:outline-purple-600 dark:text-neutral-100">{{ $lesson['title'] }}</h2>
                <p class="max-w-3xl text-sm leading-relaxed text-neutral-700 dark:text-neutral-200">{{ $lesson['intro'] }}</p>
                <p class="rounded-lg bg-purple-50 p-3 text-sm text-purple-950 dark:bg-purple-950 dark:text-purple-100"><strong>Na prática:</strong> {{ $lesson['example'] }}</p>
                <details class="rounded-lg border border-neutral-200 dark:border-zinc-600">
                    <summary class="min-h-11 cursor-pointer px-3 py-2 text-sm font-medium text-neutral-800 focus-visible:outline-2 focus-visible:outline-purple-600 dark:text-neutral-100">O que cada campo faz neste passo</summary>
                    <dl class="grid gap-4 border-t border-neutral-200 p-3 text-sm leading-relaxed sm:grid-cols-2 dark:border-zinc-600">
                        @foreach($lesson['fields'] as $label => $description)
                            <div>
                                <dt class="font-semibold text-neutral-800 dark:text-neutral-100">{{ $label }}</dt>
                                <dd class="mt-1 text-neutral-600 dark:text-neutral-300">{{ $description }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </details>
                <div class="flex flex-wrap gap-2">
                    @if($number === 1)
                        @if($context === 'categories')
                            @if(auth()->user()?->isSuperAdmin() || (app()->bound('current.company') && auth()->user()?->can('create', \App\Models\ProductCategory::class)))
                                <flux:button href="#menu-category-form" size="sm" class="min-h-11">Ir para o cadastro de categoria</flux:button>
                            @endif
                        @else
                            @if(auth()->user()?->isSuperAdmin() || (app()->bound('current.company') && auth()->user()?->can('viewAny', \App\Models\ProductCategory::class)))
                                <flux:button :href="route('admin.categories.index')" size="sm" class="min-h-11">Abrir categorias</flux:button>
                            @endif
                        @endif
                    @elseif($context === 'form')
                        @php
                            $target = match($number) { 2 => 'menu-product-info', 3 => 'menu-product-options', 4 => 'menu-product-availability', default => 'menu-product-save' };
                            $action = match($number) { 2 => 'Preencher produto', 3 => 'Configurar opções', 4 => 'Escolher onde vender', default => 'Ir para salvar produto' };
                        @endphp
                        <flux:button href="#{{ $target }}" size="sm" class="min-h-11">{{ $action }}</flux:button>
                    @elseif($number === 2)
                        @if(auth()->user()?->isSuperAdmin() || (app()->bound('current.company') && auth()->user()?->can('create', \App\Models\Product::class)))
                            <flux:button :href="route('admin.products.create')" size="sm" class="min-h-11">Cadastrar produto</flux:button>
                        @endif
                    @endif
                </div>
            </section>
        @endforeach
        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-neutral-200 pt-3 dark:border-zinc-600">
            <flux:button type="button" size="sm" class="min-h-11" x-bind:disabled="step === 1"
                x-on:click="step--; $nextTick(() => $refs['lesson-' + step].focus())">Passo anterior</flux:button>
            <flux:button type="button" variant="primary" size="sm" class="min-h-11" x-bind:disabled="step === 5"
                x-on:click="step++; $nextTick(() => $refs['lesson-' + step].focus())">Próximo passo</flux:button>
        </div>
    </div>
</details>
