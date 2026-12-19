# Onda 3: entregas próprias, avaliações, app do gestor e Veddi IA

Plano de origem: "plano-completo-melhorias-e-modulos" (Onda 3). Diferente da onda 2, tudo aqui
vem **desligado**: cada recurso só aparece com a flag da plataforma ligada (`*_ENABLED=true`) e,
se a lista `*_COMPANY_IDS` tiver ids, só para essas empresas (vazia = todas).

## O que entrou

| Recurso | Onde | Flag / lista |
| --- | --- | --- |
| KDS modo TV (M-Ped-3) | `/admin/orders/kds/{cozinha\|bar}`; atalho em Pedidos | `KDS_ENABLED` / `KDS_COMPANY_IDS` |
| Despacho e entregador (N3 fase 1) | `/admin/delivery/dispatch` (admin/gerente com `orders.update`); PWA `/entregador` (papel Entrega) | `DELIVERY_LOGISTICS_ENABLED` / `DELIVERY_LOGISTICS_COMPANY_IDS` + módulo `delivery` na filial |
| Avaliações e NPS (N5) | link assinado `/avaliar/{token}` (7 dias) no acompanhamento; painel `/admin/reviews` | `REVIEWS_ENABLED` / `REVIEWS_COMPANY_IDS` + `branches.reviews_enabled` |
| App do gestor + Web Push (N8) | PWA `/gestor`; `manager:alerts` a cada 5 min | `MANAGER_PWA_ENABLED` / `MANAGER_PWA_COMPANY_IDS` + `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, `VAPID_SUBJECT` |
| Veddi IA (N4 frente 1) | botão no dashboard; `ai:send-daily-digest` 08:00 | `AI_ENABLED` / `AI_COMPANY_IDS`, `AI_INCLUDED_QUESTIONS` (100); LLM opcional `VEDDI_AI_MODEL`, `VEDDI_AI_ENDPOINT`, `VEDDI_AI_KEY` |
| Sugestão de tributação (M-Fiscal-2) | Produto > Dados fiscais; Fiscal > Tributação (lote de 20) | `TAX_SUGGESTIONS_ENABLED` / `TAX_SUGGESTIONS_COMPANY_IDS` |

### Regras que valem

- Despacho: rota de até 4 pedidos prontos da filial; marketplace sai sozinho e passa pela API
  dele antes do status local; entrega feita pela plataforma nunca aparece. Só a primeira parada
  aberta aceita ação. Pedido cancelado durante a rota vira ocorrência, nunca "entregue". Código
  de 4 dígitos aparece ao cliente no acompanhamento; código errado não conclui (opcional, sem
  código também conclui). Ocorrência: "Devolver à fila" (pedido próprio volta a pronto e pode
  sair de novo) ou "Marcar tratada".
- Entregador avulso (sem usuário) é concluído pela tela de despacho. Com usuário, só pelo app.
- Acerto: soma as rotas concluídas sem acerto, desconta vales (em reais, nunca acima do bruto) e,
  com o módulo Financeiro na empresa e na filial, cria conta a pagar `driver_settlement`
  (categoria `fees.delivery`). Falha no financeiro nunca desfaz o acerto.
- Avaliação: uma por pedido entregue, sem login. Nota 5 com `google_review_url` na filial oferece
  o Google; notas 1 e 2 avisam a loja. Tratativa exige `orders.update`.
- Gestor: alertas com dedupe por chave; quiet hours só seguram o push (o alerta fica no histórico);
  queda de vendas só com semana anterior acima de R$ 200; inscrição que responde 404/410 é apagada.
- IA: só leitura, responde com "Fonte dos dados". Assunto fora da permissão do usuário vira
  mensagem no campo (não conta na cota). Nenhum dado pessoal de consumidor vai ao LLM.
  Conversas ficam 90 dias (limpeza diária roda mesmo com a IA desligada).
- Tributação: a sugestão é só prévia; nada grava sem confirmar. Exige a tributação da filial
  configurada em Fiscal → Configuração.

## Deploy

1. `composer install` (entra `minishlink/web-push`).
2. `php artisan migrate`: `2027_02_01_000001_create_wave_three_tables` (só cria tabelas e colunas).
3. Gerar as chaves VAPID uma vez
   (`php -r "require 'vendor/autoload.php'; print_r(Minishlink\WebPush\VAPID::createVapidKeys());"`)
   e pôr no ambiente antes de ligar `MANAGER_PWA_ENABLED`.
4. Ligar as flags desejadas. Para Entregas, habilitar o módulo `delivery` na filial (Faturamento).

## Testes

`tests/Feature/Auth/WaveThreeTest.php` (despacho, ocorrência, acerto + financeiro, isolamento,
IA, gestor, avaliações) e `RouteAccessMatrixTest` (papel × tela). E2E manual no banco
descartável de `tests/Browser/layout` com as flags ligadas: despacho → app do entregador →
código → ocorrência → acerto → avaliação → painel → IA → gestor → tributação.
