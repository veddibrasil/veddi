<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| Matriz papel × tela do painel
|--------------------------------------------------------------------------
|
| Regra do produto: um usuário nunca abre (nem por URL, favorito ou link antigo)
| uma tela que o papel dele não tem. Cada papel lista as rotas que PODE abrir;
| todas as demais rotas GET do painel precisam responder 403.
| Rota nova do painel entra aqui: sem entrar na lista, o teste exige 403 para todos
| os papéis, o que denuncia a tela esquecida.
*/

function matrixWorld(): array
{
    config(['stock.enabled' => true, 'stock.company_ids' => [], 'finance.enabled' => true, 'finance.company_ids' => []]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'Matriz '.uniqid(), 'slug' => 'matriz-'.uniqid(), 'order_prefix' => 'MTZ',
        'active' => true, 'plan' => 'pro', 'pdv_module_enabled' => true,
        'waiter_module_enabled' => true, 'fiscal_notes_enabled' => true, 'stock_module_enabled' => true, 'finance_module_enabled' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Filial', 'address' => 'Rua A', 'city' => 'SP',
        'active' => true, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59',
    ]);
    $category = ProductCategory::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cat', 'active' => true, 'sort_order' => 1]);
    $product = Product::withoutGlobalScopes()->create(['company_id' => $company->id, 'product_category_id' => $category->id, 'name' => 'P', 'price' => 5, 'active' => true, 'sort_order' => 1]);
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'C', 'phone' => '41999990000']);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'branch_id' => $branch->id,
        'subtotal' => 5, 'delivery_fee' => 0, 'discount' => 0, 'total' => 5, 'fee' => 0, 'net_value' => 5,
        'status' => 'pending', 'notes' => '', 'payment_method' => 'pix', 'order_type' => 'pdv',
    ]);

    return compact('company', 'branch', 'product', 'order');
}

function matrixUser(Company $company, Branch $branch, string $slug): User
{
    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $slug, 'branch_id' => $slug === 'company_admin' ? null : $branch->id]);
    // Como em produção: tela de usuários copia as permissões do tipo para o usuário.
    UserPermissionService::assignRolePermissions($user, $company, $slug);

    return $user;
}

/** Rotas (GET, com nome) do painel da empresa que a matriz cobre. */
function matrixRoutes(array $ids): array
{
    return collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($r) => in_array('GET', $r->methods(), true) && str_starts_with($r->uri(), 'admin/') && $r->getName())
        ->reject(fn ($r) => preg_match('#^admin/(login|logout|two-factor|forgot|reset|email|user/|register|confirm|sem-acesso)#', $r->uri()) || str_ends_with($r->getName(), '.callback'))
        ->mapWithKeys(function ($r) use ($ids) {
            $uri = str_replace(['{order}', '{branch}', '{product}'], [$ids['order'], $ids['branch'], $ids['product']], $r->uri());
            $uri = str_replace('/{station?}', '', $uri);

            return str_contains($uri, '{') ? [] : [$r->getName() => '/'.$uri];
        })
        ->all();
}

dataset('papeis e telas permitidas', function () {
    $orders = ['admin.orders.index', 'admin.orders.receipt', 'admin.orders.show', 'admin.pdv.fiscal-note-status'];

    return [
        'branch_manager' => ['branch_manager', [
            'admin.dashboard', ...$orders, 'admin.orders.report', 'admin.orders.report.pdf', 'admin.orders.fiscal-receipt',
            'admin.stock.index', 'admin.stock.products', 'admin.stock.suppliers', 'admin.stock.coverage',
            'admin.stock.entries', 'admin.stock.counts', 'admin.stock.losses', 'admin.stock.movements', 'admin.stock.shopping', 'admin.stock.cost-reports',
            'admin.kiosks.counter', 'admin.categories.index', 'admin.finance.dashboard', 'admin.finance.payables', 'admin.finance.receivables', 'admin.finance.sales-receivables', 'admin.finance.accounts', 'admin.finance.reconciliation', 'admin.finance.dre', 'admin.finance.cash-flow',
            'admin.products.index', 'admin.products.create', 'admin.products.edit', 'admin.products.recipe',
            'admin.fiscal.templates', 'admin.fiscal.control', 'admin.fiscal.notes',
            'admin.branches.index', 'admin.branches.edit', 'admin.branches.delivery',
            'admin.branches.payments', 'admin.branches.printer', 'admin.branches.service-charges',
            'admin.branches.tables', 'admin.branches.pauses',
            'admin.pdv.qz-certificate', 'admin.pdv.print.receipt', 'admin.pdv.print.fiscal-note', 'admin.print-jobs.index',
        ]],
        'cozinha' => ['cozinha', [
            ...$orders, 'admin.orders.fiscal-receipt', 'admin.products.pauses',
            'admin.stock.counts', 'admin.stock.losses',
            'admin.pdv', 'admin.pdv.checkout', 'admin.pdv.qz-certificate',
            'admin.pdv.print.receipt', 'admin.pdv.print.fiscal-note', 'admin.print-jobs.index',
        ]],
        'caixa' => ['caixa', [
            ...$orders, 'admin.orders.fiscal-receipt', 'admin.products.pauses', 'admin.kiosks.counter',
            'admin.stock.movements',
            'admin.pdv', 'admin.pdv.checkout', 'admin.pdv.tabs', 'admin.pdv.report', 'admin.pdv.qz-certificate',
            'admin.pdv.print.receipt', 'admin.pdv.print.fiscal-note', 'admin.print-jobs.index',
        ]],
        'bar' => ['bar', [
            ...$orders, 'admin.orders.fiscal-receipt', 'admin.products.pauses',
            'admin.stock.counts', 'admin.stock.losses',
            'admin.pdv.qz-certificate',
            'admin.pdv.print.receipt', 'admin.pdv.print.fiscal-note', 'admin.print-jobs.index',
        ]],
        'entrega' => ['entrega', [
            ...$orders, 'admin.orders.fiscal-receipt', 'admin.pdv.qz-certificate',
            'admin.pdv.print.receipt', 'admin.pdv.print.fiscal-note', 'admin.print-jobs.index',
        ]],
        'garcom' => ['garcom', ['admin.pdv', 'admin.pdv.tabs', 'admin.pdv.qz-certificate']],
        // Contador: financeiro em leitura e notas fiscais; nada de pedidos, clientes, cardápio ou PDV.
        'contador' => ['contador', [
            'admin.finance.dashboard', 'admin.finance.payables', 'admin.finance.receivables', 'admin.finance.sales-receivables',
            'admin.finance.accounts', 'admin.finance.dre', 'admin.finance.cash-flow', 'admin.finance.taxes', 'admin.finance.accountant',
            'admin.fiscal.control', 'admin.fiscal.notes',
        ]],
        // Tipo da empresa sem nenhuma permissão: só a casca do dashboard, nada de dados nem de telas.
        'tipo da empresa sem permissões' => ['tipo-vazio', ['admin.dashboard']],
    ];
});

