const { chromium } = require(process.env.HOME + '/.claude/skills/playwright/node_modules/playwright');
const { check, done, BASE } = require('./lib.cjs');

(async () => {
  const b = await chromium.launch();
  const p = await (await b.newContext({ viewport: { width: 1280, height: 720 }, locale: 'pt-BR' })).newPage();
  const errors = [];
  p.on('pageerror', (e) => errors.push(e.message));
  await p.route('**/viacep.com.br/**', (r) => r.fulfill({ json: { logradouro: 'Rua Teste', bairro: 'Centro', localidade: 'Maringá' } }));

  const idle = async () => { await p.waitForLoadState('networkidle'); await p.waitForTimeout(1200); };
  const active = () => p.evaluate(() => { const a = document.activeElement; return a?.id || a?.getAttribute('wire:model') || a?.tagName; });
  const click = async (name) => { await p.locator('button:visible').filter({ hasText: name }).first().click(); await idle(); };

  try {
    await p.goto(`${BASE}/veddi-burger`); await idle();
    await p.getByText('Matriz Centro').last().click(); await idle();
    await p.locator('button:has-text("+"):visible').last().click(); await idle();
    await click(/Ver carrinho/);
    await click(/Continuar/);
    await click(/Entrega/);
    const phone = p.locator('input[wire\\:keydown\\.enter="submitPhone"]');
    await phone.fill('44999887766'); await phone.press('Enter'); await idle();
    await p.getByText('Preencher meus dados').click(); await idle();
    check('chat: nome focado', (await active()) === 'chat-name', await active());
    await p.locator('#chat-name').fill('Maria Teste'); await p.locator('#chat-name').press('Enter'); await idle();
    check('chat: cupom focado', (await active()) === 'chat-coupon', await active());
    await click(/sem cupom/);
    check('chat: CEP focado', (await active()) === 'addr-cep', await active());
    await p.locator('#addr-cep').pressSequentially('87013000', { delay: 80 }); await p.waitForTimeout(2000);
    check('chat: CEP -> número', (await active()) === 'addr-number', await active());
    await p.keyboard.type('100'); await p.keyboard.press('Enter'); await p.waitForTimeout(300);
    check('chat: Enter no número -> complemento', (await active()) === 'addr-complement', await active());
  } catch (e) {
    check('chat', false, e.message.split('\n')[0]);
  }

  console.log('errors:', errors.slice(0, 5));
  await done(b);
})();
