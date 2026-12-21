# Onda 4: entregas, cardápio IA, salão, estoque avançado, plataforma e Open Finance

Plano de origem: "plano-completo-melhorias-e-modulos" (Onda 4 — entregas confirmadas + itens condicionados incluídos).
Todas as feature flags da Onda 4 nascem **ligadas por padrão** (`*_ENABLED=true`, padrão Onda 2) e podem ser desligadas ou restritas via `*_COMPANY_IDS` sem deploy de código.

## O que entrou

| Recurso | Onde | Flag / config |
| --- | --- | --- |
| Entrega terceirizada (N3 Fase 2) | `DeliveryProviderInterface`, `IfoodDeliveryProvider`, `POST /webhooks/delivery/{provider}`, botão no Despacho | `EXTERNAL_DELIVERY_ENABLED` / `EXTERNAL_DELIVERY_COMPANY_IDS` |
| Importar cardápio com IA (M-Card-3) | `/admin/products/import`, `MenuImportAiProviderInterface`, `ExtractMenuWithAiJob` | `MENU_IMPORT_AI_ENABLED`, `MENU_IMPORT_DAILY_LIMIT` (3/dia) |
| Saúde / risco de churn (M-Plat-1) | `/superadmin/health`, timeline em SuperAdmin > Empresa, job diário 06:00 | `PLATFORM_HEALTH_ENABLED` |
| Teste grátis por módulo 14d (M-Plat-2) | `/admin/billing`, `ModuleTrialService`, comando `billing:process-module-trials` 07:00 | `MODULE_TRIAL_ENABLED`, `MODULE_TRIAL_DAYS` (14), `MODULE_TRIAL_AUTO_CONVERT=false` (D5) |
| Central de novidades (M-Plat-3) | `/superadmin/announcements` e `/admin/novidades` (com badge na sidebar) | `PLATFORM_ANNOUNCEMENTS_ENABLED` |
| Loja pública SEO + JSON-LD (M-Chat-6) | `GET /loja/{company}`, `GET /sitemap-lojas.xml`, toggle em Configurações > Empresa | `PUBLIC_STORE_ENABLED` / `PUBLIC_STORE_COMPANY_IDS` |
| Mapa do salão (M-PDV-1) | Editor em Filial > Mesas; alternância Grade/Mapa em `/admin/pdv/comandas` | `PDV_FLOOR_MAP_ENABLED` |
| Rateio de taxa de serviço / gorjeta (M-PDV-2) | `/admin/pdv/service-charges`, `ServiceChargeDistributionService` | `PDV_SERVICE_CHARGE_SPLIT_ENABLED` |
| Pix por aproximação NFC (M-PDV-3) | Toggle por maquininha em Filial > Maquininhas; payload `ConnectTEF` | `PDV_PIX_NFC_ENABLED` |
| Validade e lote FEFO (M-Est-1) | `StockLotService`, `<rastro>` no `NfeXmlParser`, painel em Perdas, `stock:check-expiring-lots` 07:30 | `STOCK_FEFO_ENABLED` |
| Cotação com fornecedores (M-Est-2) | `/admin/stock/cotacoes`, link público `/cotacao/{token}`, conversão em `StockEntry` | `STOCK_QUOTES_ENABLED` |
| Previsão de consumo 8 semanas (M-Est-3) | `ConsumptionForecastService`, toggle na Lista de compras | `STOCK_FORECAST_ENABLED` |
| Reservas e fila de espera (N6) | Público `/{company}/reservas`, painel `/admin/reservations` | `RESERVATIONS_ENABLED` / `RESERVATIONS_COMPANY_IDS` |
| Escalas e check-in de equipe (N7) | `/admin/team/schedules`, mapa de calor 8 semanas, alimenta rateio M-PDV-2 | `TEAM_SCHEDULES_ENABLED` / `TEAM_SCHEDULES_COMPANY_IDS` |
| Open Finance extrato automático (M-Fin-2) | `OpenFinanceProviderInterface`, `SyncOpenFinanceTransactionsJob` (06:00/18:00), `/webhooks/open-finance/{provider}`, Conciliação | `FINANCE_OPEN_FINANCE_ENABLED` / `FINANCE_OPEN_FINANCE_COMPANY_IDS` |

### Regras que valem

- **Trial de módulo (D5):** 1 trial por `(empresa, módulo)` (`company_module_trials`); não soma na fatura (`AddonModulePricing::billableCounts()`); aviso em D-3; expira automaticamente em D0 **sem cobrança**.
- **Rateio de gorjetas:** centavos inteiros (`Money`) com distribuição pelo maior resto (zero perda de centavos); lançamento opcional no Financeiro é idempotente e nunca falha o fechamento.
- **FEFO:** só afeta insumos com `track_expiration = true`; consumo ordenado por `expires_at ASC` com `lockForUpdate()`; estorno devolve aos lotes originais.
- **Importação de cardápio IA:** valida URL contra SSRF (`WebhookUrlGuard`), sanitiza saída HTML/script, nunca salva sem revisão, limite diário configurável.
- **Central de novidades:** Markdown compilado com `html_input => 'strip'` e `allow_unsafe_links => false`.
- **Entrega terceirizada e Open Finance:** webhooks idempotentes; falhas financeiras nunca derrubam entrega ou conciliação; nenhum dado bancário ou segredo em log.

## Deploy

1. `php artisan migrate`: aplica `2027_03_01_000001_create_wave_four_tables` (somente cria tabelas/colunas novas, reversível).
2. Novos agendamentos em `routes/console.php`: `ComputeCompanyHealthJob` (06:00), `billing:process-module-trials` (07:00), `stock:check-expiring-lots` (07:30) e `SyncOpenFinanceTransactionsJob` (06:00 e 18:00).
3. Slugs reservados atualizados em `ReservedSlug`: `loja`, `cotacao`, `sitemap-lojas.xml`.
4. Provedores externos (iFood Envios, Open Finance Pluggy, IA multimodal) leem credenciais do `.env` e operam por trás de Contracts.
