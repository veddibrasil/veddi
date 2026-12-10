const { boot, check, done, BASE } = require('./lib.cjs');
(async () => {
  const { b, p, errors } = await boot();
  await p.goto(BASE + '/admin/dashboard'); await p.waitForLoadState('networkidle');
  const sb = () => p.evaluate(() => { const e = document.querySelector('.veddi-sidebar'); return { top: e.scrollTop, h: e.scrollHeight, c: e.clientHeight, current: e.querySelector('[data-flux-sidebar-item][data-current]')?.textContent.trim() }; });
  await p.evaluate(() => { document.querySelector('.veddi-sidebar').scrollTop = 9999; });
  const before = await sb();
  await p.click('.veddi-sidebar a:has-text("Carteira")'); await p.waitForURL('**/wallet'); await p.waitForTimeout(600);
  const after = await sb();
  check('sidebar mantem scroll', Math.abs(before.top - after.top) < 5, JSON.stringify({ before, after }));
  // janela: voltar do navegador
  await p.goto(BASE + '/admin/products'); await p.waitForLoadState('networkidle');
  await p.evaluate(() => window.scrollTo(0, 400));
  const y0 = await p.evaluate(() => window.scrollY);
  await p.click('.veddi-sidebar a:has-text("Categorias")'); await p.waitForURL('**/categories'); await p.waitForTimeout(500);
  const y1 = await p.evaluate(() => window.scrollY);
  await p.goBack(); await p.waitForTimeout(900);
  const y2 = await p.evaluate(() => window.scrollY);
  check('voltar do navegador restaura janela', y0 > 0 && Math.abs(y2 - y0) < 5, JSON.stringify({ y0, y1, y2 }));
  console.log('errors', errors.slice(0, 5));
  await done(b);
})();
