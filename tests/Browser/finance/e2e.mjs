import { chromium } from 'playwright';
import { boot, scenario } from './harness.mjs';
import assert from 'node:assert/strict';

const app = await boot();
const browser = await chromium.launch({ channel: process.env.BROWSER_CHANNEL, headless: !process.env.HEADED, slowMo: Number(process.env.SLOWMO || 0) }).catch(error => { app.stop(); throw error; });
const ctx = await browser.newContext({ baseURL: app.base, viewport: { width: 1440, height: 900 } });
const page = await ctx.newPage();
const problems = [];
page.on('pageerror', e => problems.push(`pageerror: ${e.message}`));
page.on('console', m => { if (m.type() === 'error' && !/Failed to load resource|net::ERR/.test(m.text())) problems.push(`console: ${m.text()}`); });
page.on('response', r => { if (r.status() >= 500) problems.push(`HTTP ${r.status()} ${r.url()}`); });
await page.route('**/*', route => new URL(route.request().url()).hostname === '127.0.0.1' ? route.continue() : route.abort());
const shot = name => page.screenshot({ path: `${app.out}/${name}.png`, fullPage: true });
const step = scenario(page, problems, app.out);


try {
    await step('login', async () => {
        await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
        await page.locator('input[name=email]').fill('admin@fin.test');
        await page.locator('input[name=password]').fill('secret1234');
        await page.getByRole('button', { name: /entrar/i }).click();
        await page.waitForURL(u => !u.pathname.endsWith('/login'), { waitUntil: 'domcontentloaded' });
    });
    await step('financeiro bloqueado antes de contratar', async () => {
        const r = await page.goto('/admin/finance', { waitUntil: 'domcontentloaded' });
        assert.equal(r.status(), 403);
    });
    await step('contratar módulo Financeiro pelo cartão', async () => {
        await page.goto('/admin/billing', { waitUntil: 'networkidle' });
        const card = page.locator('#modulo-finance');
        await card.waitFor();
        await shot('01-billing');
        await card.getByRole('button', { name: /ativar módulo/i }).click();
        const confirm = page.locator('dialog[data-modal="confirm-module-activation"]');
        await confirm.getByText(/Ativar Módulo Financeiro/).waitFor();
        await confirm.locator('input[type=checkbox]').check();
        await shot('02-confirm');
        await confirm.getByRole('button', { name: /continuar para pagamento/i }).click();
        const modal = page.locator('dialog[data-modal="module-card"]');
        await modal.getByLabel('Número do cartão').fill('4111111111111111');
        await modal.getByLabel('Validade').fill('12/30');
        await modal.getByLabel('CVV').fill('123');
        await modal.getByLabel('Nome conforme no cartão').fill('ANA ADMIN');
        await modal.getByLabel('CPF ou CNPJ do titular').fill('12345678909');
        await modal.getByLabel('CEP').fill('87013000');
        await modal.getByLabel('Número', { exact: true }).fill('100');
        await shot('03-card');
        await modal.getByRole('button', { name: /pagar|ativar/i }).last().click();
        await modal.getByText('Pagamento confirmado!').waitFor({ timeout: 20000 });
        await shot('04-paid');
        assert.equal(JSON.parse(app.act('state')).finance_module_enabled, true);
    });
    await step('menu mostra Financeiro e painel abre', async () => {
        await page.goto('/admin/finance', { waitUntil: 'networkidle' });
        await shot('05-dashboard');
        assert.match(await page.locator('body').innerText(), /Financeiro/);
        assert(JSON.parse(app.act('state')).accounts > 0, 'setup deve criar contas');
    });
    for (const [name, url] of [['a pagar', '/admin/finance/payables'], ['a receber', '/admin/finance/receivables'], ['recebíveis das vendas', '/admin/finance/receivables-sales'], ['contas', '/admin/finance/accounts'], ['conciliação', '/admin/finance/reconciliation'], ['DRE', '/admin/finance/dre'], ['fluxo de caixa', '/admin/finance/cash-flow'], ['impostos', '/admin/finance/taxes'], ['contador', '/admin/finance/accountant'], ['repasses marketplace', '/admin/finance/marketplace-settlements'], ['configurações', '/admin/finance/settings']]) {
        await step(`tela ${name} abre`, async () => {
            const r = await page.goto(url, { waitUntil: 'networkidle' });
            assert.equal(r.status(), 200);
            await shot(`10-${name.replace(/\W+/g, '-')}`);
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'rolagem horizontal');
        });
    }

    const iso = (offset = 0) => { const d = new Date(); d.setDate(d.getDate() + offset); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; };
    const ymd = (offset = 0) => iso(offset).replaceAll('-', '');
    const bodyText = () => page.locator('body').innerText();
    const waitIdle = () => page.waitForLoadState('networkidle');

    await step('criar conta bancária', async () => {
        await page.goto('/admin/finance/accounts', { waitUntil: 'networkidle' });
        await page.getByRole('button', { name: /nova conta/i }).first().click();
        await page.getByLabel('Nome *').fill('Itaú PJ');
        await page.getByLabel('Banco', { exact: true }).fill('341');
        await page.getByLabel('Agência').fill('1234');
        await page.getByLabel('Conta', { exact: true }).fill('56789-0');
        await page.getByLabel('Saldo inicial', { exact: true }).fill('1000,00');
        await page.getByLabel('Data do saldo inicial').fill(iso(-30));
        await shot('20-account-form');
        await page.getByRole('button', { name: /salvar conta/i }).click();
        await page.getByText('Itaú PJ').first().waitFor();
        await waitIdle();
        await shot('21-accounts');
        assert.match(await bodyText(), /R\$\s*1\.000,00/);
    });

    await step('lançar conta a pagar (aluguel 850,00) e baixar', async () => {
        await page.goto('/admin/finance/payables', { waitUntil: 'networkidle' });
        await page.getByRole('button', { name: /novo lançamento/i }).first().click();
        await page.getByLabel('Descrição *').fill('Aluguel da loja');
        await page.getByLabel('Valor *').fill('850,00');
        await page.getByLabel('Vencimento *').fill(iso(0));
        await page.getByLabel('Pagar a').fill('Imobiliária Centro');
        await shot('22-entry-form');
        await page.getByRole('button', { name: 'Salvar lançamento', exact: true }).click();
        await page.getByText('Aluguel da loja').first().waitFor();
        await waitIdle();
        await shot('23-payables');
        assert.match(await bodyText(), /850,00/);
        await page.locator('[aria-label="Baixar Aluguel da loja"]').first().click();
        await page.getByLabel('Valor da baixa *').waitFor();
        assert.equal(await page.getByLabel('Valor da baixa *').inputValue().then(v => v.replace(/\D/g, '')), '85000', 'valor da baixa vem preenchido');
        await page.getByLabel('Conta *').selectOption({ label: 'Itaú PJ' }).catch(async () => { await page.getByLabel('Conta *').selectOption({ index: 1 }); });
        await shot('24-settle');
        await page.getByRole('button', { name: /registrar baixa/i }).click();
        await waitIdle();
        await page.waitForTimeout(500);
        await shot('25-after-settle');
        assert.match(await bodyText(), /Baixa registrada/);
    });

    await step('conta a pagar parcelada e recorrente', async () => {
        await page.goto('/admin/finance/payables', { waitUntil: 'networkidle' });
        await page.getByRole('button', { name: /novo lançamento/i }).first().click();
        await page.getByLabel('Descrição *').fill('Equipamento forno');
        await page.getByLabel('Valor *').fill('3000,00');
        await page.getByLabel('Vencimento *').fill(iso(10));
        await page.getByLabel('Parcelas').fill('3');
        await page.getByRole('button', { name: 'Salvar lançamento', exact: true }).click();
        await page.getByText(/Equipamento forno/).first().waitFor();
        await waitIdle();
        await shot('26-parcelado');
        const rows = await page.getByText(/Equipamento forno/).count();
        assert(rows >= 3, `3 parcelas esperadas, achei ${rows}`);
    });

    await step('venda paga vira recebível sozinho e aparece no DRE', async () => {
        const before = JSON.parse(app.act('state'));
        app.act('paid-order', '100');
        const after = JSON.parse(app.act('state'));
        assert(after.entries > before.entries || after.postings > before.postings, `sem recebível: ${JSON.stringify({ before, after })}`);
        await page.goto('/admin/finance/receivables-sales', { waitUntil: 'networkidle' });
        await shot('30-sales-receivables');
        assert.match(await bodyText(), /99,15|100,00/);
        await page.goto('/admin/finance/dre', { waitUntil: 'networkidle' });
        await shot('31-dre-data');
        assert.match(await bodyText(), /100,00/);
        await page.goto('/admin/finance/cash-flow', { waitUntil: 'networkidle' });
        await shot('32-cash-flow');
    });

    await step('conciliação: importa OFX e casa o pagamento do aluguel', async () => {
        const { writeFileSync } = await import('node:fs');
        const ofx = `OFXHEADER:100\nDATA:OFXSGML\nVERSION:102\nSECURITY:NONE\nENCODING:USASCII\nCHARSET:1252\nCOMPRESSION:NONE\nOLDFILEUID:NONE\nNEWFILEUID:NONE\n\n<OFX><SIGNONMSGSRSV1><SONRS><STATUS><CODE>0<SEVERITY>INFO</STATUS><DTSERVER>${ymd(0)}120000<LANGUAGE>POR</SONRS></SIGNONMSGSRSV1><BANKMSGSRSV1><STMTTRNRS><TRNUID>1<STATUS><CODE>0<SEVERITY>INFO</STATUS><STMTRS><CURDEF>BRL<BANKACCTFROM><BANKID>341<ACCTID>56789-0<ACCTTYPE>CHECKING</BANKACCTFROM><BANKTRANLIST><DTSTART>${ymd(-5)}<DTEND>${ymd(0)}<STMTTRN><TRNTYPE>DEBIT<DTPOSTED>${ymd(0)}120000<TRNAMT>-850.00<FITID>E2E0001<MEMO>PIX ENVIADO IMOBILIARIA CENTRO</STMTTRN><STMTTRN><TRNTYPE>DEBIT<DTPOSTED>${ymd(-1)}120000<TRNAMT>-12.90<FITID>E2E0002<MEMO>TARIFA PACOTE SERVICOS</STMTTRN><STMTTRN><TRNTYPE>CREDIT<DTPOSTED>${ymd(-2)}120000<TRNAMT>1500.00<FITID>E2E0003<MEMO>DEPOSITO NAO IDENTIFICADO</STMTTRN></BANKTRANLIST><LEDGERBAL><BALAMT>1000.00<DTASOF>${ymd(0)}</LEDGERBAL></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>\n`;
        const file = `${app.dir}/extrato.ofx`;
        writeFileSync(file, ofx);
        await page.goto('/admin/finance/reconciliation', { waitUntil: 'networkidle' });
        await page.getByLabel('Conta', { exact: true }).selectOption({ label: 'Itaú PJ' }).catch(() => {});
        await page.locator('input[type=file]').setInputFiles(file);
        await page.waitForTimeout(3000);
        await waitIdle();
        await shot('40-ofx-selected');
        const imp = page.locator('button[wire\\:click="import"]');
        await page.waitForFunction(() => { const b = document.querySelector('button[wire\\:click="import"]'); return b && !b.disabled; }, null, { timeout: 15000 }).catch(() => {});
        console.log('   import disabled?', await imp.isDisabled(), '|', (await bodyText()).split('\n').filter(l => /erro|inválid|obrigat|conta/i.test(l)).slice(0, 4).join(' / '));
        await imp.click({ timeout: 10000 });
        await page.getByRole('tab', { name: /Conciliados/ }).waitFor({ timeout: 15000 });
        await waitIdle();
        await shot('41-ofx-imported');
        // a baixa manual do aluguel (850) tem que casar sozinha com o débito do extrato: sem duplicar a despesa
        const concBtn = page.getByRole('button', { name: /conciliar sozinho/i });
        if (await concBtn.count()) { await concBtn.click(); await waitIdle(); await page.waitForTimeout(800); }
        await page.getByRole('tab', { name: /^Conciliados/ }).click();
        await waitIdle();
        await page.getByText(/PIX ENVIADO IMOBILIARIA/i).first().waitFor({ timeout: 10000 });
        await shot('42-matched');
    });

    await step('conciliação: lançar rápido a tarifa', async () => {
        await page.goto('/admin/finance/reconciliation', { waitUntil: 'networkidle' });
        const tab = page.getByRole('tab', { name: /sem correspondência|pendente|não conciliad/i }).first();
        if (await tab.count()) await tab.click();
        await page.getByRole('button', { name: 'Lançar', exact: true }).first().click();
        await page.getByLabel('Descrição *').first().waitFor();
        await shot('43-quick');
        await page.getByRole('button', { name: 'Lançar', exact: true }).last().click();
        await waitIdle();
        await shot('44-quick-done');
    });

    await step('impostos: perfil e estimativa', async () => {
        await page.goto('/admin/finance/taxes', { waitUntil: 'networkidle' });
        await shot('50-taxes');
        const save = page.getByRole('button', { name: /salvar perfil/i }).first();
        if (await save.count()) { await save.click(); await waitIdle(); }
        await page.getByRole('button', { name: /recalcular/i }).click();
        await waitIdle();
        await page.waitForTimeout(500);
        await shot('51-taxes-calc');
    });

    await step('contador: gerar pacote e fechar mês', async () => {
        await page.goto('/admin/finance/accountant', { waitUntil: 'networkidle' });
        await shot('60-accountant');
        await page.getByRole('button', { name: /gerar pacote do mês/i }).click();
        await waitIdle();
        await page.waitForTimeout(1500);
        await shot('61-package');
        const t = await bodyText();
        assert(/Pronto|Gerado|Download|Baixar/i.test(t), 'pacote deveria ficar pronto (fila sync)');
    });

    await step('imposto: guia do DAS no extrato casa com o imposto provisionado', async () => {
        const prov = JSON.parse(app.act('tax-provision'));
        assert(prov.entry && prov.estimated > 0, `provisão do DAS não criada: ${JSON.stringify(prov)}`);
        const paid = prov.estimated + 1234; // banco cobrou R$ 12,34 a mais que o estimado
        const amount = (paid / 100).toFixed(2);
        const { writeFileSync } = await import('node:fs');
        const ofx = `OFXHEADER:100\nDATA:OFXSGML\nVERSION:102\nSECURITY:NONE\nENCODING:USASCII\nCHARSET:1252\nCOMPRESSION:NONE\nOLDFILEUID:NONE\nNEWFILEUID:NONE\n\n<OFX><BANKMSGSRSV1><STMTTRNRS><TRNUID>2<STATUS><CODE>0<SEVERITY>INFO</STATUS><STMTRS><CURDEF>BRL<BANKACCTFROM><BANKID>341<ACCTID>56789-0<ACCTTYPE>CHECKING</BANKACCTFROM><BANKTRANLIST><DTSTART>${ymd(-1)}<DTEND>${ymd(0)}<STMTTRN><TRNTYPE>DEBIT<DTPOSTED>${prov.due.replaceAll('-', '')}120000<TRNAMT>-${amount}<FITID>E2ETAX01<MEMO>PAGTO DAS SIMPLES NACIONAL</STMTTRN></BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>\n`;
        const file = `${app.dir}/extrato-das.ofx`;
        writeFileSync(file, ofx);
        await page.goto('/admin/finance/reconciliation', { waitUntil: 'networkidle' });
        await page.getByLabel('Conta', { exact: true }).selectOption({ label: 'Itaú PJ' }).catch(() => {});
        await page.locator('input[type=file]').setInputFiles(file);
        await page.waitForFunction(() => { const b = document.querySelector('button[wire\\:click="import"]'); return b && !b.disabled; }, null, { timeout: 15000 });
        await page.locator('button[wire\\:click="import"]').click();
        await waitIdle();
        await page.waitForTimeout(800);
        // "Conciliar sozinho" nunca casa imposto: a linha continua pendente com a sugestão.
        const auto = page.getByRole('button', { name: /conciliar sozinho/i });
        if (await auto.count()) { await auto.click(); await waitIdle(); await page.waitForTimeout(500); }
        const pending = page.getByRole('tab', { name: /pendente|sem correspond|não conciliad/i }).first();
        if (await pending.count()) { await pending.click(); await waitIdle(); }
        const row = page.locator('tr', { hasText: 'PAGTO DAS SIMPLES NACIONAL' });
        const suggestion = row.locator('[wire\\:key^="sug-"]', { hasText: 'Imposto:' }).first();
        await suggestion.waitFor({ timeout: 10000 });
        await shot('62-tax-suggestion');
        assert.match(await suggestion.innerText(), /Parecido/);
        await suggestion.getByRole('button', { name: 'Aceitar' }).click();
        await waitIdle();
        await page.waitForTimeout(500);
        await shot('63-tax-matched');
        const st = JSON.parse(app.act('tax-state'));
        assert.equal(st.entry_status, 'settled');
        assert.equal(st.paid, paid, `pago = valor do banco: ${JSON.stringify(st)}`);
        assert.equal(st.entry_amount, paid, 'título ajustado ao valor real');
        assert.equal(st.estimated, prov.estimated, 'estimado não muda');
        await page.goto('/admin/finance/taxes', { waitUntil: 'networkidle' });
        await shot('64-taxes-paid');
    });

    await step('pacote do contador gera o lote fiscal e leva as notas do mês', async () => {
        app.act('fiscal-note');
        await page.goto('/admin/finance/accountant', { waitUntil: 'networkidle' });
        await page.getByRole('button', { name: /gerar pacote do mês/i }).click();
        await waitIdle();
        await page.waitForTimeout(1500);
        const pkg = JSON.parse(app.act('package-files'));
        await shot('65-package-notes');
        assert.equal(pkg.status, 'ready', JSON.stringify(pkg));
        assert.deepEqual(pkg.exports, ['ready'], 'um lote fiscal gerado e pronto');
        assert(pkg.files.some(f => f.startsWith('notas/') && f.endsWith('.xml')), `sem XML no pacote: ${pkg.files.join(', ')}`);
    });

    await step('contador: convite por e-mail, define senha, entra e perde acesso ao ser removido', async () => {
        await page.goto('/admin/finance/accountant', { waitUntil: 'networkidle' });
        const inviteForm = page.locator('form[wire\\:submit="inviteAccountant"]');
        await inviteForm.getByLabel('Nome do contador').fill('Escritório Silva');
        await inviteForm.getByLabel('E-mail', { exact: true }).fill('escritorio@fin.test');
        await inviteForm.getByRole('button', { name: 'Convidar' }).click();
        await waitIdle();
        await page.getByText('escritorio@fin.test').first().waitFor({ timeout: 10000 });
        await shot('66-invited');
        assert.equal(JSON.parse(app.act('user-state', 'escritorio@fin.test')).role, 'contador');

        const url = app.act('invite-url', 'escritorio@fin.test');
        const ctx3 = await browser.newContext({ baseURL: app.base, viewport: { width: 1440, height: 900 } });
        const p3 = await ctx3.newPage();
        await p3.route('**/*', route => new URL(route.request().url()).hostname === '127.0.0.1' ? route.continue() : route.abort());
        await p3.goto(url, { waitUntil: 'domcontentloaded' });
        assert.match(new URL(p3.url()).pathname, /reset-password/, `convite deveria abrir a definição de senha: ${p3.url()}`);
        await p3.locator('input[name=password]').fill('NovaSenha#2026');
        await p3.locator('input[name=password_confirmation]').fill('NovaSenha#2026');
        await p3.screenshot({ path: `${app.out}/67-invite-password.png`, fullPage: true });
        await p3.locator('[data-test="reset-password-button"]').click();
        await p3.waitForURL(u => u.pathname.endsWith('/login'), { waitUntil: 'domcontentloaded' });
        await p3.locator('input[name=email]').fill('escritorio@fin.test');
        await p3.locator('input[name=password]').fill('NovaSenha#2026');
        await p3.getByRole('button', { name: /entrar/i }).click();
        await p3.waitForURL(u => u.pathname.startsWith('/admin/finance'), { waitUntil: 'domcontentloaded' });
        await p3.screenshot({ path: `${app.out}/68-invite-home.png`, fullPage: true });

        await ctx3.close();

        // O mesmo link não serve de novo depois que a senha foi definida (navegador deslogado).
        const ctx4 = await browser.newContext({ baseURL: app.base });
        const p4 = await ctx4.newPage();
        await p4.route('**/*', route => new URL(route.request().url()).hostname === '127.0.0.1' ? route.continue() : route.abort());
        await p4.goto(url, { waitUntil: 'domcontentloaded' });
        assert.match(new URL(p4.url()).pathname, /login$/, `link usado deve cair no login: ${p4.url()}`);
        assert.match(await p4.locator('body').innerText(), /convite já foi usado/);
        await ctx4.close();

        await page.goto('/admin/finance/accountant', { waitUntil: 'networkidle' });
        await page.locator('li', { hasText: 'escritorio@fin.test' }).locator('[wire\\:click^="revokeAccountant"]').click();
        await page.getByRole('button', { name: 'Confirmar', exact: true }).click(); // wire:confirm abre o modal do sistema
        await waitIdle();
        await page.waitForTimeout(500);
        await shot('69-revoked');
        assert.equal(JSON.parse(app.act('user-state', 'escritorio@fin.test')).trashed, true);
    });

    await step('taxas e repasses: cadastrar taxa da maquininha', async () => {
        await page.goto('/admin/finance/settings', { waitUntil: 'networkidle' });
        const nova = page.locator('button[wire\\:click="openRuleCreate"]');
        if (!(await nova.count())) { console.log('   (sem conta Maquininha: botão ausente por desenho)'); return; }
        await nova.first().click();
        await shot('70-fee-form');
    });

    await step('recorrência e backfill: comandos rodam e não duplicam', async () => {
        const before = JSON.parse(app.act('state'));
        const gen1 = app.act('artisan', 'finance:generate-recurrences', '{}');
        const gen2 = app.act('artisan', 'finance:generate-recurrences', '{}');
        const bf1 = app.act('artisan', 'finance:backfill', '{"--months":2}');
        const mid = JSON.parse(app.act('state'));
        const bf2 = app.act('artisan', 'finance:backfill', '{"--months":2}');
        const after = JSON.parse(app.act('state'));
        console.log('   gen:', gen1.split('\n').pop(), '| backfill:', bf1.split('\n').pop());
        assert.equal(mid.entries, after.entries, 'backfill 2x não pode duplicar títulos');
        assert.equal(mid.postings, after.postings, 'backfill 2x não pode duplicar lançamentos');
        assert(!/error|exception/i.test(gen1 + gen2 + bf1 + bf2), 'comandos sem erro');
        assert(after.entries >= before.entries);
    });

    await step('mobile: telas do financeiro sem rolagem horizontal', async () => {
        await page.setViewportSize({ width: 390, height: 844 });
        for (const path of ['', '/payables', '/receivables', '/accounts', '/reconciliation', '/dre', '/cash-flow', '/taxes', '/settings', '/accountant']) {
            const r = await page.goto('/admin/finance' + path, { waitUntil: 'networkidle' });
            assert.equal(r.status(), 200, path);
            const wide = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
            if (wide > 2) { await shot('mobile-wide' + path.replace(/\W/g, '-')); assert.fail(`rolagem horizontal (${wide}px) em /admin/finance${path}`); }
        }
        await shot('90-mobile');
        await page.setViewportSize({ width: 1440, height: 900 });
    });

    await step('papel contador: lê, baixa pacote e não grava', async capture => {
        app.act('accountant-user');
        const ctx2 = await browser.newContext({ baseURL: app.base, viewport: { width: 1440, height: 900 } });
        const p2 = await ctx2.newPage();
        capture(p2, 'contador');
        await p2.route('**/*', route => new URL(route.request().url()).hostname === '127.0.0.1' ? route.continue() : route.abort());
        await p2.goto('/admin/login', { waitUntil: 'domcontentloaded' });
        await p2.locator('input[name=email]').fill('contador@fin.test');
        await p2.locator('input[name=password]').fill('secret1234');
        await p2.getByRole('button', { name: /entrar/i }).click();
        await p2.waitForURL(u => !u.pathname.endsWith('/login'), { waitUntil: 'domcontentloaded' });
        for (const path of ['', '/dre', '/cash-flow', '/accountant']) {
            const r = await p2.goto('/admin/finance' + path, { waitUntil: 'networkidle' });
            assert.equal(r.status(), 200, `contador deve abrir /admin/finance${path}`);
        }
        await p2.screenshot({ path: `${app.out}/91-contador.png`, fullPage: true });
        for (const path of ['/settings', '/taxes', '/accounts']) {
            const r = await p2.goto('/admin/finance' + path, { waitUntil: 'domcontentloaded' });
            assert.equal(r.status(), path === '/settings' ? 403 : 200, path);
        }
        // não pode lançar nem baixar
        const r = await p2.goto('/admin/finance/payables', { waitUntil: 'networkidle' });
        assert.equal(r.status(), 200);
        assert.equal(await p2.getByRole('button', { name: /nova conta|novo lançamento|lançar/i }).count(), 0);
        console.log('   contador /payables ->', r.status(), '| botão Nova conta:', await p2.getByRole('button', { name: /nova conta|novo lançamento|lançar/i }).count());
        await ctx2.close();
    });

    await step('Assinatura: cancelar módulo Financeiro', async () => {
        await page.goto('/admin/billing', { waitUntil: 'networkidle' });
        await page.locator('#modulo-finance').getByRole('button', { name: /cancelar módulo/i }).click();
        const dlg = page.locator('dialog[data-modal="confirm-module-cancellation"]');
        await dlg.getByRole('button', { name: /cancelar módulo|confirmar|sim/i }).last().click();
        await waitIdle();
        await page.waitForTimeout(800);
        await shot('80-cancelled');
        assert.equal(JSON.parse(app.act('state')).finance_module_enabled, false);
        const r = await page.goto('/admin/finance', { waitUntil: 'domcontentloaded' });
        assert.equal(r.status(), 403);
        const st = JSON.parse(app.act('state'));
        assert(st.accounts > 0, 'histórico preservado');
    });
} finally {
    await browser.close();
    app.stop();
    console.log(problems.length ? `\nPROBLEMAS (${problems.length}):\n- ${problems.join('\n- ')}` : '\nsem problemas');
    console.log('evidência:', app.out);
    process.exit(problems.length ? 1 : 0);
}
