import assert from 'node:assert/strict';
import { chromium } from 'playwright';
import { boot, scenario } from './harness.mjs';

const app = await boot();
let browser;
try {
    app.act('enable-finance');
    const { branch, other } = JSON.parse(app.act('ux'));
    browser = await chromium.launch({ channel: process.env.BROWSER_CHANNEL, headless: !process.env.HEADED });
    for (const profile of ['admin', 'gerente']) {
        const page = await browser.newPage({ baseURL: app.base, viewport: { width: 640, height: 480 } });
        page.setDefaultTimeout(10000);
        const problems = [];
        const step = scenario(page, problems, app.out, profile);
        await page.route('**/*', route => new URL(route.request().url()).origin === app.base ? route.continue() : route.abort());
        const go = async (path, status = 200) => {
            const response = await page.goto('/admin/finance' + path, { waitUntil: 'networkidle' });
            assert.equal(response.status(), status);
        };
        await step('login', async () => {
            await page.goto('/admin/login');
            await page.locator('input[name=email]').fill(profile + '@fin.test');
            await page.locator('input[name=password]').fill('secret1234');
            await page.getByRole('button', { name: /entrar/i }).click();
            await page.waitForURL(url => !url.pathname.endsWith('/login'));
        });
        await step('painel e lista com baixa parcial e limite de sete dias', async () => {
            await go('');
            const card = page.getByRole('link', { name: /A pagar em 7 dias/i });
            const expected = profile === 'admin' ? '179,85' : '79,85';
            assert((await card.innerText()).includes(expected));
            await card.click();
            await page.getByText('Parcial Matriz', { exact: true }).first().waitFor();
            assert((await page.getByText('Em aberto no filtro').innerText()).includes(expected));
            assert.equal((await page.locator('body').innerText()).includes('Privado Norte'), profile === 'admin');
        });
        if (profile === 'gerente') {
            await step('isolamento da filial', async () => {
                await go('/payables?filial=' + other);
                assert(!(await page.locator('body').innerText()).includes('Privado Norte'));
                await go('/marketplace-settlements', 403);
                await go('/settings', 403);
            });
        } else {
            await step('prévia e reimportação de extrato CSV', async () => {
                const file = { name: 'pix.csv', mimeType: 'text/csv', buffer: Buffer.from('Data;Histórico;Valor\n01/12/2026;Pix Loja;42,17\n31/02/2026;Data incorreta;8,00') };
                for (const expected of ['1 lançamentos novos', 'Este arquivo já foi importado']) {
                    await go('/reconciliation');
                    await page.getByLabel('Conta', { exact: true }).first().selectOption({ label: 'Banco Matriz' });
                    await page.waitForLoadState('networkidle');
                    await page.locator('input[type=file]').setInputFiles(file);
                    await page.getByRole('button', { name: 'Importar extrato' }).click();
                    await page.getByText(/Pix Loja.*42,17/).first().waitFor();
                    await page.getByText(/Linha inválida/).waitFor();
                    await page.getByRole('button', { name: 'Confirmar importação' }).click();
                    await page.getByText(expected).first().waitFor();
                }
            });
            await step('histórico conciliado e retorno do foco', async () => {
                await go('/payables?status=settled');
                const button = page.getByRole('row').filter({ hasText: 'Luz conciliada' }).getByRole('button');
                await button.focus();
                await page.keyboard.press('Enter');
                await page.getByText(/Conciliada · desfaça/).waitFor();
                await page.keyboard.press('Escape');
                await page.locator('dialog[open]').waitFor({ state: 'hidden' });
                assert(await button.evaluate(el => el === document.activeElement));
            });
            await step('lista longa com largura equivalente a zoom de 200%', async () => {
                await go('/payables');
                await page.getByText(/Fornecedor 1 /).first().waitFor();
                assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
            });
            await step('menu móvel, teclado, voltar e aviso de período', async () => {
                await page.setViewportSize({ width: 320, height: 640 });
                const query = '?de=2026-01-01&ate=2026-01-31&filial=' + branch;
                await go('/dre' + query);
                const nav = page.getByRole('navigation', { name: 'Navegação do financeiro' });
                await nav.locator('summary').focus();
                await page.keyboard.press('Enter');
                await page.keyboard.press('Tab');
                assert(await nav.locator('a').first().evaluate(el => el === document.activeElement));
                assert.equal(await nav.locator('[aria-current=page]').count(), 1);
                await nav.getByRole('link', { name: 'Fluxo de caixa' }).focus();
                await page.keyboard.press('Enter');
                await page.waitForURL('**/cash-flow?*');
                assert.deepEqual(Object.fromEntries(new URL(page.url()).searchParams), Object.fromEntries(new URLSearchParams(query)));
                await page.goBack();
                await page.waitForURL('**/dre?*');
                assert.equal(await page.getByLabel('Filial', { exact: true }).inputValue(), String(branch));
                await page.getByLabel('Até', { exact: true }).fill('2025-12-01');
                await page.getByRole('alert').filter({ hasText: 'A data final' }).waitFor();
            });
        }
        if (problems.length) process.exitCode = 1;
        await page.close();
    }
} finally {
    await browser?.close();
    app.stop();
}
