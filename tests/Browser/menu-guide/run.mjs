import { chromium, expect } from '@playwright/test';
import { spawn, execFileSync } from 'node:child_process';
import { createServer } from 'node:net';
import { mkdirSync, createWriteStream } from 'node:fs';
import { join } from 'node:path';
import { testCatalogFlow } from './catalog-flow.mjs';
import { isolatedEnvironment, artisan, root } from '../../Support/isolated.mjs';

// Banco, credenciais e storage descartáveis. Nenhuma gravação usa o ambiente da loja.
const probe = createServer();
await new Promise(resolve => probe.listen(0, '127.0.0.1', resolve));
const port = probe.address().port;
await new Promise(resolve => probe.close(resolve));
const isolated = isolatedEnvironment({ APP_URL: `http://127.0.0.1:${port}` });
const out = join(root, 'test-results/menu-guide');
mkdirSync(out, { recursive: true });
artisan(isolated, 'migrate', '--force');
execFileSync('php', ['tests/Browser/menu-guide/seed.php'], { cwd: root, env: isolated.env, stdio: 'inherit' });
const server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', 'public', 'tests/Browser/layout/router.php'], {
    cwd: root, env: isolated.env, stdio: ['ignore', 'pipe', 'pipe'], detached: true,
});
const log = createWriteStream(join(out, 'server.log'));
server.stdout.pipe(log);
server.stderr.pipe(log);
let browser;
let page;
try {
    let ready = false;
    for (let i = 0; i < 100; i++) {
        try {
            if ((await fetch(`${isolated.values.APP_URL}/health`)).status < 500) { ready = true; break; }
        } catch {}
        await new Promise(resolve => setTimeout(resolve, 150));
    }
    if (!ready) throw new Error('Servidor isolado não iniciou.');
    browser = await chromium.launch({ headless: !process.env.HEADED });
    page = await browser.newPage({ baseURL: isolated.values.APP_URL, viewport: { width: 1440, height: 1000 } });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('response', response => { if (response.status() >= 500) errors.push(`HTTP ${response.status()} ${response.url()}`); });
    await page.route('**/*', route => new URL(route.request().url()).hostname === '127.0.0.1' ? route.continue() : route.abort());
    await page.goto('/admin/login');
    await page.locator('input[name=email]').fill('admin@menu.test');
    await page.locator('input[name=password]').fill('secret1234');
    await page.getByRole('button', { name: /entrar/i }).click();
    await page.waitForURL(url => !url.pathname.endsWith('/login'));

    await page.goto('/admin/categories');
    let guide = page.locator('[data-menu-guide]');
    await expect(guide).not.toHaveAttribute('open');
    await guide.locator(':scope > summary').focus();
    await page.keyboard.press('Enter');
    await expect(guide).toHaveAttribute('open', '');
    await expect(guide.getByRole('heading', { name: 'Organize as categorias' })).toBeVisible();
    await guide.getByText('O que cada campo faz neste passo', { exact: true }).first().click();
    await expect(guide.getByText('É o título que o cliente vê. Exemplo: Lanches.')).toBeVisible();
    const categoryFields = page.locator('#menu-category-form');
    const categoryTops = await Promise.all(['Nome', 'Ordem', 'Estação'].map(async name =>
        (await categoryFields.getByLabel(name, { exact: true }).boundingBox()).y));
    expect(Math.max(...categoryTops) - Math.min(...categoryTops)).toBeLessThanOrEqual(1);
    await page.screenshot({ path: join(out, 'categories-1440.png'), fullPage: true });
    await categoryFields.getByLabel('Nome', { exact: true }).fill('Lanches');
    await page.getByRole('button', { name: 'Adicionar', exact: true }).click();
    await expect(page.getByText('Categoria criada.', { exact: true })).toBeVisible();
    console.log('PASS categoria com guia e teclado');

    await page.goto('/admin/products/create');
    guide = page.locator('[data-menu-guide]');
    await expect(guide).toHaveAttribute('open', '');
    await expect(guide.getByRole('heading', { name: 'Cadastre o primeiro produto' })).toBeVisible();
    await page.getByLabel('Nome do produto', { exact: true }).fill('X-salada');
    await page.getByLabel('Preço base (R$)', { exact: true }).fill('20.00');
    await page.getByLabel('Categoria', { exact: true }).selectOption({ label: 'Lanches' });
    await guide.getByRole('button', { name: 'Próximo passo', exact: true }).click();
    await expect(guide.getByRole('heading', { name: 'Adicione opções, se precisar' })).toBeFocused();
    await guide.getByRole('link', { name: 'Configurar opções', exact: true }).click();
    await expect(page.locator('#menu-product-options')).toBeInViewport();
    await expect(page.getByLabel('Preço base (R$)', { exact: true })).toHaveValue('20.00');
    await page.getByLabel('Preço definido pelas variações', { exact: true }).check();
    await expect(page.getByText('Como funciona o modo variações', { exact: true })).toBeVisible();
    await expect(guide.getByRole('heading', { name: 'Adicione opções, se precisar' })).toBeVisible();
    await page.getByLabel('Preço definido pelas variações', { exact: true }).uncheck();
    await expect(page.getByLabel('Nome do produto', { exact: true })).toHaveValue('X-salada');
    await expect(page.getByLabel('Preço base (R$)', { exact: true })).toHaveValue('0');
    await page.getByLabel('Preço base (R$)', { exact: true }).fill('20.00');
    console.log('PASS navegação do guia preserva formulário e estado após Livewire');

    for (const width of [375, 768, 1440]) {
        await page.setViewportSize({ width, height: 1000 });
        const stepBoxes = await guide.locator('nav button').evaluateAll(buttons => buttons.map(button => {
            const { top, height } = button.getBoundingClientRect();
            return { top, height };
        }));
        expect(Math.max(...stepBoxes.map(box => box.top)) - Math.min(...stepBoxes.map(box => box.top))).toBeLessThanOrEqual(1);
        expect(new Set(stepBoxes.map(box => box.height)).size).toBe(1);
        expect(stepBoxes[0].height).toBeGreaterThanOrEqual(44);
        if (width >= 640) {
            const nameBox = await page.getByLabel('Nome do produto', { exact: true }).boundingBox();
            const priceBox = await page.getByLabel('Preço base (R$)', { exact: true }).boundingBox();
            expect(Math.abs(nameBox.y - priceBox.y)).toBeLessThanOrEqual(1);
        }
        for (let step = 1; step <= 5; step++) {
            await guide.getByRole('button', { name: new RegExp(`^${step}\\.`) }).click();
            await expect(guide.locator('[aria-current="step"]')).toHaveCount(1);
            const panel = guide.locator(`section[aria-labelledby="menu-lesson-form-${step}"]`);
            await expect(panel).toBeVisible();
            if (step === 2) await guide.screenshot({ path: join(out, `guide-compact-${width}.png`) });
            await panel.locator('summary').click();
            await expect(panel.locator('dl')).toBeVisible();
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
            if (step === 3) await page.screenshot({ path: join(out, `guide-${width}.png`), fullPage: true });
            await panel.locator('summary').click();
        }
    }
    console.log('PASS alinhamento dos campos, alturas dos passos e cinco etapas em 375, 768 e 1440 px');

    await guide.getByRole('button', { name: /^1\./ }).click();
    await expect(guide.getByRole('button', { name: 'Passo anterior', exact: true })).toBeDisabled();
    await guide.getByRole('button', { name: /^5\./ }).click();
    await expect(guide.getByRole('button', { name: 'Próximo passo', exact: true })).toBeDisabled();
    await guide.getByRole('link', { name: 'Ir para salvar produto', exact: true }).click();
    await expect(page.locator('#menu-product-save')).toBeInViewport();
    await page.getByRole('button', { name: 'Criar produto', exact: true }).click();
    await page.waitForURL('**/admin/products');
    await expect(page.getByText('X-salada', { exact: true })).toBeVisible();
    guide = page.locator('[data-menu-guide]');
    await guide.locator(':scope > summary').click();
    await expect(guide.getByRole('link', { name: 'Cadastrar produto', exact: true })).toBeVisible();
    await testCatalogFlow({ browser, admin: page, baseURL: isolated.values.APP_URL, out, errors });
    expect(errors).toEqual([]);
    console.log('PASS produto salvo, guia reabrível e nenhum erro JavaScript/HTTP 500');
    console.log(`Evidências: ${out}`);
} catch (error) {
    await page?.screenshot({ path: join(out, 'failure.png'), fullPage: true });
    console.log('GUIDE', await page?.locator('[data-menu-guide]').evaluate(el => ({ open: el.open, current: el.querySelector('[aria-current]')?.textContent })));
    throw error;
} finally {
    await browser?.close();
    try { process.kill(-server.pid, 'SIGTERM'); } catch {}
    log.end();
}
