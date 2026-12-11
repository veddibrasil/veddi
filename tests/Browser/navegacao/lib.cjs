const { chromium } = require(process.env.HOME + '/.claude/skills/playwright/node_modules/playwright');
const BASE = 'http://127.0.0.1:8765';
async function boot(size = { width: 1280, height: 620 }, email = 'admin@teste.com') {
  const b = await chromium.launch();
  const ctx = await b.newContext({ viewport: size, locale: 'pt-BR' });
  const p = await ctx.newPage();
  const errors = [];
  p.on('pageerror', (e) => errors.push(e.message));
  p.on('console', (m) => m.type() === 'error' && errors.push(m.text()));
  await p.goto(BASE + '/admin/login');
  await p.fill('input[name=email]', email);
  await p.fill('input[name=password]', 'secret1234');
  await Promise.all([p.waitForURL((u) => !u.pathname.endsWith('/login')), p.click('button[type=submit]')]);
  await p.waitForLoadState('networkidle');
  return { b, ctx, p, errors };
}
const results = [];
const check = (name, ok, extra = '') => { results.push(ok); console.log(`${ok ? 'OK ' : 'NOK'} ${name} ${extra}`); };
const done = async (b) => { await b.close(); const bad = results.filter((r) => !r).length; console.log(`${results.length - bad}/${results.length}`); };
module.exports = { boot, check, done, BASE };
