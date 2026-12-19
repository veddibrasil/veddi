# Onda 2: entregas e liberação

Plano de origem: "plano-completo-melhorias-e-modulos" (Onda 2, março a maio). Cashback e
fidelidade ficaram fora do CRM nesta fase (decisão D1 do plano).

Tudo vem ligado para todas as empresas (decisão de 19/12, sem piloto restrito). Cada recurso
ainda tem flag da plataforma (`*_ENABLED=false` desliga) e lista de empresas (`*_COMPANY_IDS`,
vazia = todas) para voltar atrás sem deploy de código.

## O que entrou

| Recurso | Onde | Flag / lista |
| --- | --- | --- |
| Preço por canal e horário (M-Card-2) | `/admin/products/channel-prices`; `ProductPriceResolver` | `CHANNEL_PRICES_ENABLED` / `CHANNEL_PRICES_COMPANY_IDS` |
| Engenharia de cardápio (M-Card-1) | `/admin/reports/menu-engineering` | `MENU_ENGINEERING_ENABLED` / `MENU_ENGINEERING_COMPANY_IDS` |
| Upsell no carrinho do chat (M-Chat-1) | partial `chat/partials/cart-upsell`; job diário 03:30 | `CHAT_UPSELL_ENABLED` / `CHAT_UPSELL_COMPANY_IDS` |
| Pedido pelo QR Code da mesa (N2) | público `/m/{token}`; config em Filial > Mesas; fila no salão do PDV | `TABLE_QR_ENABLED` / `TABLE_QR_COMPANY_IDS` (+ módulo PDV + switch da filial) |
| CRM, RFM e campanhas de e-mail (N1) | `/admin/crm/clientes`, `/admin/crm/campanhas` (só `company_admin`) | `CRM_ENABLED` / `CRM_COMPANY_IDS` |

### Regras que valem

- Preço: canal e happy hour só nos canais diretos (chat, PDV, totem, API). Marketplace nunca é
  recalculado. Happy hour só entra quando baixa o preço. Tudo é calculado no servidor.
- Upsell: um toque, só produto sem opção obrigatória, revalidado no servidor (`added_via_upsell` no item).
- QR da mesa: preço do canal PDV. O pedido cai na comanda aberta da mesa e vai para a produção
  pela mesma rotina da comanda (`TabProductionService`). Aprovação por filial: `none`, `first`
  (só a primeira rodada da mesa) ou `always`. O token do QR pode ser trocado na tela de mesas.
- CRM: só clientes de canais próprios. Cliente de iFood, 99Food e Keeta fica de fora (contrato e
  LGPD). E-mail só para quem deu opt-in, não pediu para sair e não está na lista de descadastro
  da empresa. Quem saiu pelo link só volta pelo próprio link. Descadastro One-Click em `/email/cu/{id}`.
  Envio pelo mesmo provedor do e-mail marketing (`MARKETING_EMAIL_PROVIDER`), com o nome da loja
  como remetente e o e-mail da empresa como resposta.

## Deploy

1. `php artisan migrate`: `2027_01_05_000001` a `000004`. Rodam em sequência e não apagam dados.
   A `000004` cria as permissões `crm.view`, `crm.manage` e `crm.campaigns` e as dá ao `company_admin`.
2. Nenhuma variável é obrigatória. Para desligar um recurso: `CHANNEL_PRICES_ENABLED`,
   `MENU_ENGINEERING_ENABLED`, `CHAT_UPSELL_ENABLED`, `TABLE_QR_ENABLED` ou `CRM_ENABLED` = `false`.
   Para restringir a algumas empresas: a `*_COMPANY_IDS` correspondente com os ids separados por vírgula.

3. Agendamentos novos em `routes/console.php`: pares do upsell (03:30), `crm:refresh-rfm`
   (04:30), `crm:run-automations` (10:00) e `crm:attribute-conversions` (de hora em hora).
4. Os e-mails do CRM usam a fila `CRM_QUEUE` (padrão: a mesma `marketing`, que já tem worker).
5. Depois do deploy, rode `php artisan crm:refresh-rfm` uma vez para preencher os segmentos.

## O que muda para a loja no dia do deploy

- Preço por canal e engenharia de cardápio: telas novas; nada muda no preço até a loja configurar.
- Upsell: aparece no carrinho do chat a partir do dia seguinte (pares calculados às 03:30).
- QR da mesa: só funciona na filial em que a loja ligar o switch em Filial > Mesas.
- CRM: menu "Clientes" para o `company_admin`. Automações nascem pausadas; e-mail só sai para
  cliente com consentimento registrado.

## Ficou para depois

- Pix parcial pelo QR da mesa: mexe em dinheiro e não há cobrança Vindi por comanda.
- Campanha por WhatsApp: exige template MARKETING aprovado em cada WABA e confirmação de custo.
- Opt-in de e-mail no chat: espera a modularização do chat (M-Chat-5), hoje em edição por outra frente.
  Até lá, o consentimento é registrado no painel (ficha do cliente).
- Automações de aniversário e carrinho abandonado (sem data de nascimento e sem o funil pronto).
- Bounce e reclamação dos e-mails do CRM: o webhook do provedor ainda só trata e-mails da plataforma.
- Preço do CRM como módulo pago (`AddonModulePricing`): depende de decisão comercial.
- Modularização do chat e novo checkout (M-Chat-5): não começou, porque os arquivos do chat
  estão sendo alterados em paralelo.
