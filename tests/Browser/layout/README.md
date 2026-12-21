# Auditoria de layout (Playwright)

Percorre painel, loja vazia, super admin e páginas públicas em 1440, 820 e 390 px, salva capturas e aponta violações do padrão de `docs/plano-padronizacao-ui.md`: status HTTP, erro de console, rolagem horizontal, campo sem rótulo, botão sem nome, coluna desalinhada, alvo de toque menor que 32 px e título fora do padrão. Sai com código 1 enquanto houver violação.

**Nunca rode contra o `.env` de verdade.** `boot.php` lê só `$SC/.env.e2e`, recusa config em cache e bloqueia HTTP de saída não simulado. Use sempre `env -i` para não herdar variáveis do shell.

```bash
npm run build
export SC=$(mktemp -d)
mkdir -p $SC/storage/{app/public,logs,framework/{cache/data,sessions,views}}
cat > $SC/.env.e2e <<EOF
APP_ENV=local
APP_KEY=base64:$(openssl rand -base64 32)
APP_DEBUG=true
APP_URL=http://127.0.0.1:8765
APP_LOCALE=pt_BR
APP_TIMEZONE=America/Sao_Paulo
BCRYPT_ROUNDS=4
DB_CONNECTION=sqlite
DB_DATABASE=$SC/ui.sqlite
SESSION_DRIVER=file
CACHE_STORE=file
QUEUE_CONNECTION=sync
BROADCAST_CONNECTION=log
MAIL_MAILER=log
NIGHTWATCH_ENABLED=false
FINANCE_ENABLED=true
DELIVERY_LOGISTICS_ENABLED=true
REVIEWS_ENABLED=true
KDS_ENABLED=true
EXTERNAL_API_ENABLED=true
STOCK_ENABLED=true
STOCK_GTIN_LOOKUP_ENABLED=false
FOOD99_ENABLED=true
KEETA_ENABLED=true
SUPPORT_WHATSAPP_NUMBER=5511999999999
ASAAS_API_KEY=fake
ASAAS_SANDBOX=true
EOF
touch $SC/ui.sqlite
run() { env -i PATH="$PATH" HOME="$HOME" SC="$SC" "$@"; }
run php tests/Browser/layout/artisan.php migrate --force
run php tests/Browser/layout/artisan.php tinker --execute="require 'tests/Browser/layout/seed.php';"
run PHP_CLI_SERVER_WORKERS=6 php -S 127.0.0.1:8765 -t public tests/Browser/layout/router.php &
SC=$SC node tests/Browser/layout/audit.cjs            # tudo
SC=$SC node tests/Browser/layout/audit.cjs admin mob  # só uma suíte e um tamanho
```

Suítes: `admin`, `vazio`, `super`, `public`. Tamanhos: `desk`, `tab`, `mob`. O script usa o Playwright de `~/.claude/skills/playwright`. As telas com id fixo (`orders/1`, `users/5`) dependem de banco recém-criado.
