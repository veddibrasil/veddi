// Cobertura extra do Financeiro (telas não exercitadas por e2e.mjs): maquininha, repasse de marketplace, estorno,
// cancelamento, DRE/fluxo comparativos e exports, MEI, histórico de receita, fechar/reabrir mês, filtros e layout.
import { chromium } from 'playwright';
import { boot, scenario } from './harness.mjs';
import assert from 'node:assert/strict';
import { writeFileSync } from 'node:fs';
import { join } from 'node:path';

const app = await boot();
const browser = await chromium.launch({ channel: process.env.BROWSER_CHANNEL, headless: !process.env.HEADED, slowMo: Number(process.env.SLOWMO || 0) }).catch(error => { app.stop(); throw error; });
const ctx = await browser.newContext({ baseURL: app.base, viewport: { width: 1440, height: 900 }, locale: 'pt-BR', acceptDownloads: true });
const page = await ctx.newPage();
const problems = [];
page.on('pageerror', e => problems.push(`pageerror: ${e.message}`));
page.on('console', m => { if (m.type() === 'error' && !/Failed to load resource|net::ERR/.test(m.text())) problems.push(`console: ${m.text()}`); });
page.on('response', r => { if (r.status() >= 500) problems.push(`HTTP ${r.status()} ${r.url()}`); });
page.on('dialog', d => d.accept());
await page.route('**/*', route => new URL(route.request().url()).hostname === '127.0.0.1' ? route.continue() : route.abort());
const shot = name => page.screenshot({ path: `${app.out}/x-${name}.png`, fullPage: true });
const step = scenario(page, problems, app.out);

const iso = (o = 0) => { const d = new Date(); d.setDate(d.getDate() + o); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; };
const body = () => page.locator('body').innerText();
const idle = () => page.waitForLoadState('networkidle');
const go = async path => { const r = await page.goto('/admin/finance' + path, { waitUntil: 'networkidle' }); assert.equal(r.status(), 200, path); return r; };
const confirmModal = async () => { await page.waitForTimeout(1000); const b = page.getByRole('button', { name: 'Confirmar', exact: true }).last(); try { await b.waitFor({ timeout: 3000 }); await b.click(); } catch {} await idle(); await page.waitForTimeout(700); };
const noHScroll = async label => assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `rolagem horizontal em ${label}`);

