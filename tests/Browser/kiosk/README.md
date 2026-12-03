# E2E do totem (Playwright)

`lock.js` cobre o bloqueio do aparelho: camada de instalação obrigatória (app instalado simulado pelo `display-mode` do CDP), "voltar" e atalhos travados, PIN para liberar a manutenção e bloqueio desligado. O seed deixa `lock_screen` desligado para o `e2e.js` não passar pela camada.

Fluxo completo no navegador (`e2e.js`): pareamento, cardápio com opção obrigatória, pagar no caixa, cartão (aprovado e recusado por webhook), Pix com CPF, menu administrativo com PIN, auditor de alvos de toque (>= 64 px) em 4 formatos de tela e o painel do lojista (fila do caixa, recebimento, liberação para a cozinha).

`coupon.js` cobre o cupom: erro e acerto, recálculo, telefone e segundo uso, cupom só Pix, cartão com desconto, layout em 6 formatos e recebimento no caixa. Recrie o sqlite antes de cada script.

`mismatch.js` cobre cartão aprovado com valor diferente: totem manda procurar atendente e o gerente libera ou cancela na conciliação.

**Nunca rode contra o `.env` de verdade** (ele pode apontar para o banco de produção e para Vindi/Discord/Asaas reais). Use banco SQLite descartável e zere as credenciais externas:

```bash
export SC=/caminho/descartavel                      # onde ficam o sqlite, o stub.log e o code.txt
export APP_ENV=local APP_DEBUG=true DB_CONNECTION=sqlite DB_DATABASE=$SC/kiosk.sqlite DB_HOST= DB_PORT= DB_USERNAME= DB_PASSWORD=
export SESSION_DRIVER=file CACHE_STORE=file QUEUE_CONNECTION=sync BROADCAST_CONNECTION=log MAIL_MAILER=log APP_URL=http://127.0.0.1:8123
export CONNECTTEF_BASE_URL=http://127.0.0.1:8124 CONNECTTEF_API_KEY=k CONNECTTEF_WEBHOOK_TOKEN=whtoken
export VINDI_TOKEN_ACCOUNT= VINDI_CONSUMER_KEY= VINDI_CONSUMER_SECRET= VINDI_AUTHORIZATION_CODE= DISCORD_LOG_WEBHOOK_URL= ASAAS_API_KEY= FOCUS_NFE_TOKEN= META_APP_SECRET= WHATSAPP_PLATFORM_TOKEN= RESEND_API_KEY=

touch $SC/kiosk.sqlite $SC/stub.log && php artisan cache:clear && php artisan migrate --force
php artisan tinker --execute="require 'tests/Browser/kiosk/seed.php';"     # empresa, produtos, totem, operador e código de pareamento ($SC/code.txt)
PHP_CLI_SERVER_WORKERS=4 php artisan serve --host=127.0.0.1 --port=8123 &
php -S 127.0.0.1:8124 tests/Browser/kiosk/connecttef-stub.php &               # ConnectTEF falso (grava em stub.log ao lado do arquivo)
cd ~/.claude/skills/playwright && node run.js /caminho/do/repo/tests/Browser/kiosk/e2e.js
cd ~/.claude/skills/playwright && node run.js /caminho/do/repo/tests/Browser/kiosk/lock.js   # bloqueio do aparelho (recrie o sqlite antes: o código de pareamento é de uso único)
```

Notas: o stub grava `stub.log` na pasta dele (copie o stub para `$SC` ou ajuste `SC` no `e2e.js`); o pareamento limita 5 tentativas erradas por IP em 10 min (`php artisan cache:clear` entre execuções); o código de pareamento é de uso único, então a cada execução recrie o sqlite (migrate + seed) para gerar outro; o script bloqueia o WebSocket do Vite em `:5174` para o HMR do dev server não recarregar a página.
