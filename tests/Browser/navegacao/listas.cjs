const { boot, check, done, BASE } = require('./lib.cjs');
(async () => {
  const { b, p, errors } = await boot({ width: 1280, height: 420 });
  const go = async (path) => { await p.goto(BASE + path); await p.waitForLoadState('networkidle'); await p.waitForTimeout(300); };
  const idle = async () => { await p.waitForLoadState('networkidle'); await p.waitForTimeout(900); };
  const state = () => p.evaluate(() => ({ url: location.pathname + location.search, y: Math.round(scrollY) }));

  await go('/admin/products?search=X');
  await p.evaluate(() => scrollTo(0, 250)); await p.waitForTimeout(200);
  const before = await state();
  await p.locator('#main-content a[href$="/products/2/edit"]:visible').first().click();
  await idle();
  console.log('child', (await state()).url);
  await p.locator('a[aria-label^="Voltar"]').first().click();
  await idle();
  const back = await state();
  check('seta voltar: filtro e rolagem', back.url === before.url && Math.abs(back.y - before.y) < 40, `${JSON.stringify(before)} -> ${JSON.stringify(back)}`);

  await p.locator('#main-content a[href$="/products/2/edit"]:visible').first().click();
  await idle();
  await Promise.all([p.waitForURL((u) => u.pathname === '/admin/products'), p.getByRole('button', { name: /Salvar/ }).last().click()]);
  await idle(); await idle();
  const saved = await state();
  check('salvar: volta com filtro e rolagem', saved.url === before.url && Math.abs(saved.y - before.y) < 40, JSON.stringify(saved));

  await go('/admin/orders?status=delivered');
  check('pedidos: filtro na URL aplicado', (await p.locator('body').count()) === 1 && (await state()).url.includes('status=delivered'));
  console.log('errors:', [...new Set(errors)].filter((e) => !/WebSocket/.test(e)).slice(0, 8));
  await done(b);
})();
