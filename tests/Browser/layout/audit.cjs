// Playwright do skill do Claude, se houver; senão o do próprio projeto.
const { chromium } = (() => { try { return require(process.env.HOME + '/.claude/skills/playwright/node_modules/playwright'); } catch { return require('playwright'); } })();
const fs = require('fs');
// Auditoria de layout (docs/plano-padronizacao-ui.md). Sai com código 1 se houver violação. Ver README.md.
const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const SC = process.env.SC;
if (!SC) { console.error('Defina SC (pasta descartável).'); process.exit(1); }
// THEME=dark roda no tema escuro; AXE=/caminho/axe.min.js acrescenta contraste e ARIA (WCAG 2 A/AA).
const DARK = process.env.THEME === 'dark';
const AXE = process.env.AXE;
const SHOTS = `${SC}/shots${DARK ? '-dark' : ''}`;
fs.mkdirSync(SHOTS, { recursive: true });
const ROLES = ['gerente', 'caixa', 'cozinha', 'bar', 'entrega', 'garcom'];

const admin = ['dashboard','orders','orders/report','orders/1','orders/8','kiosks/caixa','categories','products','products/bulk-edit','products/create','products/1/edit','products/1/recipe','fiscal/tributacao','stock/products','stock','stock/suppliers','stock/coverage','stock/entries','stock/comprar','stock/cotacoes','products/import','finance/reconciliation','stock/relatorios','stock/counts','stock/losses','stock/movements','stock/settings','fiscal/controle','fiscal/notas','fiscal/configuracoes','settings','primeiros-passos','settings/whatsapp','kiosks','branches','branches/create','branches/1/edit','branches/1/delivery','branches/1/payments','branches/1/printer','branches/1/service-charges','branches/1/tables','branches/1/pauses','branches/1/maquininhas','settings/ifood','settings/99food','settings/keeta','integrations','reports/sold-items','roles','users','users/5/permissions','coupons','billing','wallet','pdv','pdv/impressao','pdv/comandas','pdv/report','pdv/conciliacao-maquininha','orders/kds','products/channel-prices','products/pauses','reports/chat-funnel','reports/menu-engineering','reviews','crm/clientes','crm/campanhas','crm/campanhas/nova','delivery/dispatch','finance/channel-results','settings/maquininhas','settings/api','sem-acesso','reservations','team/schedules','novidades','pdv/service-charges'].map((p) => '/admin/' + p).concat(['/settings/profile','/settings/password','/settings/appearance','/settings/two-factor']);

admin.push(...['finance', 'products/import', 'stock/cotacoes', ...[
  'payables', 'receivables', 'receivables-sales', 'accounts', 'reconciliation', 'marketplace-settlements',
  'dre', 'cash-flow', 'taxes', 'settings', 'accountant',
].map((path) => 'finance/' + path)].map((path) => '/admin/' + path));

const sup = ['marketing','dashboard','companies','companies/create','companies/1','companies/1/edit','users','users/2/permissions','permissions','whatsapp','integracoes','marketing/campaigns','marketing/campaigns/create','marketing/templates','marketing/templates/create','marketing/segments','marketing/contacts','marketing/automations','marketing/automations/create','marketing/suppressions','announcements','announcements/create','health'].map((p) => '/superadmin/' + p);

const publicPages = ['/admin/login','/admin/forgot-password','/cadastro','/docs','/termos-de-uso','/politica-de-privacidade','/veddi-burger','/veddi-burger/reservas','/loja/veddi-burger','/totem/parear','/payment/complete','/m/' + 'a1B2'.repeat(10)];

// Telas de operação em tela cheia: cabeçalho próprio.
const FULLSCREEN = /^\/admin\/(pdv\/(impressao|comandas)|orders\/kds|sem-acesso)|two-factor/;

const redirects = new Map([
  ['/admin/settings/maquininhas', '/admin/branches'],
  ['/admin/wallet', '/admin/finance/receivables-sales'],
  ['/admin/pdv/comandas', '/admin/pdv/impressao'],
  ['/settings/two-factor', '/admin/user/confirm-password'],
  ['/superadmin/marketing', '/superadmin/marketing/campaigns'],
]);

