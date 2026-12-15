import { expect } from '@playwright/test';
import { join } from 'node:path';

export async function testCatalogFlow({ browser, admin, baseURL, out, errors }) {
    const editURL = await admin.locator('a[href*="/admin/products/"][href$="/edit"]').first().getAttribute('href');
    let customer;
    const openMenu = async () => {
        await customer?.close();
        customer = await browser.newPage({ baseURL, viewport: { width: 375, height: 900 } });
        customer.on('pageerror', error => errors.push(error.message));
        customer.on('response', response => {
            if (response.status() >= 500) errors.push(`HTTP ${response.status()} ${response.url()}`);
        });
        await customer.route('**/*', route => new URL(route.request().url()).hostname === '127.0.0.1' ? route.continue() : route.abort());
        await customer.goto('/loja-cardapio');
        await expect(customer.getByRole('button', { name: 'Ver cardápio', exact: true })).toBeAttached();
    };
    const save = async () => {
        await admin.getByRole('button', { name: 'Salvar alterações', exact: true }).click();
        await admin.waitForURL('**/admin/products');
    };
    const total = () => customer.getByText('Total do pedido', { exact: true }).locator('..').locator('span').last();
    const cart = async () => {
        // O menu ocupa a tela no celular; o botão fixo fecha o painel e abre o carrinho.
        await customer.getByRole('button', { name: /Ver carrinho/ }).filter({ visible: true }).first().click();
        await expect(customer.getByText('Confira seu carrinho', { exact: true })).toBeVisible();
    };
    try {
        await openMenu();
        await customer.getByRole('button', { name: 'Adicionar mais uma unidade de X-salada', exact: true }).click();
        await cart();
        await expect(total()).toHaveText('R$ 20,00');
        await customer.getByRole('button', { name: 'Adicionar uma unidade de X-salada', exact: true }).click();
        await expect(total()).toHaveText('R$ 40,00');
        await customer.getByRole('button', { name: 'Remover uma unidade de X-salada', exact: true }).click();
        await expect(total()).toHaveText('R$ 20,00');
        await customer.getByRole('button', { name: 'Remover X-salada do carrinho', exact: true }).click();
        await expect(total()).toHaveText('R$ 0,00');
        console.log('PASS cardápio público: produto criado, quantidade, total e remoção');

        await admin.goto(editURL);
        await expect(admin.locator('[data-menu-guide]')).not.toHaveAttribute('open');
        await admin.getByRole('button', { name: 'Novo grupo', exact: true }).click();
        await admin.locator('[wire\\:model="optionGroups.0.name"]').fill('Quer adicionais?');
        await admin.getByLabel('Quantidade máxima', { exact: true }).fill('2');
        await admin.getByLabel('Quantidade mínima', { exact: true }).fill('1');
        await admin.getByRole('button', { name: 'Adicionar opção', exact: true }).click();
        await admin.getByPlaceholder('Nome da opção (ex: Coxinha de Frango)', { exact: true }).fill('Bacon');
        await admin.getByLabel('Acréscimo (R$)', { exact: true }).fill('3.00');
        await save();

        await openMenu();
        await customer.getByRole('button', { name: 'Adicionar X-salada', exact: true }).click();
        const dialog = customer.getByRole('dialog', { name: 'Opções de X-salada', exact: true });
        await expect(dialog).toBeVisible();
        await expect(dialog.getByRole('button', { name: 'Adicionar', exact: true })).toBeDisabled();
        await dialog.getByRole('button', { name: 'Adicionar Bacon', exact: true }).click();
        await expect(dialog.getByRole('button', { name: 'Adicionar 1 · R$ 23,00', exact: true })).toBeEnabled();
        await dialog.getByRole('button', { name: 'Adicionar Bacon', exact: true }).click();
        await expect(dialog.getByRole('button', { name: 'Adicionar Bacon', exact: true })).toBeDisabled();
        await expect(dialog.getByRole('button', { name: 'Adicionar 1 · R$ 26,00', exact: true })).toBeEnabled();
        await dialog.getByRole('button', { name: 'Remover Bacon', exact: true }).click();
        await dialog.getByRole('button', { name: 'Adicionar 1 · R$ 23,00', exact: true }).click();
        await expect(dialog).not.toBeVisible();
        await cart();
        await expect(total()).toHaveText('R$ 23,00');
        await expect(customer.getByText(/1× Bacon/)).toBeVisible();
        await customer.screenshot({ path: join(out, 'public-cart-375.png'), fullPage: true, animations: 'disabled' });
        console.log('PASS opções publicadas: mínimo obrigatório, máximo 2 e adicional de R$ 3');

        await admin.goto(editURL);
        await admin.getByLabel('Preço base (R$)', { exact: true }).fill('22.00');
        await save();
        await openMenu();
        await customer.getByRole('button', { name: 'Adicionar X-salada', exact: true }).click();
        await customer.getByRole('button', { name: 'Adicionar Bacon', exact: true }).click();
        await expect(customer.getByRole('button', { name: 'Adicionar 1 · R$ 25,00', exact: true })).toBeEnabled();
        console.log('PASS edição atualiza preço público e invalida cache');

        for (const label of ['Disponível no Delivery', 'Produto ativo', 'Matriz']) {
            await admin.goto(editURL);
            await admin.getByLabel(label, { exact: true }).uncheck();
            await save();
            await openMenu();
            await expect(customer.getByText('Nenhum produto disponível.', { exact: true })).toBeVisible();
            await expect(customer.getByRole('button', { name: 'Adicionar X-salada', exact: true })).toHaveCount(0);
            await admin.goto(editURL);
            await admin.getByLabel(label, { exact: true }).check();
            await save();
            await openMenu();
            await expect(customer.getByRole('button', { name: 'Adicionar X-salada', exact: true })).toBeVisible();
            console.log(`PASS disponibilidade pública ao desativar e reativar: ${label}`);
        }
        await customer.screenshot({ path: join(out, 'public-menu-375.png'), fullPage: true, animations: 'disabled' });
    } catch (error) {
        await customer?.screenshot({ path: join(out, 'public-failure.png'), fullPage: true, animations: 'disabled' });
        throw error;
    } finally {
        await customer?.close();
    }
}
