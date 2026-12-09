const { chromium } = require('playwright');
const { execSync } = require('child_process');
const fs = require('fs');

const TARGET_URL = 'http://127.0.0.1:8123';
const SC = process.env.SC; // pasta descartável (stub.log, code.txt)
const PAIR_CODE = fs.readFileSync(`${SC}/code.txt`, 'utf8').trim();
const SHOTS = '/tmp/kiosk-e2e';
fs.mkdirSync(SHOTS, { recursive: true });

const results = [];
const check = (name, ok, extra = '') => { results.push({ name, ok }); console.log(`${ok ? '✅' : '❌'} ${name} ${extra}`); };
const artisan = (code) => { const f = `${SC}/tinker-${Date.now()}.php`; fs.writeFileSync(f, `<?php ${code}`); return execSync(`cd /Users/guilhermejeske/projetos/veddi/sistema && php artisan tinker --execute="require '${f}';"`, { env: process.env, encoding: 'utf8' }).trim(); };
const lastCharge = () => {
  const lines = fs.readFileSync(`${SC}/stub.log`, 'utf8').trim().split('\n').filter((l) => l.includes('/v1/payments'));
  const json = lines[lines.length - 1].split('/v1/payments ')[1];
  return JSON.parse(json);
};

(async () => {
  const browser = await chromium.launch({ headless: false, slowMo: 40 });
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  // O dev server do Vite do usuário (public/hot) recarrega a página por HMR: bloqueia o WebSocket para o teste ser determinístico.
  await ctx.routeWebSocket(/:5174/, () => {});
  const page = await ctx.newPage();
  const jsErrors = [];
  page.on('pageerror', (e) => jsErrors.push(e.message));
  const shot = (n) => page.screenshot({ path: `${SHOTS}/${n}.png` });
  const text = (t, o = {}) => page.getByText(t, { exact: false, ...o }).first();
  const btn = (name) => page.getByRole('button', { name, exact: false }).first();
  const waitText = (t, timeout = 10000) => page.getByText(t, { exact: false }).first().waitFor({ timeout });

  // ── 1. Pareamento ──
  await page.goto(`${TARGET_URL}/totem`);
  check('sem token cai no pareamento', page.url().includes('/totem/parear'));
  await page.fill('#code', 'ERRADO12');
  await page.click('button[type=submit]');
  check('código errado é recusado', await page.getByText('Código inválido').isVisible());
  await page.fill('#code', PAIR_CODE);
  await page.click('button[type=submit]');
  await waitText('Toque para começar');
  check('pareou e abriu a atração', true);
  await shot('01-atracao');

  // helpers de fluxo
  const keyboardType = async (str) => { for (const ch of str) await page.locator('.k-kb:visible .k-key', { hasText: new RegExp(`^${ch}$`, 'i') }).first().click(); };
  const addBurger = async () => {
    await page.locator('.k-card', { hasText: 'X-Burger' }).first().click();
    await page.getByRole('button', { name: 'Ao ponto' }).click();
    await page.locator('.k-opt', { hasText: 'Bacon' }).getByRole('button', { name: /Pôr Bacon/ }).click();
    await page.getByRole('button', { name: /^Adicionar · / }).click();
    await page.getByRole('dialog', { name: 'Item adicionado' }).waitFor();
    await btn('Continuar comprando').click(); // volta ao cardápio, mesma categoria
  };
  const toPayment = async ({ name = null, cpf = null } = {}) => {
    await btn('Finalizar pedido').click();
    await waitText('Que tal completar seu pedido?');
    await page.locator('.k-card', { hasText: 'Refrigerante' }).first().click();
    await waitText('Refrigerante lata adicionado');
    await page.getByRole('button', { name: /Não, obrigado|Seguir para o pedido/ }).click();
    await waitText('Seguir para seus dados');
    await btn('Seguir para seus dados').click();
    await waitText('Quer informar seus dados?');
    if (name) await keyboardType(name);
    if (cpf) { await page.locator('#k-cpf').click(); await keyboardType(cpf); }
    await btn(name || cpf ? 'Ir para o pagamento' : 'Pular').click();
    await waitText('Como você quer pagar?');
  };
  const startOrder = async (consumption) => {
    await btn('Toque para começar').click();
    await waitText('Onde você vai comer?');
    await page.getByRole('button', { name: consumption }).click();
    await waitText('Lanches');
  };

  // ── 2. Cardápio, regra obrigatória, total ──
  await startOrder('Para levar');
  await shot('02-cardapio');
  await page.locator('.k-card', { hasText: 'X-Burger' }).first().click();
  const addBtn = page.getByRole('button', { name: /^Adicionar · / });
  check('botão adicionar bloqueado sem escolha obrigatória', await addBtn.isDisabled());
  check('motivo escrito', await page.getByText('Falta escolher: Ponto da carne').isVisible());
  await shot('03-folha-produto');
  await page.getByRole('button', { name: 'Voltar', exact: true }).click();
  await addBurger();
  await shot('04-adicionado');
  check('cartão mostra "1 no pedido"', await page.getByText('1 no pedido').isVisible());
  await toPayment({ name: 'maria' });
  await shot('05-pagamento');
  check('total correto no pagamento (R$ 37,90)', await page.getByText('Total R$ 37,90').isVisible());

  // ── 3. Pagar no caixa ──
  await btn('Pagar no caixa').click();
  await waitText('Pague no caixa');
  const code1 = await page.locator('.senha').innerText();
  check('senha 001 no caixa', code1.trim() === '001', code1);
  await shot('06-caixa-senha');
  await btn('Novo pedido').click();
  await waitText('Toque para começar');

  // ── 4. Cartão débito aprovado via webhook ──
  await startOrder('Comer aqui');
  await addBurger();
  await toPayment();
  await btn('Cartão').click();
  await btn('Débito').click();
  await waitText('Siga na maquininha');
  await shot('07-espera-cartao');
  const charge = lastCharge();
  check('cobrança enviada com débito, 1x, valor correto', charge.formaPagamento === 'debito' && charge.parcelas === 1 && charge.valorCentavos === 3790 && charge.smartposId === 'SP-E2E', JSON.stringify(charge));
  const post = (tipo, dados, id) => page.request.post(`${TARGET_URL}/webhooks/connecttef`, {
    headers: { Authorization: 'Bearer whtoken', 'X-ConnectTEF-Event-Id': id, 'X-ConnectTEF-Event-Type': tipo },
    data: { id, tipo, criadoEm: new Date().toISOString(), dados },
  });
  const dados = { referencia: charge.referencia, documentoCliente: '12345678000199', status: 'aprovado', valorCentavos: 3790, formaPagamento: 'debito', parcelas: 1, smartposId: 'SP-E2E', bandeiraCartao: 'Visa', autorizacao: { codigo: '123456', numeroTransacao: '987654' } };
  const w = await post('pagamento.aprovado', dados, 'evt-ok-1');
  check('webhook aceito', w.status() < 300, String(w.status()));
  await post('pagamento.aprovado', dados, 'evt-ok-1'); // duplicado
  await waitText('Pedido confirmado!', 15000);
  const code2 = (await page.locator('.senha').innerText()).trim();
  check('cartão aprovado leva ao sucesso com senha 002', code2 === '002', code2);
  await shot('08-sucesso');
  await btn('Novo pedido').click();

  // ── 5. Cartão recusado → tentar no caixa ──
  await startOrder('Comer aqui');
  await addBurger();
  await toPayment();
  await btn('Cartão').click();
  await btn('Crédito à vista').click();
  await waitText('Siga na maquininha');
  const charge2 = lastCharge();
  await post('pagamento.recusado', { referencia: charge2.referencia, documentoCliente: '12345678000199', status: 'recusado', smartposId: 'SP-E2E', resultadoSmartPOS: { mensagemOperador: 'Cartão recusado pelo banco' } }, 'evt-rec-1');
  await waitText('Pagamento não aprovado', 15000);
  await shot('09-recusado');
  check('mensagem da recusa aparece', await page.getByText('Cartão recusado pelo banco').isVisible());
  await btn('Pagar no caixa').click();
  await waitText('Pague no caixa');
  check('recusado → caixa gera senha 003', (await page.locator('.senha').innerText()).trim() === '003');
  await btn('Novo pedido').click();

  // ── 6. Pix com CPF ──
  // Com maquininha dedicada o Pix vai para ela; o QR na tela (e o CPF) só aparece sem maquininha.
  artisan("\\App\\Models\\Kiosk::withoutGlobalScopes()->whereKey(1)->update(['payment_terminal_id'=>null]); echo 'ok';");
  await startOrder('Para levar');
  await addBurger();
  await toPayment();
  await btn('Pix').click();
  await waitText('Quer informar seus dados?');
  check('Pix sem CPF volta pedindo CPF (obrigatório, sem Pular)', await page.getByText('Obrigatório para pagar com Pix').isVisible() && (await page.getByRole('button', { name: 'Pular', exact: true }).count()) === 0);
  await page.locator('#k-cpf').click();
  await keyboardType('52998224725');
  check('máscara de CPF', (await page.locator('#k-cpf').inputValue()) === '529.982.247-25');
  await btn('Ir para o pagamento').click();
  await waitText('Como você quer pagar?');
  await btn('Pix').click();
  await waitText('Pague com Pix');
  await page.locator('.qr canvas').waitFor();
  check('QR renderizado', (await page.locator('.qr canvas').evaluate((c) => c.width)) > 100);
  await shot('10-pix');
  const pixOrder = artisan("echo 'ID=' . \\App\\Models\\Order::withoutGlobalScopes()->where('kiosk_id',1)->latest('id')->first()->id;");
  const pixId = parseInt(pixOrder.match(/ID=(\d+)/)[1], 10);
  // Pagamento confirmado (webhook Vindi equivalente): marca pago e libera pelo ponto único.
  artisan(`$o=\\App\\Models\\Order::withoutGlobalScopes()->find(${pixId}); $o->payments()->update(['status'=>'paid','paid_at'=>now()]); $o->update(['status'=>'paid']); app(\\App\\Services\\Kiosk\\KioskPaidHandler::class)->handle($o->fresh()); echo 'ok';`);
  await waitText('Pedido confirmado!', 15000);
  check('Pix pago leva ao sucesso (senha 004)', (await page.locator('.senha').innerText()).trim() === '004');
  await btn('Novo pedido').click();

  // ── 7. Menu admin com PIN ──
  await page.waitForFunction(() => window.Alpine && document.querySelector('.kiosk')?._x_dataStack); // Alpine iniciado
  const logo = page.locator('.attract .foot .k-logo').first();
  const box = await logo.boundingBox();
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
  await page.mouse.down();
  await page.waitForTimeout(3300);
  await page.mouse.up();
  await waitText('Digite o PIN');
  for (const d of '000000') await page.locator('.k-kb .k-key', { hasText: new RegExp(`^${d}$`) }).first().click();
  await page.locator('.k-key.act').click();
  await waitText('PIN incorreto');
  for (const d of '123456') await page.locator('.k-kb .k-key', { hasText: new RegExp(`^${d}$`) }).first().click();
  await page.locator('.k-key.act').click();
  await waitText('Recarregar cardápio');
  await shot('11-admin-aparelho');
  check('menu admin com PIN', true);
  await btn('Sair').click();

  // ── 8. Auditor de alvos de toque (>= 64px) nas telas principais ──
  async function audit(label) {
    const bad = await page.evaluate(() => [...document.querySelectorAll('.kiosk button, .kiosk .k-opt')]
      .filter((e) => e.offsetParent !== null)
      .map((e) => ({ t: (e.innerText || e.getAttribute('aria-label') || '').trim().slice(0, 24), w: Math.round(e.getBoundingClientRect().width), h: Math.round(e.getBoundingClientRect().height) }))
      .filter((r) => r.w < 64 || r.h < 64));
    check(`alvos >= 64px em ${label}`, bad.length === 0, JSON.stringify(bad));
  }
  for (const vp of [{ w: 1280, h: 800 }, { w: 1920, h: 1080 }, { w: 1080, h: 1920 }, { w: 800, h: 1280 }]) {
    await page.setViewportSize({ width: vp.w, height: vp.h });
    await page.goto(`${TARGET_URL}/totem`);
    await waitText('Toque para começar');
    await shot(`vp-${vp.w}x${vp.h}-atracao`);
    await audit(`atração ${vp.w}x${vp.h}`);
    await btn('Toque para começar').click();
    await waitText('Onde você vai comer?');
    await audit(`consumo ${vp.w}x${vp.h}`);
    await page.getByRole('button', { name: 'Comer aqui' }).click();
    await waitText('Lanches');
    await shot(`vp-${vp.w}x${vp.h}-menu`);
    await audit(`cardápio ${vp.w}x${vp.h}`);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
    check(`sem rolagem horizontal ${vp.w}x${vp.h}`, !overflow);
    await page.locator('.k-card', { hasText: 'X-Burger' }).first().click();
    await shot(`vp-${vp.w}x${vp.h}-folha`);
    await audit(`folha ${vp.w}x${vp.h}`);
    await page.getByRole('button', { name: 'Voltar', exact: true }).click();
    await btn('Recomeçar').click();
    await waitText('Toque para começar'); // espera o servidor limpar a sessão antes de recarregar
  }
  await page.setViewportSize({ width: 1280, height: 800 });

  // ── 9. Painel do lojista: fila do caixa, recebimento, cozinha ──
  await page.goto(`${TARGET_URL}/admin/login`);
  await page.fill('input[name=email]', 'admin@teste.com');
  await page.fill('input[name=password]', 'secret1234');
  await page.getByRole('button', { name: /entrar|log in|acessar/i }).first().click();
  await page.waitForURL(/admin|dashboard/, { timeout: 15000 });
  // Sem item de menu "Totem — caixa": o recebimento fica só no fluxo do caixa (PDV).
  const sidebarText = await page.locator('body').innerText();
  check('menu lateral não tem "Totem — caixa"', !sidebarText.includes('Totem — caixa'));
  await page.goto(`${TARGET_URL}/admin/pdv`);
  await page.getByText('Mesas / Comandas').waitFor();
  check('seletor do PDV avisa 2 senhas do totem no caixa', (await page.locator('[data-testid=kiosk-waiting]').innerText()).startsWith('2 senhas'));
  await shot('12-seletor-pdv');
  await page.locator('a', { hasText: 'Mesas / Comandas' }).click();
  await waitText('Totem — aguardando pagamento no caixa');
  check('comandas lista senha 001 e 003', (await page.getByText('001').count()) > 0 && (await page.getByText('003').count()) > 0);
  await shot('13-comandas-totem');
  await page.goto(`${TARGET_URL}/admin/kiosks`);
  await waitText('Totem balcão');
  await shot('14-painel-totens');
  check('painel mostra o totem online', await page.getByText('Online').first().isVisible());

  await page.goto(`${TARGET_URL}/admin/pdv/comandas`);
  await page.locator('button[title="Receber o pedido do totem"]', { hasText: '001' }).click();
  await waitText('Receber pedido do totem: senha 001');
  await shot('15-receber');
  await page.getByText('Dinheiro', { exact: true }).first().click();
  await page.locator('input[wire\\:model\\.live\\.debounce\\.300ms=cashReceivedInput]').first().fill('100');
  await page.getByRole('button', { name: /^Confirmar/ }).last().click();
  await page.waitForTimeout(2500);
  await shot('16-recebido');
  const st = artisan("$o=\\App\\Models\\Order::withoutGlobalScopes()->where('pickup_code',1)->first(); echo json_encode([$o->status,(bool)$o->kiosk_released_at,$o->payments()->where('status','paid')->count()]);");
  check('recebimento no caixa (PDV): pago, liberado para a cozinha, 1 pagamento', st.includes('"paid",true,1'), st);

  check('sem erros de JavaScript na tela', jsErrors.length === 0, jsErrors.join(' | '));
  await browser.close();

  const failed = results.filter((r) => !r.ok);
  console.log(`\n${results.length - failed.length}/${results.length} verificações ok`);
  if (failed.length) { console.log('FALHAS:', failed.map((f) => f.name)); process.exitCode = 1; }
})().catch((e) => { console.error('ERRO NO FLUXO:', e.message); process.exit(1); });