const rules = (r) => {
  const bad = [];
  if (r.error) return [['carregamento', r.error]];
  // Para os papéis operacionais, 403 é o esperado fora das telas deles (RouteAccessMatrixTest).
  const role = ROLES.includes(r.suite);
  if (role && r.status === 403) return [];
  (r.axe || []).forEach((v) => bad.push([`axe:${v.id}`, `${v.count}x ${v.sample}`]));
  if (r.status !== 200) bad.push(['status', String(r.status)]);
  if (r.final !== r.path && redirects.get(r.path) !== r.final) bad.push(['destino-inesperado', r.final]);
  if (r.missingDescription) bad.push(['descricao-ausente', r.title]);
  if (r.suite === 'public' && !r.h1.length) bad.push(['titulo-publico-ausente', r.title]);
  if (r.errors.length) bad.push(['console', r.errors[0]]);
  if (r.docOverflow > 1) bad.push(['rolagem-horizontal', `${r.docOverflow}px`]);
  if (r.noLabel.length) bad.push(['campo-sem-rotulo', r.noLabel[0]]);
  if (r.noName.length) bad.push(['botao-sem-nome', r.noName[0]]);
  r.tables.forEach((t) => t.misaligned.forEach((m) => bad.push(['coluna-desalinhada', `${m.col}: th ${m.th} / td ${m.td}`])));
  if (r.small.length) bad.push(['alvo-menor-que-32px', r.small.join(', ')]);
  if ((role || ['admin', 'super', 'vazio'].includes(r.suite)) && !FULLSCREEN.test(r.path)) {
    if (r.h1.length !== 1) bad.push(['h1', `${r.h1.length} na tela`]);
    else if (r.h1[0].size !== '24px' || r.h1[0].weight !== '700') bad.push(['h1', `${r.h1[0].size}/${r.h1[0].weight}`]);
  }
  return bad;
};

const SUITES = {
  admin: { email: 'admin@teste.com', paths: admin },
  vazio: { email: 'vazio@teste.com', paths: ['dashboard','orders','categories','products','branches','coupons','stock/products','stock/suppliers','stock/entries','stock/movements','fiscal/notas','fiscal/controle','kiosks','users','wallet','pdv','reports/sold-items','primeiros-passos'].map((p) => '/admin/' + p) },
  super: { email: 'super@teste.com', paths: sup },
  public: { email: null, paths: publicPages },
  ...Object.fromEntries(ROLES.map((role) => [role, { email: `${role}@teste.com`, paths: admin, group: 'papeis' }])),
};
const VIEWPORTS = { desk: { width: 1440, height: 900 }, tab: { width: 820, height: 1180 }, mob: { width: 390, height: 844 } };

