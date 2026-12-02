# Relatório da auditoria noturna — 02/12/2026

Branch: `audit/noturna-20261202` (a partir da `dev`; não existe `origin/main` neste clone) · Commits: 4 de código + este relatório · Nada foi enviado com `git push`.
Suíte: 3603 passando / 39 falhando / 2 ignorados. Baseline (com assets do Vite): 3600 / 40.

## Resumo
O plano foi escrito contra um índice mais antigo do código. Ao ler os arquivos atuais, **a maior parte dos achados já estava corrigida** por auditorias anteriores (`AUDITORIA_SISTEMA.md`, `docs/auditoria/AUDITORIA-2026-09-17.md`), com testes. Corrigi o que ainda estava aberto e registrei o resto.

- Corrigidos nesta noite: **V-06**, **V-17 (super admin)**, **S14 (cupom)**
- Já corrigidos antes (não reproduzidos): V-01, V-02, V-03, V-04, V-05, V-07, V-09, V-10, V-11, V-12, V-14, V-17 (QZ throttle)
- Não verificados a fundo: V-08, V-13 (Asaas/jobs), S1–S4, S9–S11, S13, S17, S18, R-01 a R-07
- Decisão humana: V-04 (canal `order.{id}`), V-15, V-16

## Itens
| ID | Sev. | Status | Observação |
|---|---|---|---|
| V-01 Cupons entre empresas | C | já corrigido | `authorize` em toda ação, `#[Locked]`; coberto em `CrossTenantIsolationTest` |
| V-02 Estoque entre empresas | C | já corrigido | mesmo teste, caso "ajustar estoque de outra empresa" |
| V-03 Busca de usuários | A | já corrigido | `orWhere` agrupado (`Users/Index.php:270`) |
| V-04 Canais Reverb | A | já corrigido | todos os eventos de empresa usam `PrivateChannel`; `order.{id}` também privado e autorizado em `routes/channels.php` |
| V-05 Webhook Vindi | A | já corrigido | token vazio recusado, sem prefixo do segredo, log só com chaves |
| **V-06 Simuladores de pagamento** | A | **corrigido** | liberados só em `local`/`testing` (antes: qualquer ambiente exceto `production`, então staging com debug ficava aberto). Teste de staging falhava antes e passa agora |
| V-07 Filiais | A | já corrigido | `authorize('viewAny', Branch::class)` |
| V-08 Binding antes do escopo | A | não verificado | `bootstrap/app.php` não foi analisado a fundo; `PrintPayloadControllerTest` cobre parte |
| V-09 Produto: categoria/filiais | A | já corrigido | `Rule::exists(...)->where('company_id', ...)` |
| V-10 Categorias | M | já corrigido | `CategoriesIndexTest` |
| V-11 Permissões de usuário | M | já corrigido | `abort_unless` de vínculo + `users.manage` |
| V-12 Busca de pedidos | M | já corrigido | `orWhereHas` agrupado (`Orders/Index.php:774`) |
| V-13 Dados pessoais em log | M | parcial | webhooks Vindi e Asaas revisados (só chaves); faltou revisar jobs e serviços de pagamento |
| V-14 Corrida em cupom | M | já corrigido | `lockForUpdate` em `CouponService` |
| **V-17 Super admin** | B | **corrigido** | não revoga o próprio acesso; `togglingSuperAdminId` com `#[Locked]`; auditoria (`AuditLog::privilegeChanged`) já existia. A view de usuários agora mostra o flash `error` |
| V-17 QZ sign | B | já corrigido | `SIGN_MAX_PER_MINUTE = 120` e permissões |
| **S14 Cupom no chat público** | M | **corrigido** | 10 erros por 10 min por empresa+IP; quem acerta não é afetado. Teste novo falhava antes |

## Decisões humanas pendentes
- **V-04 (canal `order.{id}`):** é sequencial e usado pelo chat do cliente. Hoje é privado e autorizado por vínculo com a empresa, então o cliente sem login não o assina; confirmar como o chat recebe atualizações e, se for por canal separado, se o payload é mínimo.
- **V-15:** papel customizado entra onde `branch_manager` entra e não recebe `current.branch`. Não alterei. Recomendo travar filial para qualquer papel com `branch_id` definido.
- **V-16:** pré-preenchimento de cliente por telefone entre empresas (LGPD). Não alterei. Recomendo confirmar por código no WhatsApp antes de preencher.

## Dependências vulneráveis (S16)
`composer audit` encontrou avisos, entre eles `laravel/framework` (baixa, task output injection em Concurrency; corrigido em 12.71.0) e `league/commonmark` (média, `<=2.10.1`, bypass de `DisallowedRawHtml`), além de um aviso do `symfony/process`. Não atualizei nada, conforme o plano. Detalhes: `composer audit`.

## Outros achados (sem correção)
- **S12:** `VindiRefundGateway`, `VindiAuthService` e `VindiPartnerService` chamam `Http::` sem `timeout()` explícito (vale o padrão de 30 s do Laravel). Baixa.
- **S6:** `{!! !!}` revisados por amostra; `description_html` no chat/PDV passa pelo sanitizador (corrigido em auditoria anterior). Não revisei a fundo.
- **Baseline com 39–40 falhas, todas de ambiente/fixture:** testes de PDV/pedidos (`PrintPayloadControllerTest`, `OrderStationTest`, `Pdv/*`, `OrderClosingPdfTest`) recebem 302 para `/admin/billing` (portão de cobrança). Parecem depender de data/plano de fixture; não investiguei a causa. Um teste de `SuperAdminCompanies` falha de forma instável por `UniqueConstraintViolationException`.
- O teste antigo `SimulatePaymentGuardTest` não provava nada: recebia 419 (CSRF) ao trocar o ambiente. Corrigido junto com V-06.

## O que não deu para verificar
`bootstrap/app.php` e `config/*` a fundo; policies (só `CouponPolicy` lida); S1, S3, S4 completos (mapa de autorização), S9–S11, S13, S17, S18; refatorações R-01 a R-07; `/security-review` não rodado; `composer lint` falha como root por plugins, usei `./vendor/bin/pint` (passou).
Ambiente: PHP 8.3 sem `ext-gmp`, então `composer install` com `--ignore-platform-req=ext-gmp`.

## Pendências sugeridas
1. Decidir V-15 e V-16.
2. Investigar a causa do redirecionamento para `/admin/billing` nos testes de PDV.

## Como revisar
```bash
git log --oneline dev..audit/noturna-20261202
./vendor/bin/pest tests/Feature/Payment/SimulatePaymentGuardTest.php tests/Feature/SuperAdmin tests/Feature/Chat/CouponBruteForceLimitTest.php
```
