<?php

use App\Livewire\Admin\Assistant;
use App\Models\AiUsageLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);
require_once __DIR__.'/../Support/RouteMatrix.php';

beforeEach(function () {
    config(['ai.enabled' => true, 'ai.company_ids' => [], 'ai.key' => null]);
    $this->travelTo(today()->setTime(12, 0));
    $world = $this->world = matrixWorld();
    app()->instance('current.company', $world['company']);
    $this->actingAs(matrixUser($world['company'], $world['branch'], 'company_admin'));
});

it('orienta sem consumir franquia nem consultar o modelo e recupera o histórico ao abrir', function () {
    Http::fake();
    config(['ai.included_questions_per_month' => 0]);
    Livewire::test(Assistant::class)
        ->set('open', true)
        ->call('usePrompt', 'ajuda')->assertSee('Por onde começar')
        ->set('question', 'Como cadastrar um produto?')->call('ask')->assertSee('Novo produto')->assertSee('Abrir Cardápio › Produtos')
        ->set('question', 'Como abrir o caixa?')->call('ask')->assertSee('troco inicial')
        ->set('question', 'Onde encontro o relatório de vendas?')->call('ask')->assertSee('Relatório de pedidos')
        ->assertHasNoErrors()->assertDontSee('Fonte dos dados')
        ->call('usePrompt', 'vendas')->assertHasErrors('question');
    Livewire::test(Assistant::class)->set('open', true)->assertSee('Novo produto');
    expect(AiUsageLog::where('feature', 'assistant')->count())->toBe(0);
    Http::assertNothingSent();
});

it('separa pedidos de números de instruções de uso', function () {
    Livewire::test(Assistant::class)
        ->set('open', true)
        ->call('usePrompt', 'vendas')->assertSee('Vendas nos 7 dias anteriores')
        ->set('question', 'Quero um relatório de vendas ontem')->call('ask')
        ->assertHasNoErrors()->assertSee('Vendas no dia anterior');
    expect(AiUsageLog::where('feature', 'assistant')->count())->toBe(2);
});

it('mantém a ajuda privada e rejeita filial fora do acesso', function () {
    Livewire::test(Assistant::class)
        ->set('question', 'Como configurar impressoras?')->call('ask')->assertSee('Filiais › Impressoras');
    $this->actingAs(matrixUser($this->world['company'], $this->world['branch'], 'branch_manager'));
    Livewire::test(Assistant::class)->set('open', true)
        ->assertDontSee('Filiais › Impressoras')
        ->set('branch', 99999)->call('usePrompt', 'ajuda')->assertForbidden();
});

it('prioriza atrasos reais e mostra o faturamento sem consumir a franquia na abertura', function () {
    $this->world['order']->update(['status' => 'preparing', 'estimated_ready_at' => now()->subMinutes(5)]);
    $this->travel(1)->minute();
    Livewire::test(Assistant::class)->set('open', true)
        ->assertSee('Faturamento de hoje')->assertSee('R$ 5,00')
        ->assertSee('Confira com a cozinha')->assertSee('status=preparing');
    expect(AiUsageLog::where('feature', 'assistant')->count())->toBe(0);
});

it('compara a rede só para quem pode ver todas as filiais e nega o comparativo ao gerente de filial', function () {
    $company = $this->world['company'];
    $branch = $this->world['branch'];
    $another = $branch->replicate();
    $another->name = 'Filial Leste';
    $another->save();
    $order = $this->world['order']->replicate();
    $order->branch_id = $another->id;
    $order->status = 'delivered';
    $order->total = 123;
    $order->save();
    $this->travel(1)->minute();
    Http::fake();
    config(['ai.key' => 'test', 'ai.model' => 'test', 'ai.endpoint' => 'https://example.test']);
    Livewire::test(Assistant::class)->set('open', true)->assertSee('Comparar filiais')
        ->call('usePrompt', 'rede')->assertHasNoErrors()
        ->assertSee('Faturamento da rede')->assertSee('R$ 123,00')->assertSee('Todas as filiais');
    Http::assertNothingSent();

    $this->actingAs(matrixUser($company, $branch, 'branch_manager'));
    Livewire::test(Assistant::class)->set('open', true)
        ->assertDontSee('Comparar filiais')->assertDontSee('Filial Leste')
        ->assertDontSee('R$ 123,00')->call('usePrompt', 'rede')->assertHasErrors('question');
    expect(AiUsageLog::where('feature', 'assistant')->count())->toBe(1);
});

