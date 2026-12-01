// E2E do bloqueio do aparelho (tela cheia obrigatória, atalhos travados, PIN para liberar). Ver README desta pasta.
const { chromium } = require('playwright');
const fs = require('fs');
const { execSync } = require('child_process');
const SC = process.env.SC, URL = 'http://127.0.0.1:8123';
const res = [];
const ok = (n, v, x = '') => { res.push(!!v); console.log(v ? '✅' : '❌', n, x); };
const artisan = (code) => { const f = `${SC}/t-${Date.now()}.php`; fs.writeFileSync(f, `<?php ${code}`); return execSync(`cd /Users/guilhermejeske/projetos/veddi/sistema && php artisan tinker --execute="require '${f}';"`, { env: process.env, encoding: 'utf8' }).trim(); };
(async () => {
  const code = fs.readFileSync(`${SC}/code.txt`, 'utf8').trim();
  artisan("App\\Models\\Kiosk::withoutGlobalScopes()->update(['lock_screen' => true]);"); // o seed deixa desligado para os outros roteiros
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  await ctx.routeWebSocket(/:5174/, () => {});
  const page = await ctx.newPage();
  const beats = []; page.on('request', r => { if (r.url().includes('/api/heartbeat')) beats.push(JSON.parse(r.postData() || '{}')); });
  await page.goto(`${URL}/totem/parear`); await page.fill('#code', code); await page.click('button[type=submit]');
  await page.waitForFunction(() => window.Alpine && document.querySelector('.kiosk')?._x_dataStack);
  const lock = page.locator('.k-lock');
  const fs_ = () => page.evaluate(() => !!document.fullscreenElement);

  // 1) fora da tela cheia: camada cobre o totem
  await lock.waitFor({ state: 'visible', timeout: 6000 });
  ok('1. camada de bloqueio aparece fora da tela cheia', await page.getByText('Toque para continuar').isVisible());

  // 2) tocar entra em tela cheia e libera a tela
  await page.getByRole('button', { name: 'Continuar', exact: true }).click();
  await page.waitForTimeout(500);
  ok('2. entrou em tela cheia', await fs_());
  ok('2. camada some em tela cheia', !(await lock.isVisible()));

  // 3) sair da tela cheia (Esc/gesto) traz a camada de volta
  await page.evaluate(() => document.exitFullscreen());
  await lock.waitFor({ state: 'visible', timeout: 4000 });
  ok('3. sair da tela cheia trava de novo', true);
  await page.getByRole('button', { name: 'Continuar', exact: true }).click();
  await page.waitForTimeout(400);

  // 4) botão voltar não sai da tela
  const before = page.url();
  await page.goBack().catch(() => {}); await page.waitForTimeout(600);
  ok('4. "voltar" do sistema não sai do totem', page.url() === before && await page.locator('.kiosk').count() === 1, page.url());

  // 5) atalhos de navegador são barrados
  await page.evaluate(() => { window.__prevented = []; window.addEventListener('keydown', e => window.__prevented.push([e.key, e.defaultPrevented])); });
  for (const k of ['F5', 'F11', 'F12', 'Control+r', 'Control+w', 'Control+Shift+i', 'Alt+ArrowLeft']) await page.keyboard.press(k);
  const prevented = await page.evaluate(() => window.__prevented);
  ok('5. F5/F11/F12/Ctrl+R/Ctrl+W/DevTools/Alt+← barrados', prevented.length >= 7 && prevented.filter(([, p]) => p).length >= 7, JSON.stringify(prevented));

  // 6) heartbeat informa o modo
  await page.waitForTimeout(300);
  ok('6. heartbeat leva display_mode', beats.some(b => ['fullscreen', 'browser', 'standalone'].includes(b.display_mode)), JSON.stringify(beats.slice(-2)));

  // 7) técnico: sai da tela cheia, camada volta; toque longo em Manutenção abre o PIN
  await page.evaluate(() => document.exitFullscreen());
  await lock.waitFor({ state: 'visible', timeout: 4000 });
  const maint = page.getByRole('button', { name: /Manutenção/ });
  const mb = await maint.boundingBox();
  await page.mouse.move(mb.x + mb.width / 2, mb.y + mb.height / 2); await page.mouse.down(); await page.waitForTimeout(3300); await page.mouse.up();
  await page.getByText('Digite o PIN').first().waitFor({ timeout: 6000 });
  ok('7. toque longo em "Manutenção" abre o PIN (camada não cobre o PIN)', await page.getByText('Digite o PIN').isVisible() && !(await lock.isVisible()));

  // 8) PIN errado não libera; certo abre o menu
  for (const d of '000000') await page.locator('.k-kb .k-key', { hasText: new RegExp(`^${d}$`) }).first().click();
  await page.locator('.k-key.act', { hasText: 'OK' }).click();
  await page.getByText('PIN incorreto').first().waitFor({ timeout: 6000 });
  ok('8. PIN errado: continua no PIN', true);
  for (const d of '123456') await page.locator('.k-kb .k-key', { hasText: new RegExp(`^${d}$`) }).first().click();
  await page.locator('.k-key.act', { hasText: 'OK' }).click();
  await page.getByText('Menu administrativo').first().waitFor({ timeout: 6000 });
  ok('8. PIN certo: abre o menu administrativo', true);
  ok('8. menu mostra nota fiscal e bloqueio', await page.getByText('Nota fiscal').isVisible() && await page.getByText('Bloqueio do aparelho').isVisible());

  // 9) liberar o aparelho: sem camada e sem tela cheia; sair do menu trava de novo
  await page.getByRole('button', { name: /Liberar o aparelho/ }).click();
  await page.waitForTimeout(800);
  ok('9. liberado: sem tela cheia e sem camada', !(await fs_()) && !(await lock.isVisible()));
  ok('9. menu diz "liberado para manutenção"', await page.getByText('liberado para manutenção').isVisible());
  await page.getByRole('button', { name: 'Sair', exact: true }).click();
  await lock.waitFor({ state: 'visible', timeout: 6000 });
  ok('9. ao sair do menu o bloqueio volta', true);

  // 10) bloqueio desligado no painel: sem camada
  artisan("App\\Models\\Kiosk::withoutGlobalScopes()->update(['lock_screen' => false]);");
  await page.reload(); await page.getByText('Toque para começar').first().waitFor({ timeout: 8000 });
  await page.waitForTimeout(2500);
  ok('10. bloqueio desligado: totem normal, sem camada', (await page.locator('.k-lock').count()) === 0);

  console.log(res.every(Boolean) ? 'TODOS OK' : 'HÁ FALHAS');
  await browser.close();
})().catch(e => { console.error('FAIL', e.message); process.exit(1); });