try {
    await step('login e ativação do módulo', async () => {
        app.act('enable-finance');
        await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
        await page.locator('input[name=email]').fill('admin@fin.test');
        await page.locator('input[name=password]').fill('secret1234');
        await page.getByRole('button', { name: /entrar/i }).click();
        await page.waitForURL(u => !u.pathname.endsWith('/login'), { waitUntil: 'domcontentloaded' });
    });

    await step('conta tipo Maquininha + taxa por bandeira/parcelas', async () => {
        await go('/accounts');
        await page.getByRole('button', { name: /nova conta/i }).first().click();
        await page.getByLabel('Nome *').fill('Stone Matriz');
        await page.getByLabel('Tipo').selectOption('acquirer');
        await page.getByRole('button', { name: /salvar conta/i }).click();
        await page.getByText('Stone Matriz').first().waitFor();
        await idle();
        await go('/settings');
        await page.getByRole('button', { name: /nova taxa/i }).first().click();
        await page.getByLabel('Forma *').selectOption({ index: 1 }).catch(() => {});
        await page.getByLabel('Taxa (%) *').fill('3,5');
        await page.getByLabel('Recebe em (dias)').fill('30');
        await shot('01-fee-form');
        await page.getByRole('button', { name: /^salvar/i }).last().click();
        await idle();
        await page.waitForTimeout(400);
        await page.getByText('3,5%', { exact: true }).first().waitFor();
        await shot('02-fee-saved');
        assert.match(await body(), /3,5%/);
        // editar e remover
        await page.locator('[aria-label="Editar taxa"]').first().click();
        await page.getByLabel('Taxa (%) *').fill('4');
        await page.getByRole('button', { name: /^salvar/i }).last().click();
        await idle(); await page.waitForTimeout(400);
        assert.match(await body(), /4%/);
        await noHScroll('settings');
    });

    await step('marketplace: comissão prevista salva e persiste', async () => {
        await go('/settings');
        const field = page.locator('input[wire\\:model="marketplaces.ifood.commission_pct"]');
        await field.fill('12');
        await page.getByRole('button', { name: 'Salvar termos', exact: true }).click();
        await idle(); await page.waitForTimeout(400);
        await page.reload({ waitUntil: 'networkidle' });
        assert.equal((await page.locator('input[wire\\:model="marketplaces.ifood.commission_pct"]').inputValue()).replace(',', '.'), '12');
        await shot('03-marketplace-settings');
    });

    await step('repasse iFood: importa CSV, ajusta comissão e é idempotente', async () => {
        app.act('ifood-order', 'IF-100');
        app.act('ifood-order', 'IF-200');
        const csv = join(app.dir, 'repasse.csv');
        // IF-100 bate (12%), IF-200 cobrou 15%, IF-999 não existe
        writeFileSync(csv, 'Pedido;Comissão;Bruto;Líquido\nIF-100;12,00;100,00;88,00\nIF-200;15,00;100,00;85,00\nIF-999;10,00;100,00;90,00\n');
        await go('/marketplace-settlements');
        await page.locator('input[type=file]').setInputFiles(csv);
        await page.waitForTimeout(800);
        await page.getByRole('button', { name: /ler arquivo/i }).click();
        await idle();
        await shot('04-settle-map');
        await page.getByText(/Qual coluna é cada informação/).waitFor({ timeout: 10000 });
        {
            const pick = async (label, name) => page.getByLabel(label, { exact: false }).first().selectOption({ label: name });
            await pick('Número do pedido', '1 · Pedido');
            await pick('Comissão cobrada', '2 · Comissão');
            await pick('Valor bruto', '3 · Bruto');
            await pick('Valor líquido', '4 · Líquido');
            await page.getByRole('button', { name: /conciliar repasse/i }).click();
            await idle(); await page.waitForTimeout(600);
        }
        await page.getByText(/1 bateram/).first().waitFor();
        await shot('05-settle-result');
        const t = await body();
        console.log('   resultado:', (t.match(/\d+ bateram[^.]*\./) || ['(sem linha de resultado)'])[0]);
        assert.match(t, /1 bateram/); assert.match(t, /1 ajustados/); assert.match(t, /1 sem pedido/);
        // segunda importação não duplica
        await page.locator('input[type=file]').setInputFiles(csv);
        await page.waitForTimeout(800);
        await page.getByRole('button', { name: /ler arquivo/i }).click();
        await page.getByText(/Qual coluna é cada informação/).waitFor({ timeout: 10000 });
        for (const [l, n] of [['Número do pedido', '1 · Pedido'], ['Comissão cobrada', '2 · Comissão']]) await page.getByLabel(l, { exact: false }).first().selectOption({ label: n });
        await page.getByRole('button', { name: /conciliar repasse/i }).click(); await idle(); await page.waitForTimeout(800);
        await page.getByText(/3 já conciliados/).first().waitFor();
        assert.match(await body(), /3 já conciliados/);
        await noHScroll('marketplace-settlements');
    });

    await step('estorno de baixa, editar e cancelar lançamento', async () => {
        await go('/accounts');
        await page.getByRole('button', { name: /nova conta/i }).first().click();
        await page.getByLabel('Nome *').fill('Banco X');
        await page.getByLabel('Saldo inicial', { exact: true }).fill('500,00');
        await page.getByLabel('Data do saldo inicial').fill(iso(-30));
        await page.getByRole('button', { name: /salvar conta/i }).click();
        await page.getByText('Banco X').first().waitFor(); await idle();
        await go('/payables');
        await page.getByRole('button', { name: /novo lançamento/i }).first().click();
        await page.getByLabel('Descrição *').fill('Conta de luz');
        await page.getByLabel('Valor *').fill('120,00');
        await page.getByLabel('Vencimento *').fill(iso(2));
        await page.getByRole('button', { name: 'Salvar lançamento', exact: true }).click();
        await page.getByText('Conta de luz').first().waitFor(); await idle();
        // baixa parcial com juros
        await page.locator('[aria-label="Baixar Conta de luz"]').first().click();
        await page.getByLabel('Valor da baixa *').fill('70,00');
        await page.getByLabel('Juros').fill('2,00');
        await page.getByLabel('Conta *').selectOption({ label: 'Banco X' });
        await shot('06-settle-partial');
        await page.getByRole('button', { name: /registrar baixa/i }).click();
        await idle(); await page.waitForTimeout(500);
        await page.getByText(/Baixa registrada/).first().waitFor();
        await shot('07-after-partial');
        assert.equal(await page.locator('[aria-label="Mais ações de Conta de luz"]').count(), 0, 'título parcial não deve ter menu ⋯ vazio');
        // ver baixas e estornar
        await page.locator('[aria-label="Baixar Conta de luz"]').first().click();
        await page.getByText('Baixas registradas').waitFor();
        await shot('08a-settlements-list');
        await page.getByRole('button', { name: /^estornar baixa de /i }).first().click();
        await confirmModal();
        await shot('08-reversed');
        assert.match(await body(), /estorn/i);
        // cancelar
        await page.keyboard.press('Escape');
        await go('/payables');
        await page.locator('[aria-label="Mais ações de Conta de luz"]').first().click();
        await shot('08b-row-menu');
        await page.getByText('Cancelar lançamento', { exact: true }).first().click();
        await confirmModal();
        await page.getByLabel('Situação').selectOption({ index: 0 }).catch(() => {});
        await shot('09-cancel');
        await noHScroll('payables');
    });

    await step('filtros de contas a pagar/receber', async () => {
        await go('/payables');
        await page.getByLabel('Buscar', { exact: true }).fill('luz');
        await page.waitForTimeout(700); await idle();
        const t = await body();
        assert.match(t, /luz/i); assert.doesNotMatch(t, /Equipamento forno/);
        await page.getByRole('button', { name: /limpar filtros/i }).click();
        await idle();
        await go('/receivables');
        await shot('10-receivables-empty');
        await page.getByRole('button', { name: /novo lançamento/i }).first().click();
        await page.getByLabel('Descrição *').fill('Evento corporativo');
        await page.getByLabel('Valor *').fill('1.500,00');
        await page.getByLabel('Vencimento *').fill(iso(5));
        await page.getByLabel('Receber de').fill('Empresa Cliente');
        await page.getByRole('button', { name: 'Salvar lançamento', exact: true }).click();
        await page.getByText('Evento corporativo').first().waitFor(); await idle();
        await shot('11-receivable-created');
        await page.locator('[aria-label="Baixar Evento corporativo"]').first().click();
        await page.getByLabel('Conta *').selectOption({ label: 'Banco X' });
        await page.getByRole('button', { name: /registrar baixa/i }).click();
        await idle(); await page.waitForTimeout(500);
        await page.getByText(/Baixa registrada/).first().waitFor();
    });

    await step('recorrência pela tela e encerramento', async () => {
        await go('/payables');
        await page.getByRole('button', { name: /novo lançamento/i }).first().click();
        await page.getByLabel('Descrição *').fill('Internet mensal');
        await page.getByLabel('Valor *').fill('199,90');
        await page.getByLabel('Vencimento *').fill(iso(0));
        await page.getByLabel('Repetir').selectOption({ index: 1 });
        await shot('12-recurrence-form');
        await page.getByRole('button', { name: 'Salvar lançamento', exact: true }).click();
        await page.getByText('Internet mensal').first().waitFor(); await idle();
        const state = JSON.parse(app.act('recurrences'));
        assert(state.with_recurrence >= 1, 'título recorrente criado');
    });

    await step('DRE: comparação, filtros de período e exports', async () => {
        await go('/dre');
        await page.getByRole('button', { name: 'Mês passado' }).click(); await idle();
        await page.getByRole('button', { name: 'Ano', exact: true }).click(); await idle();
        await page.getByRole('button', { name: 'Este mês' }).click(); await idle();
        await page.getByLabel('Comparar com').selectOption({ index: 1 }); await idle(); await page.waitForTimeout(500);
        await shot('13-dre-compare');
        await page.getByLabel('Base').selectOption({ index: 1 }); await idle(); await page.waitForTimeout(500);
        await shot('14-dre-cash');
        const [csv] = await Promise.all([page.waitForEvent('download', { timeout: 20000 }), page.getByRole('button', { name: /exportar csv/i }).click()]);
        assert.match(csv.suggestedFilename(), /\.csv$/i);
        const [pdf] = await Promise.all([page.waitForEvent('download', { timeout: 30000 }), page.getByRole('button', { name: /^pdf$/i }).click()]);
        assert.match(pdf.suggestedFilename(), /\.pdf$/i);
        await noHScroll('dre');
    });

    await step('Fluxo de caixa: agrupar por semana/mês, conta e CSV', async () => {
        await go('/cash-flow');
        await page.getByLabel('Agrupar por').selectOption({ index: 1 }); await idle(); await page.waitForTimeout(500);
        await shot('15-cashflow-week');
        await page.getByLabel('Agrupar por').selectOption({ index: 2 }); await idle(); await page.waitForTimeout(500);
        await shot('16-cashflow-month');
        await page.getByLabel('Agrupar por').selectOption({ index: 0 }); await idle(); await page.waitForTimeout(500);
        assert.doesNotMatch(await body(), /\((Mon|Tue|Wed|Thu|Fri|Sat|Sun)\)/, 'dia da semana em inglês');
        const [csv] = await Promise.all([page.waitForEvent('download', { timeout: 20000 }), page.getByRole('button', { name: /exportar csv/i }).click()]);
        assert.match(csv.suggestedFilename(), /\.csv$/i);
        await noHScroll('cash-flow');
    });

    await step('Recebíveis das vendas: filtros', async () => {
        app.act('paid-order', '80');
        await go('/receivables-sales');
        const sel = page.getByLabel('Situação');
        for (const i of [0, 1, 2]) { await sel.selectOption({ index: i }).catch(() => {}); await idle(); await page.waitForTimeout(300); }
        await shot('17-receivables-sales');
        await noHScroll('receivables-sales');
    });

    await step('Impostos: MEI, Presumido e histórico de receita', async () => {
        await go('/taxes');
        const regime = page.getByLabel('Regime').first();
        const opts = await regime.locator('option').allTextContents();
        console.log('   regimes:', opts.join(' | '));
        for (const o of opts) {
            await regime.selectOption({ label: o }); await page.waitForTimeout(300);
            await page.getByRole('button', { name: /salvar perfil/i }).first().click(); await idle(); await page.waitForTimeout(400);
            await page.getByRole('button', { name: /recalcular/i }).click(); await idle(); await page.waitForTimeout(800);
            await shot(`18-tax-${o.replace(/\W+/g, '-')}`);
            assert.doesNotMatch(await body(), /Server Error|Exception/);
        }
        await regime.selectOption({ index: 0 });
        await page.getByRole('button', { name: /salvar perfil/i }).first().click(); await idle();
        // histórico manual
        await page.getByLabel('Perfil').first().selectOption({ index: 1 });
        await page.getByLabel('Mês', { exact: true }).first().fill(new Date(Date.now() - 40 * 864e5).toISOString().slice(0, 7));
        await page.getByLabel('Receita bruta (R$)').fill('12.345,67');
        await page.getByRole('button', { name: /^registrar$/i }).click(); await idle(); await page.waitForTimeout(500);
        assert.match(await body(), /12\.345,67/);
        // CSV
        const csv = join(app.dir, 'hist.csv');
        writeFileSync(csv, 'mes;receita\n01/2026;10000,00\n02/2026;11000,50\nxx;abc\n');
        await page.getByLabel('Perfil').nth(1).selectOption({ index: 1 });
        await page.locator('input[type=file]').setInputFiles(csv); await page.waitForTimeout(600);
        await page.getByRole('button', { name: /^importar$/i }).click(); await idle(); await page.waitForTimeout(600);
        await shot('19-history-csv');
        assert.match(await body(), /11\.000,50/);
        // opções
        await page.getByLabel(/Provisionar o imposto/).check();
        await page.getByRole('button', { name: /salvar opções/i }).click(); await idle(); await page.waitForTimeout(400);
        await noHScroll('taxes');
    });

    await step('Contador: fechar mês com pendência, bloquear lançamento, reabrir', async () => {
        await go('/accountant');
        const last = new Date(); last.setDate(10); last.setMonth(last.getMonth() - 1);
        await page.getByLabel('Mês', { exact: true }).fill(last.toISOString().slice(0, 7)); await idle(); await page.waitForTimeout(500);
        const accept = page.getByLabel(/Fechar mesmo com as pendências/);
        if (await accept.count()) await accept.check();
        await page.getByRole('button', { name: /fechar mês e gerar pacote/i }).click(); await confirmModal();
        await page.getByText('Mês fechado', { exact: true }).waitFor();
        await shot('20-month-closed');
        assert.match(await body(), /Mês fechado|fechado/i);
        // lançamento no mês fechado deve ser recusado
        await go('/payables');
        await page.getByRole('button', { name: /novo lançamento/i }).first().click();
        await page.getByLabel('Descrição *').fill('Lançamento em mês fechado');
        await page.getByLabel('Valor *').fill('10,00');
        const d = last;
        await page.getByLabel('Vencimento *').fill(d.toISOString().slice(0, 10));
        await page.getByLabel('Competência').fill(d.toISOString().slice(0, 10)).catch(() => {});
        await page.getByRole('button', { name: 'Salvar lançamento', exact: true }).click(); await idle(); await page.waitForTimeout(600);
        await page.getByText(/está fechado/i).first().waitFor();
        await shot('21-closed-month-block');
        await page.keyboard.press('Escape');
        // reabrir
        await go('/accountant');
        await page.getByLabel('Mês', { exact: true }).fill(last.toISOString().slice(0, 7)); await idle(); await page.waitForTimeout(500);
        await page.getByLabel('Motivo da reabertura').fill('Ajuste de teste');
        await page.getByRole('button', { name: /reabrir mês/i }).click(); await confirmModal(); await page.waitForTimeout(800);
        await page.getByText('Mês aberto', { exact: true }).waitFor();
        await shot('22-month-reopened');
        assert.match(await body(), /Mês aberto|aberto/i);
    });

    await step('de-para contábil salva e persiste', async () => {
        await go('/accountant');
        const first = page.locator('input[wire\\:model^="categoryCodes."]').first();
        await first.fill('3.1.01');
        await page.getByRole('button', { name: /salvar de-para/i }).click(); await idle(); await page.waitForTimeout(500);
        await page.reload({ waitUntil: 'networkidle' });
        assert.equal(await page.locator('input[wire\\:model^="categoryCodes."]').first().inputValue(), '3.1.01');
    });

    await step('Painel: cartões e atalhos; todas as telas em 768px e 390px sem rolagem horizontal', async () => {
        for (const vp of [{ width: 768, height: 900 }, { width: 390, height: 844 }]) {
            await page.setViewportSize(vp);
            for (const p of ['', '/payables', '/receivables', '/receivables-sales', '/accounts', '/reconciliation', '/marketplace-settlements', '/dre', '/cash-flow', '/channel-results', '/taxes', '/accountant', '/settings']) {
                await go(p);
                const wide = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
                if (wide > 2) { await shot(`wide-${vp.width}${p.replace(/\W/g, '-')}`); assert.fail(`rolagem horizontal ${wide}px em ${p || '/'} @${vp.width}`); }
            }
        }
        await page.setViewportSize({ width: 1440, height: 900 });
    });
} finally {
    await browser.close();
    app.stop();
}
console.log(problems.length ? `\nPROBLEMAS (${problems.length}):\n- ${problems.join('\n- ')}` : '\nsem problemas');
console.log('evidência:', app.out);
process.exit(problems.length ? 1 : 0);