it('diagnostica a impressora da filial sem franquia nem envio externo', function () {
    Http::fake();
    config(['ai.included_questions_per_month' => 0]);
    $other = $this->world['branch']->replicate();
    $other->name = 'Outra filial';
    $other->save();
    \App\Models\BranchPrinter::create([
        'company_id' => $other->company_id, 'branch_id' => $other->id, 'station' => 'geral',
        'connection_type' => 'usb', 'printer_name' => 'Outra impressora', 'active' => true,
    ]);
    Livewire::test(Assistant::class)->set('open', true)
        ->set('question', 'Porque a minha impressora não esta funcionando?')->call('ask')
        ->assertHasNoErrors()->assertSee('Não há impressora ativa nesta filial')
        ->assertSee(route('admin.branches.printer', $this->world['branch']))
        ->assertDontSee('Fonte dos dados');
    Http::assertNothingSent();
    expect(AiUsageLog::count())->toBe(0);
});

it('reconsulta computador, estação e fila conforme o usuário responde', function () {
    $branch = $this->world['branch'];
    $data = ['company_id' => $branch->company_id, 'branch_id' => $branch->id, 'station' => 'cozinha'];
    \App\Models\BranchPrinter::create($data + [
        'connection_type' => 'usb', 'printer_name' => 'MP-4200 TH', 'active' => true, 'auto_print' => true,
    ]);
    \App\Models\PrintJob::withoutGlobalScopes()->create($data + [
        'order_id' => $this->world['order']->id, 'reason' => 'paid', 'status' => 'pending', 'dedupe_key' => 'test',
    ]);
    $chat = Livewire::test(Assistant::class)->set('open', true)
        ->set('question', 'O pedido não imprimiu na cozinha')->call('ask')
        ->assertSee('Nenhum computador online')->assertSee('Vias na fila agora: 1');
    \App\Models\BranchPrinter::create(['station' => 'geral', 'connection_type' => 'usb', 'printer_name' => 'Caixa', 'active' => true] + $data);
    $monitor = app(\App\Services\Printing\PrintMonitor::class);
    $id = (string) \Illuminate\Support\Str::uuid();
    $monitor->heartbeat($this->world['company'], $branch->id, $id, auth()->user(), 'pdv', ['cozinha'], [], false, null);
    $chat->set('question', 'Não saiu nada')->call('ask')
        ->assertDontSee('Geral · USB')->assertSee('QZ Tray está desconectado')->assertSee('página de teste pelo sistema operacional');
    $monitor->heartbeat($this->world['company'], $branch->id, $id, auth()->user(), 'pdv', ['cozinha'], ['Outra'], true, null);
    $chat->set('question', 'é USB')->call('ask')->assertSee('nome USB cadastrado')
        ->set('question', 'O teste saiu')->call('ask')->assertSee('confira o fluxo automático')
        ->set('question', 'no PDV')->call('ask')->assertSee('venda foi finalizada')->assertDontSee('Geral · USB')
        ->set('question', 'no bar')->call('ask')->assertSee('ativa na estação bar');
    expect(AiUsageLog::count())->toBe(0);
});

