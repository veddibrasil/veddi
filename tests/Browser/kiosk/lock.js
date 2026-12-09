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
  await ctx.addInitScript(() => {
    window.__displayMode = 'browser';
    const real = window.matchMedia.bind(window);
    window.matchMedia = (q) => {
      const m = /\(display-mode:\s*([\w-]+)\)/.exec(q);
      return m ? { matches: m[1] === window.__displayMode, media: q, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {} } : real(q);
    };
  });
  const page = await ctx.newPage();
  const beats = []; page.on('request', r => { if (r.url().includes('/api/heartbeat')) beats.push(JSON.parse(r.postData() || '{}')); });
  await page.goto(`${URL}/totem/parear`);
  // Se o Chromium oferecer a instalação, o pareamento fica escondido (instalação obrigatória): preenche e envia direto.
  await page.fill('#code', code, { force: true }); await page.evaluate(() => document.querySelector('form').submit());
  await page.waitForFunction(() => window.Alpine && document.querySelector('.kiosk')?._x_dataStack);
  const lock = page.locator('.k-lock');

  // O servidor roda com a instalação obrigatória (padrão). O CDP não emula display-mode: o app instalado é simulado
  // trocando a resposta de matchMedia('(display-mode: ...)') na página.
  const displayMode = (v) => page.evaluate((mode) => { window.__displayMode = mode; }, v);
  await displayMode('browser');

  // 1) no navegador: camada pede a instalação e não oferece tela cheia como saída
  await lock.waitFor({ state: 'visible', timeout: 6000 });
  ok('1. no navegador a camada pede a instalação do app', await page.getByText('Instale o app do totem').isVisible());
  ok('1. sem botão "Continuar" em tela cheia', (await page.getByRole('button', { name: 'Continuar', exact: true }).count()) === 0);
  ok('1. instrução manual aparece sem o convite do navegador', await page.getByText('Instalar app').first().isVisible());

  // 2) o convite do navegador vira o botão "Instalar o totem"; aceitar mostra a orientação de abrir o app
  await page.evaluate(() => {
    const e = new Event('beforeinstallprompt'); e.prompt = async () => {}; e.userChoice = Promise.resolve({ outcome: 'accepted' });
    window.dispatchEvent(e);
  });
  const installBtn = page.getByRole('button', { name: 'Instalar o totem' });
  await installBtn.waitFor({ timeout: 4000 });
  await installBtn.click();
  await page.getByText('App instalado.').waitFor({ timeout: 4000 });
  ok('2. botão Instalar chama o convite e orienta abrir o app', true);

  // 3) rodando como app instalado a camada some; voltar ao navegador traz a camada de novo
  await displayMode('standalone');
  await lock.waitFor({ state: 'hidden', timeout: 5000 });
  ok('3. app instalado: camada some', !(await lock.isVisible()));
  await displayMode('browser');
  await lock.waitFor({ state: 'visible', timeout: 5000 });
  ok('3. fora do app instalado trava de novo', true);
  await displayMode('standalone');
  await lock.waitFor({ state: 'hidden', timeout: 5000 });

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
  await displayMode('browser');
  await lock.waitFor({ state: 'visible', timeout: 5000 });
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
  ok('9. liberado: sem camada, mesmo fora do app instalado', !(await lock.isVisible()));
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
