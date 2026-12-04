// Cupom no totem, ponta a ponta no navegador. Requer o seed (cupons BEMVINDO10, TELEFONE5 e SOPIX); ver README.
const { chromium } = require('playwright');
const fs = require('fs');

const TARGET_URL = 'http://127.0.0.1:8123';
const SC = process.env.SC; // pasta descartável (stub.log, code.txt)
// Roda PHP no app de teste (mesmo ambiente descartável do servidor).
const terminal = (value) => require('child_process').execSync(`php artisan tinker --execute="\\App\\Models\\Kiosk::withoutGlobalScopes()->whereKey(1)->update(['payment_terminal_id' => ${value}]);"`, { env: process.env });
const PAIR_CODE = fs.readFileSync(`${SC}/code.txt`, 'utf8').trim();
const SHOTS = '/tmp/kiosk-coupon';
fs.mkdirSync(SHOTS, { recursive: true });

const results = [];
const check = (name, ok, extra = '') => { results.push({ name, ok }); console.log(`${ok ? '✅' : '❌'} ${name} ${ok ? '' : extra}`); };
const lastCharge = () => {
  const lines = fs.readFileSync(`${SC}/stub.log`, 'utf8').trim().split('\n').filter((l) => l.includes('/v1/payments'));
  return JSON.parse(lines[lines.length - 1].split('/v1/payments ')[1]);
};

