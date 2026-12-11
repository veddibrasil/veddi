const { boot, check, done, BASE } = require('./lib.cjs');
(async () => {
  const { b, p, errors } = await boot({ width: 1280, height: 620 });
  const go = async (path) => { await p.goto(BASE + path); await p.waitForLoadState('networkidle'); await p.waitForTimeout(300); };
  const idle = async () => { await p.waitForLoadState('networkidle'); await p.waitForTimeout(900); };
  const active = () => p.evaluate(() => { const a = document.activeElement; if (!a) return null; return a.getAttribute('wire:model') || a.getAttribute('wire:model.live') || a.getAttribute('wire:model.blur') || a.name || a.id || a.tagName; });
  const y = () => p.evaluate(() => Math.round(window.scrollY));
  const step = async (name, fn) => { try { await fn(); } catch (e) { check(name, false, e.message.split('\n')[0]); } };

  await step('produto', async () => {
    await go('/admin/products/1/edit');
    const name = p.locator('input[wire\\:model="name"], input[wire\\:model\\.live\\.blur="name"], input[wire\\:model\\.blur="name"]').first();
    await name.focus();
    await p.keyboard.press('Enter');
    await p.waitForTimeout(200);
    const a = await active();
    check('produto: Enter vai ao próximo', a !== 'name' && a !== 'BODY', `-> ${a}`);
    await name.fill('');
    await p.getByRole('button', { name: /Salvar/ }).last().click();
    await idle();
    check('produto: erro leva ao campo', (await active()) === 'name', `-> ${await active()} y=${await y()}`);
  });

  await step('categoria', async () => {
    await go('/admin/categories');
    await p.evaluate(() => window.scrollTo(0, 9999));
    await p.locator('[wire\\:click^="edit("]').last().click();
    await idle();
    check('categoria: editar revela form', ((await active()) || '').length > 0 && (await active()) !== 'BODY', `-> ${await active()} y=${await y()}`);
  });

  await step('filial cep', async () => {
    await p.route('**/viacep.com.br/**', (r) => r.fulfill({ json: { logradouro: 'Rua Teste', bairro: 'Centro', localidade: 'Maringá', uf: 'PR' } }));
    await go('/admin/branches/1/edit');
    const cep = p.locator('input[wire\\:model*="cep" i]').first();
    await cep.fill('');
    await cep.pressSequentially('87013000', { delay: 60 });
    await p.waitForTimeout(1800);
    check('filial: CEP leva ao número', /number/i.test(await active()), `-> ${await active()}`);
  });

  await step('entrega linha nova', async () => {
    await go('/admin/branches/1/delivery');
    const add = p.locator('[wire\\:click^="addNeighborhood"], [wire\\:click^="addDistanceTier"]').first();
    await p.locator('[wire\\:model\\.live="fee_type"]').first().selectOption('neighborhood'); await idle();
    await add.click();
    await idle();
    check('entrega: foco na linha nova', (await active()) !== 'BODY', `-> ${await active()}`);
  });

  await step('empresa salvar', async () => {
    await go('/admin/settings');
    await p.evaluate(() => window.scrollTo(0, 900));
    await p.waitForTimeout(200);
    const before = await y();
    await Promise.all([p.waitForEvent('load'), p.getByRole('button', { name: 'Salvar configurações' }).click()]);
    await idle();
    check('empresa: mantém rolagem ao salvar', Math.abs((await y()) - before) < 60, `${before} -> ${await y()}`);
  });

  await step('usuarios', async () => {
    await go('/admin/users');
    await p.locator('[wire\\:click*="showCreateForm"], [wire\\:click^="openCreate"], [wire\\:click^="toggleCreate"]').first().click();
    await idle();
    check('usuários: foca nome', (await active()) === 'newName', `-> ${await active()}`);
    await p.keyboard.press('Enter');
    await p.waitForTimeout(200);
    check('usuários: Enter -> e-mail', (await active()) === 'newEmail', `-> ${await active()}`);
  });

  await step('insumo modal', async () => {
    await go('/admin/stock');
    const btn = p.locator('[wire\\:click="openCreate"]:visible').first();
    if (!(await btn.count())) throw new Error('sem botão: ' + (await p.locator('main').innerText()).slice(0, 200));
    await btn.click();
    await p.waitForTimeout(900);
    const d = p.locator('dialog[open] input[type=text]').first();
    await d.focus();
    const a0 = await active();
    await p.keyboard.press('Enter');
    await p.waitForTimeout(200);
    check('insumo: Enter vai ao próximo', (await active()) !== a0, `${a0} -> ${await active()}`);
  });

  await step('perdas', async () => {
    await go('/admin/stock/losses');
    await p.locator('[wire\\:click="openForm"], [wire\\:click="create"], [wire\\:click^="open"]').first().click();
    await idle();
    check('perdas: form revelado e focado', (await active()) !== 'BODY', `-> ${await active()}`);
  });

  await step('perda sem Enter', async () => {
    // Já com o formulário aberto pela verificação anterior.
    const calls = [];
    p.on('request', (r) => r.method() === 'POST' && r.url().includes('livewire') && calls.push(r.postData() || ''));
    const last = p.locator('[x-enter-next] input:visible:not([type=hidden]):not([type=checkbox]):not([type=radio]), [x-enter-next] select:visible').last();
    await last.focus();
    await p.keyboard.press('Enter');
    await p.waitForTimeout(1200);
    check('perda: Enter no último campo não registra', !calls.some((c) => c.includes('saveLoss')));
  });

  console.log('errors:', [...new Set(errors)].filter((e) => !/WebSocket/.test(e)).slice(0, 8));
  await done(b);
})();
