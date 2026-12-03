# Maquininha integrada (ConnectTEF): subir para produção

Atualizado em 03/12/2026.

## 1. Atenção: o que vai junto

A integração **não está na `main` nem na `dev`**. A branch `feat/chat-desktop-whatsapp` carrega também o totem, o guia de primeiros passos e o chat de computador. Subir essa branch leva tudo junto; as pendências do totem estão em `docs/totem-plano-producao.md`.

## 2. Variáveis no Laravel Cloud

| Variável | Valor |
|---|---|
| `CONNECTTEF_API_KEY` | chave de **produção** do portal |
| `CONNECTTEF_WEBHOOK_TOKEN` | o mesmo token cadastrado no portal; vazio faz o webhook recusar tudo |
| `CONNECTTEF_BASE_URL` | opcional (`https://api.connecttef.com.br`) |

Antes de clicar em "Gerar API Key" no portal, confira quem usa a chave atual: a nova substitui a anterior.

## 3. Portal ConnectTEF

1. Integração > Webhook: `https://<domínio de produção>/webhooks/connecttef`. O webhook é **um só por parceiro**: enquanto apontar para um ngrok local, produção não recebe resultado nenhum.
2. Cada loja precisa estar cadastrada como cliente **ativo**, com o mesmo CPF/CNPJ que está nos dados da empresa no sistema. Cliente inativo recusa o QR.

## 4. Deploy

- Migrations: `2026_11_28_000001` a `000004` e `2026_11_30_000001` (o `cloud.yaml` já roda `migrate --force`). Faça backup do banco antes.
- Filas: o webhook usa a `critical` e os jobs de apoio a `default`; as duas já estão no `cloud.yaml`.
- Agendador ligado no ambiente (`FlagStaleCardTerminalPaymentsJob`, a cada 5 min).

## 5. Conferência depois de subir

Com uma loja piloto e valor baixo (é dinheiro real):

1. Filiais > Configurar > Maquininhas: gerar o QR, ler na máquina, ver "Ativa".
2. PDV: venda de R$ 1,00 no crédito; conferir pedido pago e NSU.
3. Pedido > Iniciar Reembolso > Na maquininha: **concluir a operação na máquina, inclusive a tela de impressão**, e conferir no app da credenciadora.
4. Repetir a venda no débito e em 2x.

## 6. Situação dos testes

| Cenário | Ambiente real | Homologação |
|---|---|---|
| Vínculo por QR | testado (Mercado Pago) | testado |
| Venda no crédito à vista | testado | testado |
| Recusa | não | testado |
| Estorno aprovado | **não** (a única tentativa voltou `estorno.falhou`, "Impressão cancelada pelo usuário") | testado |
| Débito, parcelado, cancelar cobrança em andamento, impressão | não | não |

## 7. Limites conhecidos

- Estorno sem retorno: o ConnectTEF não tem consulta. Passados 7 minutos (`CONNECTTEF_REFUND_STALE_AFTER_MINUTES`) a tela do pedido para de consultar e o operador confere a máquina e a credenciadora e marca "devolvido" ou "não foi devolvido". O sistema não remove o estorno da fila da máquina.
- CNPJ de credenciadora cadastrado só para Rede e Mercado Pago (`config/acquirers.php`). Para as demais, a NFC-e sai sem o CNPJ e o log avisa. Confirme o do Mercado Pago com a contabilidade.
- Comanda e pagamento dividido continuam no registro manual.
- O pedido que ficou aguardando depois de uma falha é cancelado ao limpar o carrinho, trocar de filial ou reabrir o PDV no mesmo navegador. Se a sessão expirar, ele fica pendente e precisa ser cancelado em Pedidos.
- Cancelar pelo botão "Cancelado" um pedido já pago cancela na hora e pede o estorno; se a máquina falhar, a empresa recebe aviso no sino e o dinheiro precisa ser devolvido à parte.

## 8. Como desligar

Inativar as maquininhas em Filiais > Maquininhas volta o PDV para o registro manual do cartão, sem deploy.