(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  await ctx.routeWebSocket(/:517\d/, () => {});
  const page = await ctx.newPage();
  const jsErrors = [];
  page.on('pageerror', (e) => jsErrors.push(e.message));
  const shot = (n) => page.screenshot({ path: `${SHOTS}/${n}.png` });
  const btn = (name) => page.getByRole('button', { name, exact: false }).first();
  const waitText = (t, timeout = 10000) => page.getByText(t, { exact: false }).first().waitFor({ timeout });
  const body = () => page.locator('.kiosk').innerText();
  const type = async (str) => { for (const ch of str) await page.locator('.k-kb:visible .k-key', { hasText: new RegExp(`^${ch}$`, 'i') }).first().click(); };

  await page.goto(`${TARGET_URL}/totem`);
  await page.fill('#code', PAIR_CODE);
  await page.click('button[type=submit]');
  await waitText('Toque para começar');

  const toReview = async () => {
    await btn('Toque para começar').click();
    await page.getByRole('button', { name: 'Comer aqui' }).click();
    await waitText('Lanches');
    await page.locator('.k-card', { hasText: 'X-Burger' }).first().click();
    await page.getByRole('button', { name: 'Ao ponto' }).click();
    await page.getByRole('button', { name: /^Adicionar · / }).click();
    await btn('Ver meu pedido').click();
    await waitText('Tem cupom?');
  };
  // Em telas baixas o título some (k-short): espera o campo.
  const openCoupon = async () => { await btn('Tem cupom?').click(); await page.getByLabel('Código do cupom').waitFor(); };
  const applyCoupon = async (code) => { await openCoupon(); await type(code); await btn('Aplicar cupom').click(); };
  const restart = async () => {
    await page.getByRole('button', { name: /Recomeçar|Novo pedido/ }).first().click();
    await waitText('Toque para começar');
  };

  // Auditoria de layout: nada cortado, coberto, menor que 64 px ou sobreposto.
  async function audit(label) {
    const problems = await page.evaluate(() => {
      const out = [];
      const els = [...document.querySelectorAll('.kiosk button, .kiosk input')].filter((e) => e.offsetParent !== null && !e.closest('.k-lock, .k-idle'));
      const name = (e) => (e.innerText || e.getAttribute('aria-label') || e.id || '').trim().slice(0, 20);
      const rects = els.map((e) => ({ e, r: e.getBoundingClientRect() }));
      for (const { e, r } of rects) {
        const scroller = e.closest('.k-form, .k-list, .k-sum, .k-center');
        if (scroller && scroller.scrollHeight > scroller.clientHeight + 1) continue; // alcançável por rolagem
        if (r.width < 63.5 || r.height < 63.5) out.push(`pequeno ${name(e)} ${Math.round(r.width)}x${Math.round(r.height)}`);
        if (r.left < -1 || r.top < -1 || r.right > innerWidth + 1 || r.bottom > innerHeight + 1) out.push(`fora ${name(e)}`);
        else {
          const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
          if (hit && hit !== e && !e.contains(hit)) out.push(`coberto ${name(e)}`);
        }
      }
      if (document.documentElement.scrollWidth > innerWidth + 1) out.push('rolagem horizontal');
      return out;
    });
    check(`layout ${label}`, problems.length === 0, problems.slice(0, 6).join(' | '));
  }

  // Visível de verdade: dentro da tela e não coberto (o auditor ignora o que dá para rolar).
  const onScreen = (locator) => locator.evaluate((el) => {
    const r = el.getBoundingClientRect();
    const hit = (y) => { const h = document.elementFromPoint(r.left + r.width / 2, y); return h === el || el.contains(h); };
    return r.top >= 0 && r.bottom <= innerHeight && hit(r.top + 4) && hit(r.bottom - 4);
  });

  // ── 1. Código errado, depois certo; carrinho recalcula; remover ──
  await toReview();
  await applyCoupon('NAOEXISTE');
  await waitText('Cupom inválido ou inativo.');
  check('código errado mostra o motivo e mantém o campo aberto', await page.getByLabel('Código do cupom').isVisible());
  await shot('01-erro');
  await btn('Voltar').click();
  await applyCoupon('BEMVINDO10');
  await waitText('Cupom BEMVINDO10');
  check('desconto de 10% no resumo (25,90 → 23,31)', (await body()).includes('−R$ 2,59') && (await body()).includes('R$ 23,31'), await body());
  await shot('02-aplicado');
  await page.getByRole('button', { name: /Mais uma unidade de X-Burger/ }).click();
  await waitText('R$ 46,62');
  check('mais uma unidade recalcula o desconto (46,62)', true);
  await btn('Remover cupom').click();
  await waitText('Tem cupom?');
  check('remover volta ao preço cheio', (await body()).includes('R$ 51,80'));
  await restart();

  // ── 2. Limite por cliente: telefone obrigatório ──
  await toReview();
  await applyCoupon('TELEFONE5');
  await waitText('Vamos pedir seu telefone');
  await btn('Seguir para seus dados').click();
  await waitText('Telefone *');
  check('sem "Pular" quando o cupom pede telefone', (await page.getByRole('button', { name: 'Pular', exact: true }).count()) === 0);
  await btn('Ir para o pagamento').click();
  await waitText('Informe seu telefone com DDD');
  await page.locator('#k-phone').click();
  await type('11988887777');
  check('máscara de telefone', (await page.locator('#k-phone').inputValue()) === '(11) 98888-7777', await page.locator('#k-phone').inputValue());
  await shot('03-telefone');
  await btn('Ir para o pagamento').click();
  await waitText('Como você quer pagar?');
  check('pagamento mostra economia e total (20,90)', (await body()).includes('você economiza R$ 5,00') && (await body()).includes('Total R$ 20,90'));
  await shot('04-pagamento');
  await btn('Pagar no caixa').click();
  await waitText('Pague no caixa');
  const senhaCaixa = (await page.locator('.senha').innerText()).trim();
  check('pedido no caixa com cupom gera senha', senhaCaixa === '001', senhaCaixa);
  await restart();

  // ── 3. Mesmo telefone não usa duas vezes ──
  await toReview();
  await applyCoupon('TELEFONE5');
  await btn('Seguir para seus dados').click();
  await page.locator('#k-phone').click();
  await type('11988887777');
  await btn('Ir para o pagamento').click();
  await waitText('Você já utilizou este cupom');
  await page.waitForTimeout(300);
  check('segundo uso com o mesmo telefone é recusado, com o aviso à vista', await onScreen(page.getByRole('alert').filter({ hasText: 'Você já utilizou' })));
  check('campo de telefone continua à vista depois do erro', await onScreen(page.locator('#k-phone')));
  await shot('05-ja-usou');
  await btn('Sem cupom').click();
  await waitText('Quer informar seus dados?');
  await btn('Pular').click();
  await waitText('Como você quer pagar?');
  check('"Sem cupom" segue pelo preço cheio', (await body()).includes('Total R$ 25,90'));
  await restart();

  // ── 4. Cupom só Pix ──
  // Com maquininha o Pix vai para ela; o QR na tela (e o CPF) só aparece sem maquininha.
  terminal('null');
  await toReview();
  await applyCoupon('SOPIX');
  await waitText('Vale só no Pix');
  await btn('Seguir para seus dados').click();
  await btn('Pular').click();
  await waitText('Como você quer pagar?');
  check('só o Pix é oferecido', (await page.locator('.k-pay .k-btn').allInnerTexts()).map((t) => t.trim()).join(',') === 'Pix');
  await btn('Pix').click();
  await waitText('Obrigatório para pagar com Pix');
  await page.locator('#k-cpf').click();
  await type('52998224725');
  await btn('Ir para o pagamento').click();
  await waitText('Como você quer pagar?');
  await btn('Pix').click();
  await waitText('Pague com Pix');
  check('QR cobra o valor com desconto (20,72)', (await body()).includes('R$ 20,72'));
  await shot('06-pix');
  await page.getByRole('button', { name: 'Cancelar', exact: true }).click();
  await waitText('Toque para começar');

  // ── 5. Cartão com cupom, aprovado por webhook ──
  terminal(1);
  await toReview();
  await applyCoupon('BEMVINDO10');
  await waitText('Cupom BEMVINDO10');
  await btn('Seguir para seus dados').click();
  await btn('Pular').click();
  await btn('Cartão').click();
  await btn('Débito').click();
  await waitText('Siga na maquininha');
  const charge = lastCharge();
  check('maquininha recebe 2331 centavos', charge.valorCentavos === 2331, JSON.stringify(charge));
  const res = await page.request.post(`${TARGET_URL}/webhooks/connecttef`, {
    headers: { Authorization: 'Bearer whtoken', 'X-ConnectTEF-Event-Id': 'evt-cupom-1', 'X-ConnectTEF-Event-Type': 'pagamento.aprovado' },
    data: { id: 'evt-cupom-1', tipo: 'pagamento.aprovado', criadoEm: new Date().toISOString(), dados: { referencia: charge.referencia, documentoCliente: '12345678000199', status: 'aprovado', valorCentavos: 2331, formaPagamento: 'debito', parcelas: 1, smartposId: 'SP-E2E', bandeiraCartao: 'Visa', autorizacao: { codigo: '123456', numeroTransacao: '987654' } } },
  });
  check('webhook aceito', res.status() < 300, String(res.status()));
  await waitText('Pedido confirmado!', 15000);
  check('cartão com cupom chega ao sucesso', true);
  await restart();

  // ── 6. Layout das telas com cupom em vários formatos ──
  for (const [w, h] of [[1280, 800], [1920, 1080], [1080, 1920], [800, 1280], [1024, 600], [720, 1280]]) {
    await page.setViewportSize({ width: w, height: h });
    await page.goto(`${TARGET_URL}/totem`);
    await waitText('Toque para começar');
    await toReview();
    await audit(`revisão ${w}x${h}`);
    await openCoupon();
    await type('TELEFONE5');
    await shot(`vp-${w}x${h}-digitar`);
    await audit(`digitar cupom ${w}x${h}`);
    await btn('Aplicar cupom').click();
    await waitText('Vamos pedir seu telefone');
    await shot(`vp-${w}x${h}-revisao`);
    await audit(`revisão com cupom ${w}x${h}`);
    check(`botão de seguir à vista sem rolar ${w}x${h}`, await onScreen(btn('Seguir para seus dados')));
    await btn('Seguir para seus dados').click();
    await waitText('Telefone *');
    await page.locator('#k-phone').click();
    await page.waitForTimeout(250);
    await type('11977776666');
    await shot(`vp-${w}x${h}-telefone`);
    await audit(`telefone ${w}x${h}`);
    check(`campo de telefone visível enquanto digita ${w}x${h}`, await onScreen(page.locator('#k-phone')));
    await btn('Ir para o pagamento').click();
    await waitText('Como você quer pagar?');
    await shot(`vp-${w}x${h}-pagamento`);
    await audit(`pagamento com cupom ${w}x${h}`);
    await restart();
  }
  await page.setViewportSize({ width: 1280, height: 800 });

  // ── 7. Caixa recebe o pedido com cupom ──
  await page.goto(`${TARGET_URL}/admin/login`);
  await page.fill('input[name=email]', 'admin@teste.com');
  await page.fill('input[name=password]', 'secret1234');
  await page.getByRole('button', { name: /entrar|log in|acessar/i }).first().click();
  await page.waitForURL(/admin|dashboard/, { timeout: 15000 });
  await page.goto(`${TARGET_URL}/admin/pdv/comandas`);
  await page.locator('button[title="Receber o pedido do totem"]', { hasText: '001' }).click();
  await waitText('Receber pedido do totem: senha 001');
  check('caixa vê o cupom já descontado', await page.getByText('Cupom TELEFONE5: − R$ 5,00').isVisible());
  await shot('07-caixa');
  await page.getByText('Dinheiro', { exact: true }).first().click();
  await page.locator('input[wire\\:model\\.live\\.debounce\\.300ms=cashReceivedInput]').first().fill('30');
  await page.getByRole('button', { name: /^Confirmar/ }).last().click();
  await page.waitForTimeout(2500);
  check('recebimento concluído', (await page.locator('button[title="Receber o pedido do totem"]', { hasText: '001' }).count()) === 0);

  // ── 8. Lojista vê a opção no painel ──
  await page.goto(`${TARGET_URL}/admin/kiosks`);
  await waitText('Totem balcão');
  await page.getByRole('button', { name: 'Configurar' }).first().click();
  await waitText('Aceitar cupom de desconto');
  check('painel mostra "Aceitar cupom de desconto"', true);
  await shot('08-painel');

  check('sem erros de JavaScript', jsErrors.length === 0, jsErrors.join(' | '));
  await browser.close();

  const failed = results.filter((r) => !r.ok);
  console.log(`\n${results.length - failed.length}/${results.length} verificações ok`);
  if (failed.length) { console.log('FALHAS:', failed.map((f) => f.name)); process.exitCode = 1; }
})().catch((e) => { console.error('ERRO NO FLUXO:', e.message); process.exit(1); });