it('distingue suporte, horário de atendimento e continuação de relatório', function () {
    $this->world['branch']->update(['available_days' => []]);
    Livewire::test(Assistant::class)->set('open', true)
        ->set('question', 'Não está funcionando')->call('ask')->assertSee('Em qual tela isso aconteceu')
        ->set('question', 'no caixa')->call('ask')->assertSee('o terminal')
        ->set('question', 'O pix deu erro')->call('ask')->assertSee('status do pagamento')
        ->set('question', 'Por que não chegam pedidos?')->call('ask')->assertSee('fora do horário')
        ->set('question', 'Quanto vendi hoje?')->call('ask')->assertSee('Fonte dos dados')
        ->set('question', 'E ontem?')->call('ask')->assertHasNoErrors()->assertSee('Vendas no dia anterior');
    expect(AiUsageLog::count())->toBe(2);
});

it('oculta diagnósticos anteriores e o link quando o acesso à filial é reduzido', function () {
    $company = $this->world['company'];
    $user = auth()->user();
    Livewire::test(Assistant::class)->call('usePrompt', 'impressao')->assertSee('Não há impressora ativa');
    foreach (['branches.view', 'branches.update'] as $name) {
        \App\Models\UserPermission::updateOrCreate([
            'company_id' => $company->id, 'user_id' => $user->id,
            'permission_id' => \App\Models\Permission::where('name', $name)->firstOrFail()->id,
        ], ['granted' => false]);
    }
    \App\Models\User::clearPermissionCache($user->id, $company->id);
    Livewire::test(Assistant::class)->set('open', true)
        ->set('question', 'Impressora parou')->call('ask')->assertHasNoErrors()
        ->assertSee('Não tenho acesso ao monitor')->assertDontSee('Não há impressora ativa')
        ->assertDontSee('Abrir impressoras da filial');
});

it('abre todos os guias pela pergunta da busca e testa cada consulta local sem franquia', function () {
    Http::fake();
    config(['ai.included_questions_per_month' => 0]);
    $branch = $this->world['branch'];
    $company = $this->world['company'];
    $help = app(\App\Services\Ai\ContextualHelp::class);
    $diagnosis = app(\App\Services\Ai\ModuleDiagnosis::class);
    $checks = [];
    foreach (\App\Services\Ai\SystemGuide::ITEMS as $screen => [$title, $pattern, $steps, $issue]) {
        $text = \Illuminate\Support\Str::lower(\Illuminate\Support\Str::ascii('Ajuda '.$title));
        expect(\App\Services\Ai\SystemGuide::screen($text))->toBe($screen)
            ->and($help->answer($text, auth()->user(), $company, $branch)[1])->toContain($steps)
            ->and($issue)->not->toBeEmpty()
            ->and(strlen(\App\Services\Ai\GuideAccess::topic($screen)))->toBeLessThanOrEqual(30);
        if ($diagnosis->check($screen, $branch, $company, $text)) {
            $checks[] = $screen;
        }
    }
    expect(count($checks))->toBeGreaterThanOrEqual(20);
    Livewire::test(Assistant::class)->call('useGuide', 'finance.payables')->assertHasNoErrors()->assertSee('Contas a pagar');
    expect(AiUsageLog::count())->toBe(0);
    Http::assertNothingSent();
});

it('separa canais, módulos e ações com termos em comum', function () {
    $examples = [
        'o pedido do ifood nao chegou' => 'settings.ifood',
        'o webhook nao envia pedidos' => 'settings.api',
        'meu whatsapp nao avisa quando chega pedido' => 'settings.whatsapp',
        'como conciliar o repasse do ifood' => 'finance.marketplace-settlements',
        'como cadastrar uma conta a pagar' => 'finance.payables',
        'como importar o cardapio' => 'products.import',
        'como ver fluxo de caixa' => 'finance.cash-flow',
        'onde configurar o certificado digital' => 'fiscal.config',
        'como criar uma ficha tecnica de produto' => 'products.recipe',
        'como contar estoque' => 'stock.counts',
        'como abrir o caixa' => 'pdv.checkout',
        'como configurar os horarios da filial' => 'branches.edit',
        'como mudar o preco por canal' => 'products.channel-prices',
        'como pausar um produto' => 'products.pauses',
        'como cadastrar um entregador' => 'delivery.dispatch',
        'como gerar qr code da mesa' => 'branches.tables',
        'nao consigo conectar minha maquininha' => 'branches.card-terminals',
        'nao consigo configurar a escala de funcionarios' => 'team.schedules',
    ];
    foreach ($examples as $text => $screen) {
        expect(\App\Services\Ai\SystemGuide::screen($text))->toBe($screen, $text);
    }
});