test('papel só abre as telas que tem; todas as outras respondem 403', function (string $slug, array $allowed) {
    $w = matrixWorld();
    Role::create(['name' => 'Tipo vazio', 'slug' => 'tipo-vazio', 'company_id' => $w['company']->id]);
    $user = matrixUser($w['company'], $w['branch'], $slug);

    $leaks = [];
    $blocked = [];

    foreach (matrixRoutes(['order' => $w['order']->id, 'branch' => $w['branch']->id, 'product' => $w['product']->id]) as $name => $uri) {
        $status = $this->actingAs($user)->get($uri)->getStatusCode();

        if (in_array($name, $allowed, true)) {
            if ($status === 403) {
                $blocked[] = $name;
            }
        } elseif ($status !== 403) {
            $leaks[] = "{$name} ({$status})";
        }
    }

    expect($leaks)->toBe([], 'telas abertas sem o papel ter acesso')
        ->and($blocked)->toBe([], 'telas do papel que deram 403');
})->with('papeis e telas permitidas');

// Exceção de produto: "Pausar produtos" é só de caixa, cozinha e bar.
test('company_admin não recebe 403 em nenhuma tela do painel além da pausa de produtos', function () {
    $w = matrixWorld();
    $admin = matrixUser($w['company'], $w['branch'], 'company_admin');

    $forbidden = [];
    foreach (matrixRoutes(['order' => $w['order']->id, 'branch' => $w['branch']->id, 'product' => $w['product']->id]) as $name => $uri) {
        if ($this->actingAs($admin)->get($uri)->getStatusCode() === 403) {
            $forbidden[] = $name;
        }
    }

    expect($forbidden)->toBe(['admin.products.pauses']);
});

test('visitante sem login é mandado ao login em toda tela do painel', function () {
    $w = matrixWorld();

    foreach (matrixRoutes(['order' => $w['order']->id, 'branch' => $w['branch']->id, 'product' => $w['product']->id]) as $name => $uri) {
        $response = $this->get($uri);
        expect($response->isRedirect())->toBeTrue("{$name} abriu sem login")
            ->and($response->headers->get('Location'))->toContain('/login');
    }
});

test('tipo que só vê produtos e filiais não abre as telas de criar nem edita, só consulta', function () {
    $w = matrixWorld();
    $role = Role::create(['name' => 'Consulta', 'slug' => 'consulta', 'company_id' => $w['company']->id]);
    $role->permissions()->sync(\App\Models\Permission::whereIn('name', ['products.view', 'branches.view'])->pluck('id'));
    $user = matrixUser($w['company'], $w['branch'], 'consulta');

    // Criar exige a permissão de criar: antes abria o formulário vazio em modo leitura.
    $this->actingAs($user)->get(route('admin.products.create'))->assertForbidden();
    $this->actingAs($user)->get(route('admin.branches.create'))->assertForbidden();

    // Consultar continua valendo.
    $this->actingAs($user)->get(route('admin.products.index'))->assertOk();
    $this->actingAs($user)->get(route('admin.products.edit', $w['product']))->assertOk();
    $this->actingAs($user)->get(route('admin.branches.edit', $w['branch']))->assertOk();
});

test('página 403 é amigável e leva o usuário de volta à própria tela', function () {
    $w = matrixWorld();
    $cozinha = matrixUser($w['company'], $w['branch'], 'cozinha');

    $this->actingAs($cozinha)->get(route('admin.dashboard'))
        ->assertForbidden()
        ->assertSee('Acesso não autorizado')
        ->assertSee('data-test="forbidden-home"', false);
});
