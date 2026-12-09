# Teste de ponta a ponta: cadastro, primeiros passos e operação

Data: 02/12/2026. Branch `feat/totem-autoatendimento` (alterações ainda sem commit).

## Resultado

Rodada final, depois das correções dos achados A1 a A7:

| Conjunto | Resultado |
|---|---|
| Navegador (Playwright), rodada única do zero | 448 verificações, 448 passaram |
| Suíte do projeto (Pest) | 3858 passaram, 0 falharam, 2 pulados |

A primeira rodada, antes das correções, teve 437 verificações e 1 falha (A2). A tabela por bloco abaixo é dessa primeira rodada.

## Como foi testado

- Banco SQLite descartável; o MySQL do `.env` não foi usado.
- Asaas simulado; as demais chamadas HTTP do servidor bloqueadas; uploads em pasta temporária no lugar do S3.
- `APP_DEBUG=false`, fila em banco (sem processar os jobs).
- Módulos PDV, Fiscal e Totem ligados pelo Super Admin; Garçom direto no banco.
- Mapas, CEP e blocos de mapa vêm dos serviços públicos reais, pelo navegador.

## Pontos validados

| Bloco | OK | Falha |
|---|---|---|
| Cadastro público: Grátis / Essencial / PRO | 21 / 26 / 26 | 0 |
| Guia de primeiros passos: Grátis / Essencial / PRO | 66 / 65 / 66 | 0 |
| Limite de filiais (Grátis, Essencial) | 4 | 0 |
| Filiais no PRO: criação, cópia de cardápio, limite, seletor, exclusão | 11 | 0 |
| Usuários e tipos de usuário | 14 | 0 |
| Cupons | 5 | 0 |
| Estoque | 6 | 0 |
| Pausas e feriados | 6 | 0 |
| Perfis de acesso e isolamento entre empresas | 17 | 0 |
| Pedidos pelo chat no celular (entrega com cupom, retirada) | 7 | 0 |
| Aceite e andamento do pedido | 11 | 0 |
| Passo "Pedido de teste" e filial sem entrega | 6 | 0 |
| Pausar produtos (cozinha) | 3 | 0 |
| Recebimento na entrega e relatórios | 7 | 0 |
| Guia com módulos pagos | 7 | 0 |
| Mesas, taxa de serviço e couvert | 6 | 0 |
| PDV: abertura, venda, fechamento cego | 9 | 0 |
| Dados fiscais (sem emissão) | 7 | 1 |
| Totem: cadastro, código, pareamento | 8 | 0 |
| Demais telas do administrador | 20 | 0 |
| Mapas dentro do guia (ponto e área desenhada) | 7 | 0 |
| Guia no celular, 390 px | 5 | 0 |

Em cada formulário foram testados valor vazio ou inválido (recusado) e valor válido (conferido no banco).

## Defeitos encontrados no código novo e corrigidos

| # | Defeito | Correção |
|---|---|---|
| C1 | No guia, sem o módulo PDV, "Mesas" e "Taxa de serviço" davam 403 | Botões só aparecem com PDV |
| C2 | Ao escolher uma filial incompleta, o topo dizia "4 de 6" com a loja já pronta | Mensagem separa loja pronta de filial pendente |
| C3 | O passo do PDV não avisava que o terminal ficaria vazio (ver A1) | Aviso, botão para Produtos e item nas dúvidas comuns |
| C4 | A documentação listava "Pausar produtos" sem dizer que é só de caixa, cozinha e bar | Texto corrigido |
| C5 | O plano afirmava que o plano Grátis não salva logo; salva | Plano e documentação corrigidos |

## Achados em comportamento anterior (corrigidos)

| # | Gravidade | Achado | Correção |
|---|---|---|---|
| A1 | Alta | Produto cadastrado antes de ativar o PDV ficava fora do terminal | `PdvCatalogActivation`: na ativação, libera os produtos de empresa que nunca usou o PDV |
| A2 | Média | Dados fiscais aceitavam CNPJ com dígito verificador errado | Validação com `Validation::isValidCnpj` |
| A3 | Média | Filial sem frete configurado entregava por R$ 0,00 | `branches.requires_delivery_config`: filial nova, ou que salve a tela de Entrega, só entrega com frete ativo |
| A4 | Média | Aceite dos Termos só no navegador, sem registro | Validado no servidor e gravado em `companies.terms_accepted_at` |
| A5 | Baixa | `/docs` dizia que o Grátis não tem logo | Documentação segue o sistema: logo em qualquer plano; cores e destaques nos pagos |
| A6 | Baixa | Menu da filial escondia "Impressoras" sem o PDV | Item visível sem o PDV |
| A7 | Baixa | Página 404 gerava `Alpine is not defined` | A 404 carrega só o CSS |

### O que não muda sozinho no deploy

- **A3:** filiais já existentes continuam entregando como antes. `php artisan onboarding:setup-report` lista as que entregam com frete R$ 0,00; a tela de Entrega mostra um aviso nelas.
- **A1:** empresas que já ativaram o PDV não são alteradas; a liberação acontece só em uma nova ativação.
- **A2:** filial com CNPJ inválido já salvo e ainda não registrado no provedor passa a ver o erro ao salvar.

## Fora do alcance deste teste

- Cobrança real: Asaas, Pix e cartão online (Vindi).
- Emissão de nota (Focus/SEFAZ) e envio de WhatsApp.
- Conexão com iFood, 99Food e Keeta (só a abertura das telas).
- Impressora física, maquininha e aparelho de totem real (o pareamento foi feito em navegador comum).
- Alarme sonoro, tempo real (Reverb) e jobs em fila.
- Ativação de módulos pela tela de Assinatura (na rodada final foi feita pelo Super Admin; o Garçom, direto no banco).
