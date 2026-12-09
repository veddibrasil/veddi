// Maquininha aprova valor diferente do cobrado: totem manda procurar atendente, gerente libera ou cancela.
// Requer o seed; ver README.
const { chromium } = require('playwright');
const fs = require('fs');

const TARGET_URL = 'http://127.0.0.1:8123';
const SC = process.env.SC;
const SHOTS = '/tmp/kiosk-mismatch';
fs.mkdirSync(SHOTS, { recursive: true });

const results = [];
const check = (name, ok, extra = '') => { results.push({ name, ok }); console.log(`${ok ? '✅' : '❌'} ${name} ${ok ? '' : extra}`); };
const lastCharge = () => JSON.parse(fs.readFileSync(`${SC}/stub.log`, 'utf8').trim().split('\n').filter((l) => l.includes('/v1/payments')).pop().split('/v1/payments ')[1]);

(async () => {
  const browser = await chromium.launch({ headless: true });
  const jsErrors = [];
  const open = async () => {
    const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
    await context.routeWebSocket(/:517\d/, () => {});
    const p = await context.newPage();
    p.on('pageerror', (e) => jsErrors.push(e.message));
    return p;
  };
  const kiosk = await open();
  const btn = (name) => kiosk.getByRole('button', { name, exact: false }).first();
  const wait = (page, t, timeout = 15000) => page.getByText(t, { exact: false }).first().waitFor({ timeout });

  await kiosk.goto(`${TARGET_URL}/totem`);
  await kiosk.fill('#code', fs.readFileSync(`${SC}/code.txt`, 'utf8').trim());
  await kiosk.click('button[type=submit]');
  await wait(kiosk, 'Toque para começar');

  const sellWithWrongAmount = async (eventId) => {
    await btn('Toque para começar').click();
    await kiosk.getByRole('button', { name: 'Comer aqui' }).click();
    await kiosk.locator('.k-card', { hasText: 'X-Bacon' }).first().click();
    await kiosk.locator('.k-cartl').click();
    await btn('Seguir para seus dados').click();
    await btn('Pular').click();
    await btn('Cartão').click();
    await btn('Débito').click();
    await wait(kiosk, 'Siga na maquininha');
    const charge = lastCharge();
    const res = await kiosk.request.post(`${TARGET_URL}/webhooks/connecttef`, {
      headers: { Authorization: 'Bearer whtoken', 'X-ConnectTEF-Event-Id': eventId, 'X-ConnectTEF-Event-Type': 'pagamento.aprovado' },
      data: { id: eventId, tipo: 'pagamento.aprovado', dados: { referencia: charge.referencia, documentoCliente: '12345678000199', status: 'aprovado', valorCentavos: 100, formaPagamento: 'debito', parcelas: 1, smartposId: 'SP-E2E' } },
    });
    check('webhook aceito', res.status() < 300, String(res.status()));
    await wait(kiosk, 'Não conseguimos confirmar');
    check('totem manda procurar um atendente, sem confirmar o pedido', await kiosk.getByText('Procure um atendente').isVisible() && (await kiosk.getByText('Pedido confirmado').count()) === 0);
    await btn('Entendi').click();
    await wait(kiosk, 'Toque para começar');
  };

  await sellWithWrongAmount('evt-div-1');
  await sellWithWrongAmount('evt-div-2');

  const admin = await open();
  await admin.goto(`${TARGET_URL}/admin/login`);
  await admin.fill('input[name=email]', 'admin@teste.com');
  await admin.fill('input[name=password]', 'secret1234');
  await admin.getByRole('button', { name: /entrar|log in|acessar/i }).first().click();
  await admin.waitForURL(/admin|dashboard/, { timeout: 15000 });
  await admin.goto(`${TARGET_URL}/admin/pdv/conciliacao-maquininha`);
  await wait(admin, 'Valor aprovado diferente do cobrado');
  check('conciliação mostra cobrado e aprovado', (await admin.getByText('Cobrado R$ 29,90, aprovado R$ 1,00').count()) === 2);
  await admin.screenshot({ path: `${SHOTS}/01-conciliacao.png`, fullPage: true });

  admin.on('dialog', (d) => d.accept());
  await admin.getByRole('button', { name: 'Liberar pedido' }).first().click();
  await wait(admin, 'Pedido liberado para a produção.');
  check('gerente libera o primeiro', (await admin.getByRole('button', { name: 'Liberar pedido' }).count()) === 1);
  await admin.getByRole('button', { name: 'Já devolvi: cancelar' }).first().click();
  await wait(admin, 'Pedido cancelado e devolução registrada.');
  check('gerente cancela o segundo e a seção some', (await admin.getByText('Valor aprovado diferente do cobrado').count()) === 0);
  await admin.screenshot({ path: `${SHOTS}/02-resolvido.png`, fullPage: true });

  check('sem erros de JavaScript', jsErrors.length === 0, jsErrors.join(' | '));
  await browser.close();

  const failed = results.filter((r) => !r.ok);
  console.log(`\n${results.length - failed.length}/${results.length} verificações ok`);
  if (failed.length) process.exitCode = 1;
})().catch((e) => { console.error('ERRO NO FLUXO:', e.message); process.exit(1); });
