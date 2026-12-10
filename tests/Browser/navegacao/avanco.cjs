const { boot, check, done, BASE } = require('./lib.cjs');
const { chromium, devices } = require(process.env.HOME + '/.claude/skills/playwright/node_modules/playwright');
(async () => {
  const { b, p, errors } = await boot();
  await p.evaluate(() => {
    const d = document.createElement('div');
    d.id = 'adv'; d.setAttribute('data-advance-scope', '');
    d.innerHTML = '<input id="n" x-data x-advance-at.card><input id="e" x-data x-advance-at="4"><input id="c">';
    document.getElementById('main-content').prepend(d); window.Alpine.initTree(d);
  });
  const id = () => p.evaluate(() => document.activeElement.id);
  await p.locator('#n').pressSequentially('411111111111111', { delay: 10 }); await p.waitForTimeout(100);
  check('cartão: 15 dígitos fica', (await id()) === 'n');
  await p.keyboard.type('1'); await p.waitForTimeout(150);
  check('cartão: 16 -> validade', (await id()) === 'e', await id());
  await p.keyboard.type('1229'); await p.waitForTimeout(150);
  check('validade -> cvv', (await id()) === 'c', await id());

  // Toque: revela sem abrir teclado.
  const br = await chromium.launch();
  const m = await (await br.newContext({ ...devices['Pixel 7'], locale: 'pt-BR' })).newPage();
  await m.goto(BASE + '/admin/login'); await m.fill('input[name=email]', 'admin@teste.com'); await m.fill('input[name=password]', 'secret1234');
  await Promise.all([m.waitForURL((u) => !u.pathname.endsWith('/login')), m.click('button[type=submit]')]);
  await m.goto(BASE + '/admin/users'); await m.waitForLoadState('networkidle');
  await m.locator('[wire\\:click*="showCreateForm"], [wire\\:click^="openCreate"], [wire\\:click^="toggleCreate"]').first().click();
  await m.waitForTimeout(1500);
  const tag = await m.evaluate(() => document.activeElement.tagName);
  check('celular: não abre teclado', tag !== 'INPUT', tag);
  await br.close();
  console.log('errors:', errors.filter((e) => !/WebSocket/.test(e)).slice(0, 4));
  await done(b);
})();
