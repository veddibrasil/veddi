const { boot, check, done, BASE } = require('./lib.cjs');
(async () => {
  const { b, p, errors } = await boot({ width: 1280, height: 420 });
  await p.goto(BASE + '/admin/categories'); await p.waitForLoadState('networkidle');
  await p.evaluate(() => scrollTo(0, 99999)); await p.waitForTimeout(200);
  const before = await p.evaluate(() => scrollY);
  await p.locator('nav[aria-label="Pagination Navigation"] button[wire\\:click^="nextPage"]:visible').first().click();
  await p.waitForLoadState('networkidle'); await p.waitForTimeout(1200);
  const r = await p.evaluate(() => ({ y: Math.round(scrollY), page: location.search, top: Math.round(document.querySelector('#main-content .divide-y')?.getBoundingClientRect().top ?? -999) }));
  check('paginação: começo da lista', r.top >= -5 && r.top < 300 && r.page.includes('page=2'), `${before} -> ${JSON.stringify(r)}`);
  console.log('errors:', errors.slice(0, 4));
  await done(b);
})();