const probe = (suite) => {
  const vis = (el) => { const r = el.getBoundingClientRect(); const s = getComputedStyle(el); return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none'; };
  const txt = (el) => (el.innerText || el.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 60);
  const q = (s, root = document) => [...root.querySelectorAll(s)].filter(vis);
  const main = document.querySelector('[data-flux-main]') || document.querySelector('main') || document.body;
  const px = (el, p) => getComputedStyle(el)[p];
  const h1 = q('h1', suite === 'public' ? document : main).map((e) => ({ t: txt(e), size: px(e, 'fontSize'), weight: px(e, 'fontWeight') }));
  const headings = q('h1,h2,h3,h4', main).map((e) => +e.tagName[1]);
  const first = main.firstElementChild;
  const mr = main.getBoundingClientRect();
  let contentWidth = 0, contentLeft = 9999;
  [...main.querySelectorAll(':scope > *, :scope > div > *')].filter(vis).forEach((e) => { const r = e.getBoundingClientRect(); contentWidth = Math.max(contentWidth, r.width); contentLeft = Math.min(contentLeft, r.left - mr.left); });
  const tables = q('table', main).map((t) => {
    const ths = [...t.querySelectorAll('thead th')];
    const row = t.querySelector('tbody tr');
    const tds = row ? [...row.children] : [];
    const norm = (a) => a === 'start' ? 'left' : a === 'end' ? 'right' : a;
    // Empilhada no celular não tem cabeçalho; mapa de calor é matriz, não listagem.
    const compare = t.tHead && getComputedStyle(t.tHead).display !== 'none' && !t.classList.contains('border-separate');
    const misaligned = compare && ths.length === tds.length ? ths.map((th, i) => ({ col: txt(th) || `#${i}`, th: norm(px(th, 'textAlign')), td: norm(px(tds[i], 'textAlign')) })).filter((x) => x.th !== x.td) : [];
    const wrap = t.closest('.overflow-x-auto, .overflow-auto');
    return {
      cols: ths.map(txt), stack: t.classList.contains('table-stack'), misaligned,
      th: ths[0] ? `${px(ths[0], 'fontSize')}/${px(ths[0], 'fontWeight')}/${px(ths[0], 'textTransform')}/pad ${px(ths[0], 'paddingTop')} ${px(ths[0], 'paddingLeft')}` : 'sem-thead',
      td: tds[0] ? `${px(tds[0], 'fontSize')}/pad ${px(tds[0], 'paddingTop')} ${px(tds[0], 'paddingLeft')}` : null,
      cardWrap: (() => { const c = t.closest('[class*="rounded"]'); return c ? c.className.split(/\s+/).filter((x) => /^(rounded|shadow|border)/.test(x)).join(' ') : 'sem-card'; })(),
      overflowCut: t.scrollWidth > (t.parentElement.clientWidth + 2) && !wrap,
      unlabeledTh: ths.filter((h) => !txt(h) && !h.getAttribute('aria-label')).length,
    };
  });
  const name = (el) => (el.getAttribute('aria-label') || (el.labels && [...el.labels].map(txt).join(' ')) || el.getAttribute('aria-labelledby') || el.getAttribute('title') || '').trim();
  const controls = q('input:not([type=hidden]), select, textarea', main);
  const noLabel = controls.filter((e) => !name(e) && !e.closest('label') && !e.closest('ui-field, [data-flux-field]')?.querySelector('label,[data-flux-label]')).map((e) => `${e.tagName.toLowerCase()}[${e.type || ''}] ph="${e.placeholder || ''}" model=${[...e.attributes].find((a) => a.name.startsWith('wire:model'))?.value || ''}`);
  const heights = {}; controls.filter((e) => !['checkbox', 'radio', 'file', 'color', 'range'].includes(e.type) && e.tagName !== 'TEXTAREA').forEach((e) => { const h = Math.round(e.getBoundingClientRect().height); heights[h] = (heights[h] || 0) + 1; });
  const described = controls.filter((e) => e.closest('ui-field, [data-flux-field]')?.querySelector('[data-flux-description]') || e.getAttribute('aria-describedby')).length;
  const btns = q('button, a[data-flux-button], a[class*="bg-brand"], a[class*="bg-amber"], a[class*="rounded"][class*="px-"]', main);
  const primary = {};
  btns.forEach((b) => { const bg = px(b, 'backgroundColor'); if (/rgb\(12[0-9], 0, 16|rgb\(92, 0, 121|rgb\(155, 16, 200/.test(bg) || /bg-(?:brand|amber)-[45]00/.test(b.className)) { const k = `h${Math.round(b.getBoundingClientRect().height)} r${px(b, 'borderRadius')} ${px(b, 'fontSize')}/${px(b, 'fontWeight')}`; (primary[k] = primary[k] || []).push(txt(b)); } });
  const foreign = {};
  btns.forEach((b) => { const m = String(b.className).match(/(?<![-:])!?bg-(blue|indigo|purple|violet|sky|emerald|green|red|yellow)-[567]00/); if (m) (foreign[m[0]] = foreign[m[0]] || []).push(txt(b)); });
  const noName = q('button, a[href]', main).filter((b) => !txt(b) && !name(b) && !b.querySelector('img[alt]:not([alt=""])')).map((b) => b.outerHTML.slice(0, 110));
  const docOverflow = document.documentElement.scrollWidth - document.documentElement.clientWidth;
  const offenders = docOverflow > 1 || main.scrollWidth > main.clientWidth + 1 ? q('*', main).filter((e) => e.getBoundingClientRect().right > window.innerWidth + 1 && !e.closest('.overflow-x-auto,.overflow-auto,.overflow-hidden,.overflow-x-hidden')).slice(0, 3).map((e) => e.tagName.toLowerCase() + '.' + String(e.className).slice(0, 60) + ' "' + txt(e).slice(0, 30) + '"') : [];
  const small = window.innerWidth < 500 ? q('button, a[href], input[type=checkbox], select', main).filter((e) => { const r = (e.closest('label') || e).getBoundingClientRect(); return r.height < 32 && !e.closest('p'); }).map((e) => `${Math.round(e.getBoundingClientRect().height)}px "${txt(e) || name(e)}"`).slice(0, 8) : [];
  const links = [...document.querySelectorAll('a[href]')].map((a) => ({ href: a.getAttribute('href'), inNav: !!a.closest('[data-flux-sidebar], [data-flux-header]') }));
  const bodyText = main.innerText;
  const english = (bodyText.match(/\b(Save|Cancel|Delete|Edit|Search|Loading|Next|Previous|Showing|results|Whoops|Not Found|Forbidden|Dashboard|Settings|Password|The .* field)\b/g) || []).slice(0, 8);
  const missingDescription = Boolean(main.querySelector('[data-setup-hide][subtitle]')) ||
    q('[data-page-description]', main).some((el) => !txt(el)) ||
    [...main.querySelectorAll('[data-page-description]')].some((el) => !vis(el) && el.closest('[data-setup-hide]')?.getClientRects().length);
  return { missingDescription, title: document.title, h1, headings, contentLeft: Math.round(contentLeft), contentWidth: Math.round(contentWidth), mainWidth: Math.round(mr.width), tables, controls: controls.length, described, noLabel, heights, primary, foreign, noName, docOverflow, offenders, small, links, english, empty: /nenhum|nenhuma|ainda não|sem registros/i.test(bodyText), chars: bodyText.length };
};

(async () => {
  const only = process.argv[2];
  const vps = (process.argv[3] || 'desk,tab,mob').split(',');
  // CHANNEL=chrome usa o Chrome instalado quando o navegador do Playwright não foi baixado.
  const browser = await chromium.launch({ headless: true, ...(process.env.CHANNEL ? { channel: process.env.CHANNEL } : {}) });
  const out = [];
  for (const [suite, cfg] of Object.entries(SUITES)) {
    if (only ? only !== suite && only !== cfg.group : cfg.group) continue;
    const auth = await browser.newContext();
    if (cfg.email) {
      const p = await auth.newPage();
      await p.goto(BASE + '/admin/login');
      await p.fill('input[name=email]', cfg.email);
      await p.fill('input[name=password]', 'secret1234');
      await Promise.all([p.waitForURL((u) => !u.pathname.endsWith('/login'), { timeout: 20000 }), p.click('button[type=submit]')]);
    }
    const state = await auth.storageState();
    for (const vp of vps) {
      const ctx = await browser.newContext({ viewport: VIEWPORTS[vp], storageState: state, colorScheme: DARK ? 'dark' : 'light' });
      await ctx.routeWebSocket(/:(5173|5174|8080)/, () => {});
      const page = await ctx.newPage();
      let errors = [];
      page.on('pageerror', (e) => errors.push(e.message.slice(0, 160)));
      page.on('console', (m) => { if (m.type() === 'error' && !/WebSocket|mapbox|Failed to load resource/.test(m.text())) errors.push(m.text().slice(0, 160)); });
      for (const path of cfg.paths) {
        errors = [];
        const rec = { suite, vp, path };
        try {
          const res = await page.goto(BASE + path, { waitUntil: 'load', timeout: 25000 });
          await page.waitForTimeout(450);
          rec.status = res.status();
          rec.final = new URL(page.url()).pathname;
          Object.assign(rec, await page.evaluate(probe, suite));
          if (AXE && !(ROLES.includes(suite) && rec.status === 403)) {
            await page.addScriptTag({ path: AXE });
            rec.axe = await page.evaluate(async () => (await window.axe.run(document, { runOnly: ['wcag2a', 'wcag2aa'] })).violations.map((v) => ({ id: v.id, count: v.nodes.length, sample: v.nodes.slice(0, 3).map((n) => n.html.slice(0, 120).replace(/\s+/g, ' ') + (n.any[0]?.data?.contrastRatio ? ` [${n.any[0].data.contrastRatio} ${n.any[0].data.fgColor}/${n.any[0].data.bgColor}]` : '')).join(' | ') })));
          }
          const name = `${suite}_${vp}_${path.replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '')}`;
          await page.screenshot({ path: `${SHOTS}/${name}.jpg`, type: 'jpeg', quality: 55, fullPage: true });
          rec.shot = name;
        } catch (e) { rec.error = e.message.split('\n')[0]; }
        rec.errors = errors.slice(0, 4);
        out.push(rec);
      }
      await ctx.close();
    }
    await auth.close();
  }
  await browser.close();
  fs.writeFileSync(`${SC}/report${only ? '-' + only : ''}${DARK ? '-dark' : ''}.json`, JSON.stringify(out));
  const byRule = {};
  out.forEach((r) => rules(r).forEach(([rule, detail]) => (byRule[rule] = byRule[rule] || []).push(`${r.suite} ${r.vp} ${r.path} — ${detail}`)));
  for (const [rule, list] of Object.entries(byRule)) console.log(`\n## ${rule} (${list.length})\n` + list.join('\n'));
  const total = Object.values(byRule).reduce((n, l) => n + l.length, 0);
  console.log(`\n${out.length} telas, ${total} violações. Capturas em ${SHOTS}`);
  process.exitCode = total ? 1 : 0;
})();
