import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';

const snapshot = () => JSON.parse(execFileSync('php', ['tests/Browser/pdv/state.php'], {
    encoding: 'utf8', timeout: 15_000,
}));
const action = (page, name) => page.locator(`button[wire\\:click="${name}"]:visible`).first();
async function pressAndUpdate(page, key) {
    const update = page.waitForResponse(response => new URL(response.url()).pathname.endsWith('/update') && response.request().method() === 'POST', { timeout: 15_000 });
    await page.keyboard.press(key);
    const response = await update;
    expect(response.status()).toBe(200);
    await response.finished();
}

async function callback(page, type = 'pagamento.aprovado') {
    const pending = snapshot().payments.filter(payment => payment.status === 'pending').at(-1);
    expect(pending, 'A terminal payment must exist before its callback').toBeTruthy();
    const id = randomUUID();
    const data = { id, tipo: type, dados: {
        referencia: pending.terminal_charge_id, documentoCliente: '12345678000199',
        valorCentavos: Math.round(Number(pending.amount) * 100),
        formaPagamento: { pix: 'pix', debit: 'debito', credit: 'credito' }[pending.card_type],
        resultadoSmartPOS: { mensagemOperador: type === 'pagamento.aprovado' ? 'APROVADA' : 'CARTAO RECUSADO' },
    } };
    const options = { headers: { Authorization: 'Bearer isolated-webhook', 'X-ConnectTEF-Event-Id': id }, data };
    expect((await page.request.post('/webhooks/connecttef', options)).ok()).toBeTruthy();
    // A provider retry must not apply the payment twice.
    expect((await page.request.post('/webhooks/connecttef', options)).ok()).toBeTruthy();
    await expect.poll(() => snapshot().payments.find(payment => payment.id === pending.id).status)
        .toBe(type === 'pagamento.aprovado' ? 'paid' : 'failed');
}

test('PDV: responsive routes, split payment, reload, refusal, retry and duplicate callbacks', async ({ page }) => {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    // Remote fonts and analytics must not make an isolated regression depend on internet access.
    await page.route('**/*', route => new URL(route.request().url()).hostname === '127.0.0.1' ? route.continue() : route.abort());
    await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
    await page.locator('input[name=email]').fill('caixa-browser@example.test');
    await page.locator('input[name=password]').fill('browser-test-123');
    await page.getByRole('button', { name: /entrar/i }).click();
    await page.waitForURL(url => !url.pathname.endsWith('/login'), { waitUntil: 'domcontentloaded' });

    for (const width of [1440, 1024, 390]) {
        await page.setViewportSize({ width, height: 900 });
        for (const route of ['/admin/pdv', '/admin/pdv/comandas', '/admin/pdv/report', '/admin/pdv/impressao', '/admin/pdv/conciliacao-maquininha']) {
            expect((await page.goto(route, { waitUntil: 'domcontentloaded' })).status()).toBe(200);
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `${route} at ${width}px`).toBeTruthy();
        }
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/admin/pdv/impressao');
    await action(page, 'addProduct(1)').click();
    await expect(page.locator('#pdv-proceed-payment-btn')).toBeVisible();
    await page.keyboard.press('F2');
    await expect(page.locator('[data-pdv-modal]')).toBeVisible();
    for (const [key, method] of [['F8', 'pix'], ['F7', 'cash']]) {
        await pressAndUpdate(page, key);
        await expect(page.locator(`[data-pdv-method="${method}"]`)).toBeChecked();
    }
    await pressAndUpdate(page, 'F4');
    await expect(page.locator('[data-pdv-card-type="debit"]')).toBeChecked();
    await pressAndUpdate(page, 'F9');
    await expect(page.locator('[data-pdv-card-type="credit"]')).toBeChecked();
    await pressAndUpdate(page, 'Alt+m');
    await expect(page.getByRole('radio', { name: /Registrar manualmente/ })).toBeChecked();
    await pressAndUpdate(page, 'Alt+m');
    await page.keyboard.press('F1');
    await expect(page.locator('[id^="pdv-shortcuts-list-checkout"]')).toBeVisible();
    await page.keyboard.press('F1');
    for (let index = 0; index < 16; index++) {
        await page.keyboard.press('Tab');
        expect(await page.evaluate(() => !!document.activeElement.closest('[data-pdv-modal]'))).toBeTruthy();
    }
    await pressAndUpdate(page, 'Alt+v');
    await page.locator('input[data-split-amount]').first().fill('3');
    await expect(page.locator('input[data-split-amount]').nth(1)).toHaveValue('5.00');
    await page.keyboard.press('F9');
    await expect(page.locator('[data-pdv-split-part] [data-pdv-card-type="credit"]').first()).toBeChecked();
    await expect(page.locator('#pdv-confirm-order-btn')).toBeEnabled();
    await page.keyboard.press('F10');
    await expect(page.getByRole('dialog', { name: 'Aguardando maquininha' })).toBeVisible();
    await callback(page);
    await expect(page.getByText('✓ Aprovado na maquininha')).toBeVisible();
    expect(snapshot().payments).toHaveLength(1);
    await page.reload();
    await expect(page.getByText('✓ Aprovado na maquininha')).toBeVisible();
    await page.locator('input[data-split-amount]').focus();
    await pressAndUpdate(page, 'F8');
    await expect(page.locator('[data-pdv-split-part] [data-pdv-method="pix"]')).toBeChecked();
    await expect(page.locator('#pdv-confirm-order-btn')).toBeEnabled();
    await page.keyboard.press('F10');
    await expect(page.getByRole('dialog', { name: 'Aguardando maquininha' })).toBeVisible();
    await callback(page, 'pagamento.recusado');
    await expect(page.getByText(/Recusado: CARTAO RECUSADO/)).toBeVisible();
    await expect(page.getByText('✓ Aprovado na maquininha')).toBeVisible();
    await expect(page.locator('#pdv-confirm-order-btn')).toBeEnabled();
    await page.keyboard.press('F10');
    await expect(page.getByRole('dialog', { name: 'Aguardando maquininha' })).toBeVisible();
    await callback(page);
    await expect(page.locator('[data-pdv-modal]')).toBeHidden();
    const state = snapshot();
    expect(state.payments.map(payment => [Number(payment.amount), payment.status])).toEqual([[3, 'paid'], [5, 'failed'], [5, 'paid']]);
    expect(state.events).toBe(3);
    expect(state.failed_jobs).toBe(0);
    expect(state.orders).toHaveLength(1);
    expect(state.orders[0].status).not.toBe('cancelled');
    expect(errors).toEqual([]);
});
