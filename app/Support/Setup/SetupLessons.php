<?php

namespace App\Support\Setup;

/**
 * Catálogo central de ensino ("Aprenda a usar") nos Primeiros Passos.
 * Cada passo (base ou módulo adquirido) referencia a mídia já existente em `public/images/docs/`
 * e um roteiro prático de operação diária, mantendo uma fonte única de conteúdo.
 */
final class SetupLessons
{
    /**
     * @return array<string, array{
     *     title: string,
     *     duration: string,
     *     media: ?string,
     *     summary: string,
     *     steps: list<string>,
     *     tip: string,
     *     docs_anchor: string,
     * }>
     */
    public static function all(): array
    {
        return [
            'empresa' => [
                'title' => 'Identidade da loja e recebimento online',
                'duration' => '2 min',
                'media' => 'configuracoes',
                'summary' => 'Defina nome, prefixo dos pedidos e o e-mail de repasse da Vindi (se aceitar Pix ou cartão online no chat).',
                'steps' => [
                    'Confira o nome e o prefixo que aparecem nos números de pedido.',
                    'Para receber Pix/cartão online no chat, informe o mesmo e-mail da sua conta Vindi.',
                    'Se só recebe na entrega/retirada, desligue os pagamentos online com um clique aqui mesmo.',
                ],
                'tip' => 'Logo, cores e pixels de anúncio podem ser ajustados depois em Configurações → Empresa.',
                'docs_anchor' => '#primeiros-passos',
            ],
            'filial' => [
                'title' => 'Endereço, horários e status da filial',
                'duration' => '2 min',
                'media' => 'filial',
                'summary' => 'Os horários determinam quando o chat aceita pedidos e o endereço aparece para clientes de retirada.',
                'steps' => [
                    'Preencha endereço completo com CEP, número e bairro.',
                    'Revise os dias e horários de atendimento e salve para confirmar.',
                    'Use o botão de pausar loja no topo do painel quando precisar fechar temporariamente.',
                ],
                'tip' => 'Se cadastrou mais de uma loja, salve os dados antes de selecionar outra filial na barra superior.',
                'docs_anchor' => '#filiais',
            ],
            'nova-filial' => [
                'title' => 'Como cadastrar e configurar uma nova filial rapidamente',
                'duration' => '1 min',
                'media' => 'filial',
                'summary' => 'Cadastre uma filial por vez reaproveitando cardápio, horários e formas de pagamento da loja principal.',
                'steps' => [
                    'Preencha o nome e o CEP da nova loja (o endereço completa automaticamente) e confira os horários.',
                    'Deixe marcada a cópia de cardápio e formas de pagamento para não recadastrar tudo do zero.',
                    'Ao salvar, você vai direto para o frete da nova filial — assim que salvar a entrega, ela já pode vender.',
                ],
                'tip' => 'Módulos como PDV, Fiscal e Totem são contratados por filial e podem ser ativados depois em Assinatura.',
                'docs_anchor' => '#filiais',
            ],
            'entrega' => [
                'title' => 'Como configurar frete e áreas de entrega',
                'duration' => '2 min',
                'media' => 'filial',
                'summary' => 'Escolha cobrança por bairro, distância (raio no mapa) ou zonas desenhadas, ou desative se só faz retirada.',
                'steps' => [
                    'Escolha o modelo de frete (valor fixo, por bairro, por distância ou por zona).',
                    'Para frete grátis em algum bairro ou faixa, basta informar valor R$ 0,00.',
                    'Ative a configuração de frete e salve antes de testar no chat.',
                ],
                'tip' => 'Você pode ajustar taxas e prazos de entrega sempre que a demanda mudar.',
                'docs_anchor' => '#filiais',
            ],
            'pagamentos' => [
                'title' => 'Formas de pagamento por canal',
                'duration' => '1 min',
                'media' => 'pagamentos',
                'summary' => 'Separe o que aceita na entrega e na retirada (dinheiro, maquininha na entrega, Pix e cartão online).',
                'steps' => [
                    'Marque apenas os meios que sua equipe realmente aceita em cada modalidade.',
                    'Salve a tela mesmo que mantenha o padrão para confirmar sua configuração.',
                ],
                'tip' => 'Se usar maquininha na entrega, lembre o entregador de levar a máquina nos pedidos marcados.',
                'docs_anchor' => '#pagamentos',
            ],
            'categorias' => [
                'title' => 'Organizando o cardápio em categorias',
                'duration' => '2 min',
                'media' => 'importacao',
                'summary' => 'Categorias bem ordenadas fazem o cliente encontrar os produtos mais vendidos logo no início do chat.',
                'steps' => array_values(array_filter([
                    'Crie grupos curtos e claros (ex.: Combos, Lanches, Bebidas, Sobremesas).',
                    config('ai.menu_import_enabled', true)
                        ? 'Se já tiver cardápio pronto, use a opção de importação com link, foto ou PDF.'
                        : 'Ordene as categorias conforme a prioridade de venda da sua loja.',
                ])),
                'tip' => 'Coloque os campeões de venda ou combos na primeira categoria.',
                'docs_anchor' => '#cardapio',
            ],
            'produtos' => [
                'title' => 'Cadastrando produtos, opcionais e canais',
                'duration' => '3 min',
                'media' => 'importacao',
                'summary' => 'Cada produto define preço, adicionais/opções e em quais canais aparece (Delivery, PDV e Totem).',
                'steps' => [
                    'Cadastre nome, preço, categoria ativa e marque a filial onde o produto é vendido.',
                    'Use grupos de opções para bordas, pontos da carne, sabores e adicionais.',
                    'Para pausar um item que acabou no meio do turno, use o atalho rápido em Pedidos.',
                ],
                'tip' => 'Produtos marcados como disponíveis no Delivery já aparecem imediatamente no link da loja.',
                'docs_anchor' => '#cardapio',
            ],
            'operacao' => [
                'title' => 'Prazo de aceite, agendamento e mesas',
                'duration' => '2 min',
                'media' => 'funcionamento',
                'summary' => 'Controle o tempo máximo para aceitar pedidos antes do cancelamento automático e regras de salão.',
                'steps' => [
                    'Defina o prazo de aceite para evitar pedidos esquecidos esperando confirmação.',
                    'Se usa PDV com salão, cadastre mesas e configure taxa de serviço ou couvert.',
                ],
                'tip' => 'Pedidos que passam do prazo de aceite são cancelados automaticamente para proteger a experiência do cliente.',
                'docs_anchor' => '#funcionamento',
            ],
            'impressora' => [
                'title' => 'Impressão automática de cupons e cozinha',
                'duration' => '3 min',
                'media' => 'impressora',
                'summary' => 'Instale o QZ Tray no computador do caixa/cozinha para imprimir automaticamente ao aceitar pedidos.',
                'steps' => [
                    'Instale o QZ Tray no computador conectado à impressora térmica.',
                    'Cadastre o nome exato da impressora instalada no Windows/Mac.',
                    'Teste uma impressão para confirmar largura (58 mm ou 80 mm) e corte.',
                ],
                'tip' => 'A fila garante que apenas um computador imprima cada via, mesmo com várias abas abertas.',
                'docs_anchor' => '#impressora',
            ],
            'equipe' => [
                'title' => 'Logins e permissões da equipe',
                'duration' => '2 min',
                'media' => 'usuarios',
                'summary' => 'Cada papel abre direto na tela de trabalho (caixa no PDV, cozinha na fila, garçom nas mesas).',
                'steps' => [
                    'Crie um login individual por pessoa para manter o histórico de ações e fechamentos.',
                    'Escolha papéis prontos (Caixa, Cozinha, Bar, Garçom, Entregador) ou crie tipos personalizados.',
                ],
                'tip' => 'Papéis operacionais nunca veem faturamento nem configurações sensíveis da empresa.',
                'docs_anchor' => '#usuarios',
            ],
            'pdv' => [
                'title' => 'Como operar o PDV (balcão, caixa e mesas)',
                'duration' => '3 min',
                'media' => 'pdv',
                'summary' => 'Aprenda o ciclo completo do PDV: liberar produtos, abrir o caixa, registrar vendas e fechar o turno.',
                'steps' => [
                    'Libere abaixo os produtos que serão vendidos no balcão/salão ("Disponível no PDV").',
                    'Abra o terminal em tela cheia e inicie o turno informando o fundo de troco.',
                    'Registre uma venda teste (dinheiro, Pix ou cartão), lance sangrias/suprimentos quando precisar e feche o caixa conferindo os totais.',
                ],
                'tip' => 'Ative a impressão automática para sair cupom do cliente e via de produção da cozinha na hora.',
                'docs_anchor' => '#pdv',
            ],
            'maquininha' => [
                'title' => 'Como usar a maquininha integrada no PDV e Totem',
                'duration' => '2 min',
                'media' => 'maquininha',
                'summary' => 'O valor da venda vai direto do PDV ou Totem para a maquininha, sem digitar valor manualmente.',
                'steps' => [
                    'Vincule a maquininha à filial informando o identificador do terminal.',
                    'No checkout do PDV, escolha crédito, débito ou Pix na máquina para enviar a cobrança.',
                    'Use a conciliação de cartão no menu do PDV caso alguma transação precise de revisão.',
                ],
                'tip' => 'Uma maquininha vinculada ao totem também pode ser usada no PDV (uma cobrança por vez).',
                'docs_anchor' => '#maquininha',
            ],
            'garcom' => [
                'title' => 'Como atender mesas e comandas pelo celular (Garçom)',
                'duration' => '2 min',
                'media' => 'salao',
                'summary' => 'O garçom faz login no próprio celular, abre mesas/comandas e envia pedidos direto para a cozinha/bar.',
                'steps' => [
                    'Cadastre um usuário com o papel Garçom vinculado à filial.',
                    'Cadastre as mesas em Ajustes opcionais → Operação → Mesas e comandas.',
                    'Ao entrar, o garçom vai direto para a tela de Mesas/Comandas sem acesso ao caixa.',
                ],
                'tip' => 'Os pedidos lançados pelo garçom disparam a impressão de cozinha/bar automaticamente.',
                'docs_anchor' => '#salao',
            ],
            'fiscal' => [
                'title' => 'Como configurar e emitir NFC-e (Nota Fiscal)',
                'duration' => '3 min',
                'media' => 'fiscal',
                'summary' => 'Preencha os dados fiscais da filial, suba o certificado A1 e aplique NCM/CFOP em lote nos produtos.',
                'steps' => [
                    'Informe Razão Social, CNPJ, Inscrição Estadual, CSC e ID Token da SEFAZ na aba "Dados fiscais".',
                    'Faça upload do certificado digital A1 (.pfx) com a senha.',
                    'Na aba "Tributação em lote", aplique NCM e CFOP nos produtos (comece em homologação se quiser testar).',
                ],
                'tip' => 'Depois de validado, ligue a emissão automática para emitir NFC-e a cada venda paga sem cliques extras.',
                'docs_anchor' => '#fiscal',
            ],
            'totem' => [
                'title' => 'Como implantar e operar o Totem de autoatendimento',
                'duration' => '3 min',
                'media' => 'totem',
                'summary' => 'O cliente monta o pedido sozinho, paga por Pix, cartão ou no caixa e acompanha a senha na TV.',
                'steps' => [
                    'Cadastre o totem na aba "Totens", defina formas de pagamento, PIN administrativo e visual.',
                    'Na aba "Liberar produtos", marque quais itens aparecem no totem.',
                    'Abra /totem/parear no tablet/totem, digite o código de pareamento e abra o painel de senhas na TV.',
                ],
                'tip' => 'Pedidos do totem só vão para a cozinha e impressão depois de pagos, evitando desperdício.',
                'docs_anchor' => '#totem',
            ],
            'estoque' => [
                'title' => 'Como controlar insumos, XML de NF-e e CMV',
                'duration' => '4 min',
                'media' => 'estoque-insumos',
                'summary' => 'Baixe ingredientes automaticamente a cada venda, importe notas de compra e acompanhe o custo real (CMV).',
                'steps' => [
                    'Cadastre seus insumos na aba "Itens de estoque" (ou importe rápido com "Usar lista pronta").',
                    'Lance a primeira compra (pode subir o XML da NF-e) ou feche a contagem inicial.',
                    'Na aba "Fichas pendentes", ligue os ingredientes usados em cada produto vendido.',
                ],
                'tip' => 'Com duas contagens fechadas no período, o relatório de custos calcula o CMV real e aponta divergências.',
                'docs_anchor' => '#estoque-insumos',
            ],
            'entregas' => [
                'title' => 'Como operar o Despacho e App dos Entregadores',
                'duration' => '3 min',
                'media' => 'despacho',
                'summary' => 'Agrupe pedidos prontos em rotas, acompanhe entregadores em tempo real e feche o acerto do turno.',
                'steps' => [
                    'Cadastre seus entregadores próprios abaixo (com modelo de pagamento por turno, entrega ou km).',
                    'Vincule um login com papel "Entregador" para usar o app /entregador ou deixe "Sem app" para controle manual.',
                    'Quando os pedidos ficarem prontos, monte a rota no Despacho e feche o acerto ao fim do expediente.',
                ],
                'tip' => 'Você também pode registrar vales/adiantamentos que são descontados automaticamente no fechamento do entregador.',
                'docs_anchor' => '#despacho',
            ],
            'financeiro' => [
                'title' => 'Como usar o Financeiro (contas, taxas, conciliação e DRE)',
                'duration' => '4 min',
                'media' => 'financeiro',
                'summary' => 'Suas vendas, recebíveis e compras entram sozinhos no financeiro: basta cadastrar suas contas e taxas.',
                'steps' => [
                    'Na aba "Contas bancárias", cadastre sua conta corrente/cartão com o saldo inicial.',
                    'Na aba "Taxas e marketplaces", informe as taxas da maquininha e comissões/prazos de iFood, 99Food e Keeta.',
                    'No dia a dia, importe o extrato OFX/CSV na Conciliação e acompanhe Fluxo de Caixa, DRE e Impostos.',
                ],
                'tip' => 'Você pode convidar seu contador em Financeiro → Contador para baixar relatórios e pacotes mensais sem alterar dados.',
                'docs_anchor' => '#financeiro',
            ],
            'integracoes' => [
                'title' => 'Como receber pedidos de iFood, 99Food, Keeta e API',
                'duration' => '3 min',
                'media' => 'integracoes',
                'summary' => 'Centralize pedidos dos marketplaces no mesmo painel, com o mesmo aceite, alarme e impressão.',
                'steps' => [
                    'Escolha a aba do canal desejado e siga o fluxo de autorização da filial.',
                    'Após conectar, publique ou vincule os códigos do cardápio para receber pedidos automaticamente.',
                    'Aceite, avance etapas e acompanhe tudo na tela única de Pedidos.',
                ],
                'tip' => 'Pausar um produto no painel sincroniza a disponibilidade nos marketplaces conectados.',
                'docs_anchor' => '#integracoes',
            ],
            'teste' => [
                'title' => 'Testando a loja ponta a ponta antes de divulgar',
                'duration' => '2 min',
                'media' => 'chat',
                'summary' => 'Simule um cliente real fazendo um pedido pelo link da loja para conferir frete, cardápio e aceite.',
                'steps' => [
                    'Abra o link da loja em outra aba ou pelo QR code no celular.',
                    'Monte um pedido escolhendo pagamento na entrega/retirada (não gera cobrança).',
                    'Aceite o pedido aqui embaixo para concluir o teste e depois cancele o pedido teste.',
                ],
                'tip' => 'Depois de aprovar o teste, coloque o link da loja na bio do Instagram e na resposta automática do WhatsApp.',
                'docs_anchor' => '#primeiros-passos',
            ],
        ];
    }

    /**
     * @return array{title: string, duration: string, media: ?string, summary: string, steps: list<string>, tip: string, docs_anchor: string}|null
     */
    public static function for(string $stepKey): ?array
    {
        return self::all()[$stepKey] ?? null;
    }

    /**
     * Resolve caminhos reais de vídeo/imagem em `public/images/docs/` para o passo, sem links quebrados.
     *
     * @return array{video: ?string, image: ?string}
     */
    public static function mediaFiles(string $stepKey): array
    {
        $base = self::for($stepKey)['media'] ?? null;

        if (! $base) {
            return ['video' => null, 'image' => null];
        }

        $videoPath = "images/docs/{$base}.mp4";
        $imagePath = "images/docs/{$base}.png";

        return [
            'video' => is_file(public_path($videoPath)) ? asset($videoPath) : null,
            'image' => is_file(public_path($imagePath)) ? asset($imagePath) : null,
        ];
    }
}