it('atualiza o diagnóstico da entrega sem revelar a configuração a outro perfil', function () {
    $branch = $this->world['branch'];
    $branch->update(['offers_delivery' => false]);
    $chat = Livewire::test(Assistant::class)->set('question', 'Meu frete não aparece')->call('ask')
        ->assertSee('A oferta de entrega está desligada')->assertSee(route('admin.branches.delivery', $branch));
    $branch->forceFill(['offers_delivery' => true, 'requires_delivery_config' => false])->save();
    $chat->set('question', 'E agora?')->call('ask')->assertSee('A filial permite entrega');
    $this->actingAs(matrixUser($this->world['company'], $branch, 'branch_manager'));
    foreach (['branches.view', 'branches.update'] as $name) {
        \App\Models\UserPermission::updateOrCreate([
            'company_id' => $branch->company_id, 'user_id' => auth()->id(),
            'permission_id' => \App\Models\Permission::where('name', $name)->firstOrFail()->id,
        ], ['granted' => false]);
    }
    \App\Models\User::clearPermissionCache(auth()->id(), $branch->company_id);
    Livewire::test(Assistant::class)->set('question', 'Meu frete não aparece')->call('ask')
        ->assertSee('Confira a cobertura')->assertDontSee('A filial permite entrega')->assertDontSee('Abrir Loja › Filiais › Entrega');
});

it('exige guia para cada tela Livewire administrativa ou sua tela de origem', function () {
    $parents = [
        'crm.campaigns.edit' => 'crm.campaigns',
        'crm.customers.show' => 'crm.customers',
        'orders.show' => 'orders.index',
        'products.edit' => 'products.index',
        'users.permissions' => 'users.index',
    ];
    $screens = [];
    foreach (app('router')->getRoutes() as $route) {
        if (str_starts_with($route->getName() ?? '', 'admin.') && str_starts_with($route->getActionName(), 'App\\Livewire\\Admin\\')) {
            $name = substr($route->getName(), 6);
            $screens[] = $parents[$name] ?? $name;
        }
    }
    expect(count($screens))->toBeGreaterThan(75)
        ->and(array_diff($screens, array_keys(\App\Services\Ai\SystemGuide::ITEMS)))->toBeEmpty();
});

it('orienta ações dentro de cada tela e mantém as consultas de vendas separadas', function () {
    Livewire::test(Assistant::class)
        ->set('question', 'O botão do sistema sumiu')->call('ask')->assertSee('Em qual tela isso aconteceu')
        ->set('question', 'na conciliação bancária')->call('ask')->assertSee(\App\Services\Ai\SystemGuide::ITEMS['finance.reconciliation'][3])
        ->set('question', 'Como dividir a conta da mesa por consumo?')->call('ask')->assertSee('Receber e manter aberta')
        ->set('question', 'Como cancelar um pedido?')->call('ask')->assertSee('Informe o motivo')
        ->set('question', 'O pedido do iFood não chegou')->call('ask')->assertSee('a loja vinculada')
        ->set('question', 'Como cadastrar adicionais no produto?')->call('ask')->assertSee('limites de seleção')
        ->set('question', 'Como configurar os pagamentos do PDV?')->call('ask')->assertSee('Formas selecionadas no PDV')
        ->assertHasNoErrors()->assertDontSee('Fonte dos dados')
        ->call('usePrompt', 'vendas')->assertSee('Fonte dos dados')->assertHasNoErrors();
    expect(AiUsageLog::count())->toBe(1);
});
