<?php

use App\Enums\ProductPauseChannel;
use App\Jobs\SetFood99ItemStatusJob;
use App\Jobs\SetKeetaItemStatusJob;
use App\Jobs\SyncIfoodCatalogJob;
use App\Jobs\SyncKeetaCatalogJob;
use App\Livewire\Admin\Pdv\Terminal;
use App\Livewire\Admin\Products\Pauses;
use App\Livewire\Admin\Roles\Index as RolesIndex;
use App\Livewire\Chat\OrderChat;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Food99Integration;
use App\Models\KeetaIntegration;
use App\Models\PdvCashSession;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\User;
use App\Services\Company\BranchMenuCopier;
use App\Services\Company\UserPermissionService;
use App\Services\Order\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function pauseContext(): array
{
    $company = Company::create([
        'name' => 'Empresa '.uniqid(),
        'slug' => 'empresa-'.uniqid(),
        'order_prefix' => 'PS',
        'active' => true,
        'pdv_module_enabled' => true,
    ]);
    app()->instance('current.company', $company);

    $branch = Branch::create(['company_id' => $company->id, 'name' => 'Centro', 'active' => true]);
    $other = Branch::create(['company_id' => $company->id, 'name' => 'Bairro', 'active' => true]);
    $category = ProductCategory::create(['company_id' => $company->id, 'name' => 'Salgados', 'active' => true]);

    $coxinha = Product::create(['company_id' => $company->id, 'product_category_id' => $category->id, 'name' => 'Coxinha', 'price' => 8, 'active' => true]);
    $kibe = Product::create(['company_id' => $company->id, 'product_category_id' => $category->id, 'name' => 'Kibe', 'price' => 7, 'active' => true]);

    foreach ([$branch, $other] as $b) {
        DB::table('branch_product')->insert([
            ['branch_id' => $b->id, 'product_id' => $coxinha->id, 'available' => true, 'track_stock' => false, 'quantity' => 0],
            ['branch_id' => $b->id, 'product_id' => $kibe->id, 'available' => true, 'track_stock' => true, 'quantity' => 5],
        ]);
    }

    return compact('company', 'branch', 'other', 'coxinha', 'kibe');
}

function staffOf(Company $company, string $role, ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $role, 'branch_id' => $branch?->id]);
    UserPermissionService::assignRolePermissions($user, $company, $role);

    return $user;
}

function pivotOf(Branch $branch, Product $product): object
{
    return DB::table('branch_product')->where('branch_id', $branch->id)->where('product_id', $product->id)->first();
}

test('migration dá products.pause a admin, gerente, caixa, cozinha e bar, e só a eles', function () {
    $withPause = Role::whereNull('company_id')
        ->whereHas('permissions', fn ($q) => $q->where('name', 'products.pause'))
        ->pluck('slug')->sort()->values()->all();

    expect($withPause)->toBe(['bar', 'branch_manager', 'caixa', 'company_admin', 'cozinha']);
});

test('administrador, caixa, cozinha e bar veem "Pausar produtos" no menu e abrem a tela', function (string $role, bool $allowed) {
    ['company' => $company, 'branch' => $branch] = pauseContext();
    $user = staffOf($company, $role, $branch);

    $home = route(User::homeRouteForRole($role));
    $response = $this->actingAs($user)->get($home)->assertOk();

    $pauseHref = 'href="'.route('admin.products.pauses').'"';

    if ($allowed) {
        $response->assertSee($pauseHref, false);

        if (in_array($role, ['cozinha', 'bar'], true)) {
            $response->assertSeeInOrder(['Minha fila ·', $pauseHref], false);
        }

        $this->actingAs($user)->get(route('admin.products.pauses'))->assertOk()->assertSee('Coxinha');
    } else {
        $response->assertDontSee($pauseHref, false);
        $this->actingAs($user)->get(route('admin.products.pauses'))->assertForbidden();
    }
})->with([
    'caixa' => ['caixa', true],
    'cozinha' => ['cozinha', true],
    'bar' => ['bar', true],
    'entrega' => ['entrega', false],
    'administrador' => ['company_admin', true],
    'gerente' => ['branch_manager', false],
]);

test('caixa abre a pausa em nova aba nos dois terminais do PDV', function (string $terminal) {
    ['company' => $company, 'branch' => $branch] = pauseContext();
    $user = staffOf($company, 'caixa', $branch);
    PdvCashSession::create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'user_id' => $user->id,
        'opening_amount' => 0,
    ]);

    $this->actingAs($user)->get(route($terminal))->assertOk()
        ->assertSeeText('Pausar produtos (abre em nova aba)')
        ->assertSee('target="_blank" rel="noopener"', false);
})->with(['admin.pdv.checkout', 'admin.pdv.tabs']);

test('cozinha pausa e o item sai de venda na filial (chat, PDV e marketplaces leem available)', function () {
    ['company' => $company, 'branch' => $branch, 'other' => $other, 'coxinha' => $coxinha] = pauseContext();
    $cook = staffOf($company, 'cozinha', $branch);

    Livewire::actingAs($cook)->test(Pauses::class)
        ->assertSet('branchId', $branch->id)
        ->call('pause', $coxinha->id)
        ->assertSee('Coxinha pausado em Centro');

    $pivot = pivotOf($branch, $coxinha);
    expect((bool) $pivot->available)->toBeFalse()
        ->and($pivot->paused_at)->not->toBeNull()
        ->and($pivot->paused_by)->toBe($cook->id)
        ->and((bool) pivotOf($other, $coxinha)->available)->toBeTrue();

    // Mesma consulta do catálogo do PDV/chat: o item some.
    $sellable = Product::whereHas('branches', fn ($q) => $q->where('branches.id', $branch->id)->where('branch_product.available', true))->pluck('name');
    expect($sellable->all())->toBe(['Kibe']);
});

test('caixa e cozinha usam ao mesmo tempo: pausa repetida não troca quem pausou e o caixa retoma', function () {
    ['company' => $company, 'branch' => $branch, 'coxinha' => $coxinha] = pauseContext();
    $cook = staffOf($company, 'cozinha', $branch);
    $cashier = staffOf($company, 'caixa', $branch);

    $kitchenScreen = Livewire::actingAs($cook)->test(Pauses::class);
    $cashierScreen = Livewire::actingAs($cashier)->test(Pauses::class);

    // Cada chamada roda como o dono da tela (o login é global no teste).
    $this->actingAs($cook);
    $kitchenScreen->call('pause', $coxinha->id);
    $this->actingAs($cashier);
    $cashierScreen->call('pause', $coxinha->id); // tela do caixa ainda mostrava "à venda"

    expect(pivotOf($branch, $coxinha)->paused_by)->toBe($cook->id);

    // A tela do caixa, ao atualizar, mostra quem pausou.
    $cashierScreen->call('$refresh')->assertSee('Pausado por '.$cook->name);

    $cashierScreen->call('resume', $coxinha->id)->assertSee('Pausa de Coxinha encerrada em Centro');

    $pivot = pivotOf($branch, $coxinha);
    expect((bool) $pivot->available)->toBeTrue()
        ->and($pivot->paused_at)->toBeNull()
        ->and($pivot->paused_by)->toBeNull();
});

test('reposição de estoque não despausa; retomar respeita estoque zerado', function () {
    ['company' => $company, 'branch' => $branch, 'kibe' => $kibe] = pauseContext();
    $cashier = staffOf($company, 'caixa', $branch);
    $stock = app(StockService::class);

    $stock->pause($branch, $kibe, $cashier);
    $stock->adjust($branch, $kibe, 10, 'chegou mercadoria');

    expect((bool) pivotOf($branch, $kibe)->available)->toBeFalse()
        ->and((int) pivotOf($branch, $kibe)->quantity)->toBe(15);

    $stock->setQuantity($branch, $kibe, 0, 'acabou');
    $stock->resume($branch, $kibe, $cashier);

    // Retomado, mas sem estoque controlado: segue fora de venda até repor.
    expect((bool) pivotOf($branch, $kibe)->available)->toBeFalse()
        ->and(pivotOf($branch, $kibe)->paused_at)->toBeNull();

    $stock->adjust($branch, $kibe, 3);
    expect((bool) pivotOf($branch, $kibe)->available)->toBeTrue();
});

test('papel preso à filial não pausa produto de outra filial nem de outra empresa', function () {
    ['company' => $company, 'branch' => $branch, 'other' => $other, 'coxinha' => $coxinha] = pauseContext();
    $cook = staffOf($company, 'cozinha', $branch);

    Livewire::actingAs($cook)->test(Pauses::class)
        ->set('branchId', $other->id)
        ->call('pause', $coxinha->id)
        ->assertForbidden();

    expect(pivotOf($other, $coxinha)->paused_at)->toBeNull();

    $foreign = pauseContext(); // troca current.company para a outra empresa
    app()->instance('current.company', $company);

    expect(fn () => Livewire::actingAs($cook)->test(Pauses::class)->call('pause', $foreign['coxinha']->id))
        ->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

    expect(pivotOf($foreign['branch'], $foreign['coxinha'])->paused_at)->toBeNull();
});

test('caixa filtra os produtos pausados da própria filial', function () {
    ['company' => $company, 'branch' => $branch, 'other' => $other, 'coxinha' => $coxinha] = pauseContext();
    $cashier = staffOf($company, 'caixa', $branch);

    Livewire::actingAs($cashier)->test(Pauses::class)
        ->call('pause', $coxinha->id)
        ->set('filter', 'paused')
        ->assertSee('Coxinha')
        ->assertDontSee('Kibe');

    expect(pivotOf($branch, $coxinha)->paused_at)->not->toBeNull()
        ->and(pivotOf($other, $coxinha)->paused_at)->toBeNull();
});

function pauseMarketplaceContext(): array
{
    config(['food99.enabled' => true, 'keeta.enabled' => true]);
    Bus::fake();
    ['company' => $company, 'branch' => $branch, 'product' => $product] = ifoodContext('PS');
    $company->update(['pdv_module_enabled' => true]);
    $product->updateQuietly(['available_in_99food' => true, 'available_in_keeta' => true, 'available_in_pdv' => true]);
    $other = Branch::create(['company_id' => $company->id, 'name' => 'Bairro', 'active' => true]);
    $product->branches()->attach($other->id, ['available' => true]);
    Food99Integration::create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'app_shop_id' => 'pause-99',
        'shop_id' => '99',
        'status' => Food99Integration::STATUS_ACTIVE,
        'catalog_published_at' => now(),
    ]);
    KeetaIntegration::create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'merchant_ref' => 'pause-keeta',
        'keeta_merchant_id' => '123',
        'status' => KeetaIntegration::STATUS_ACTIVE,
        'catalog_published_at' => now(),
    ]);
    $admin = staffOf($company, 'company_admin');

    return compact('company', 'branch', 'product', 'other', 'admin');
}

test('administrador pausa e retoma na filial selecionada e sincroniza os três marketplaces', function () {
    ['branch' => $branch, 'product' => $product, 'other' => $other, 'admin' => $admin] = pauseMarketplaceContext();

    $this->actingAs($admin)->get(route('admin.products.index'))->assertOk()
        ->assertSeeInOrder(['Itens do cardápio, com preço e disponibilidade.', 'href="'.route('admin.products.pauses').'"'], false);

    $screen = Livewire::actingAs($admin)->test(Pauses::class)
        ->assertSet('branchId', $other->id)
        ->set('branchId', $branch->id)
        ->call('pause', $product->id)
        ->assertSee('Coxinha pausado em Filial PS');

    expect((bool) pivotOf($branch, $product)->available)->toBeFalse()
        ->and((int) pivotOf($branch, $product)->paused_by)->toBe($admin->id)
        ->and((bool) pivotOf($other, $product)->available)->toBeTrue();

    $screen->call('resume', $product->id)->assertSee('Pausa de Coxinha encerrada em Filial PS');

    expect((bool) pivotOf($branch, $product)->available)->toBeTrue();
    Bus::assertDispatched(SyncIfoodCatalogJob::class, fn ($job) => $job->branchId === $branch->id && $job->productId === $product->id);
    Bus::assertDispatched(SetFood99ItemStatusJob::class, fn ($job) => $job->branchId === $branch->id && $job->productIds === [$product->id]);
    Bus::assertDispatched(SetKeetaItemStatusJob::class, fn ($job) => $job->branchId === $branch->id && $job->productIds === [$product->id]);
    Bus::assertDispatchedTimes(SyncIfoodCatalogJob::class, 2);
    Bus::assertDispatchedTimes(SetFood99ItemStatusJob::class, 2);
    Bus::assertDispatchedTimes(SetKeetaItemStatusJob::class, 2);
});

test('pausa por canal afeta só a filial e agenda só a integração selecionada', function (string $channel, ?string $job) {
    ['company' => $company, 'branch' => $branch, 'product' => $product, 'other' => $other, 'admin' => $admin] = pauseMarketplaceContext();

    $screen = Livewire::actingAs($admin)->test(Pauses::class)
        ->set('branchId', $branch->id)
        ->set('channel', $channel)
        ->call('pause', $product->id)
        ->set('filter', 'paused')
        ->assertSee('Coxinha');

    $column = $channel.'_paused_at';
    $pivot = pivotOf($branch, $product);
    expect($pivot->{$column})->not->toBeNull()
        ->and((bool) $pivot->available)->toBeTrue()
        ->and($pivot->paused_at)->toBeNull()
        ->and(pivotOf($other, $product)->{$column})->toBeNull();

    $user = staffOf($company, 'caixa', $branch);
    PdvCashSession::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'user_id' => $user->id, 'opening_amount' => 0]);
    $pdv = Livewire::actingAs($user)->test(Terminal::class)->call('addProduct', $product->id);
    if ($channel === 'system') {
        $pdv->assertSet('cart', []);
    } else {
        $pdv->assertSet('cart.'.$product->id.'.product_id', $product->id);
    }

    Livewire::actingAs($admin);
    $screen->call('resume', $product->id)->assertSee('Nenhum produto pausado');
    expect(pivotOf($branch, $product)->{$column})->toBeNull();

    foreach ([SyncIfoodCatalogJob::class, SetFood99ItemStatusJob::class, SetKeetaItemStatusJob::class] as $integrationJob) {
        Bus::assertDispatchedTimes($integrationJob, $job === $integrationJob ? 2 : 0);
    }
    if ($channel !== 'keeta') {
        Bus::assertNotDispatched(SyncKeetaCatalogJob::class);
    }
})->with([
    'sistema' => ['system', null],
    'iFood' => ['ifood', SyncIfoodCatalogJob::class],
    '99Food' => ['food99', SetFood99ItemStatusJob::class],
    'Keeta' => ['keeta', SetKeetaItemStatusJob::class],
]);

test('retomar todos os canais preserva as pausas individuais', function () {
    ['company' => $company, 'branch' => $branch, 'coxinha' => $product] = pauseContext();
    $admin = staffOf($company, 'company_admin');

    Livewire::actingAs($admin)->test(Pauses::class)
        ->set('branchId', $branch->id)
        ->set('channel', 'system')->call('pause', $product->id)
        ->set('channel', 'all')->call('pause', $product->id)
        ->call('resume', $product->id)
        ->assertSee('Pausas por canal · Sistema');

    $pivot = pivotOf($branch, $product);
    expect($pivot->paused_at)->toBeNull()
        ->and($pivot->system_paused_at)->not->toBeNull()
        ->and((bool) $pivot->available)->toBeTrue();
});

test('chat atualiza o cardápio em cache após pausar e retomar só no sistema', function () {
    ['company' => $company, 'branch' => $branch, 'product' => $product, 'admin' => $admin] = pauseMarketplaceContext();
    $product->updateQuietly(['available_in_delivery' => true]);
    $chat = new OrderChat;
    $chat->companyId = $company->id;
    $chat->selectedBranchId = $branch->id;
    $stock = app(StockService::class);
    $available = fn () => (bool) $chat->getMenuProperty()->first()->products->first()->available;

    expect($available())->toBeTrue();
    $stock->setChannelPaused($branch, $product, $admin, ProductPauseChannel::Ifood, true);
    expect($available())->toBeTrue();
    $stock->setChannelPaused($branch, $product, $admin, ProductPauseChannel::System, true);
    expect($available())->toBeFalse();
    $stock->setChannelPaused($branch, $product, $admin, ProductPauseChannel::System, false);
    expect($available())->toBeTrue();
});

test('pausa antiga da Keeta passa ao painel e pode ser retomada por filial', function () {
    ['branch' => $branch, 'product' => $product, 'other' => $other, 'admin' => $admin] = pauseMarketplaceContext();
    $product->updateQuietly(['keeta_paused' => true]);
    $previousPause = '2026-12-17 12:00:00';
    DB::table('branch_product')->where('branch_id', $other->id)->where('product_id', $product->id)
        ->update(['keeta_paused_at' => $previousPause]);

    (require database_path('migrations/2026_12_29_000001_move_keeta_product_pauses_to_branches.php'))->up();

    expect($product->fresh()->keeta_paused)->toBeFalse()
        ->and(pivotOf($branch, $product)->keeta_paused_at)->not->toBeNull()
        ->and((bool) pivotOf($branch, $product)->available)->toBeTrue();

    Livewire::actingAs($admin)->test(Pauses::class)
        ->set('branchId', $branch->id)
        ->set('channel', 'keeta')
        ->assertSee('Retomar')
        ->call('resume', $product->id)
        ->assertSee('Pausa de Coxinha encerrada em Filial PS (Keeta)');

    expect(pivotOf($branch, $product)->keeta_paused_at)->toBeNull()
        ->and(pivotOf($other, $product)->keeta_paused_at)->toBe($previousPause);
});

test('tipo customizado com a permissão não vê nem abre a tela de pausa', function () {
    ['company' => $company, 'branch' => $branch, 'coxinha' => $coxinha] = pauseContext();
    $admin = staffOf($company, 'company_admin');

    Livewire::actingAs($admin)->test(RolesIndex::class)
        ->set('name', 'Balcão')
        ->set('selectedPermissions', ['products.pause'])
        ->call('save')
        ->assertHasNoErrors();

    $counter = staffOf($company, 'balcao');

    $this->actingAs($counter)->get(route('admin.dashboard'))
        ->assertOk()
        ->assertDontSee('href="'.route('admin.products.pauses').'"', false);

    $this->actingAs($counter)->get(route('admin.products.pauses'))->assertForbidden();
    Livewire::actingAs($counter)->test(Pauses::class)->assertForbidden();
    expect(pivotOf($branch, $coxinha)->paused_at)->toBeNull();
});

test('bar sem a permissão não vê nem abre a tela de pausa', function () {
    ['company' => $company, 'branch' => $branch] = pauseContext();

    // Super admin tirou a permissão do Bar: quem entra no papel depois não pausa.
    DB::table('role_permissions')
        ->where('role_id', Role::whereNull('company_id')->where('slug', 'bar')->value('id'))
        ->where('permission_id', DB::table('permissions')->where('name', 'products.pause')->value('id'))
        ->delete();
    $plain = staffOf($company, 'bar', $branch);

    $this->actingAs($plain)->get(route('admin.orders.index'))
        ->assertOk()
        ->assertDontSee('href="'.route('admin.products.pauses').'"', false);
    $this->actingAs($plain)->get(route('admin.products.pauses'))->assertForbidden();
});

test('gerente, garçom e super admin não montam a tela de pausa', function (string $role) {
    ['company' => $company, 'branch' => $branch] = pauseContext();
    $user = staffOf($company, $role, $branch);
    if ($role === 'super_admin') {
        $user->update(['is_super_admin' => true]);
    }

    Livewire::actingAs($user)->test(Pauses::class)->assertForbidden();
})->with(['branch_manager', 'garcom', 'super_admin']);

test('cópia de cardápio não leva a pausa para a filial nova', function () {
    ['company' => $company, 'branch' => $branch, 'coxinha' => $coxinha] = pauseContext();
    app(StockService::class)->pause($branch, $coxinha, staffOf($company, 'caixa', $branch));

    $target = Branch::create(['company_id' => $company->id, 'name' => 'Nova', 'active' => true]);
    app(BranchMenuCopier::class)->copy($branch, $target);

    $copied = pivotOf($target, $coxinha);
    expect((bool) $copied->available)->toBeTrue()
        ->and($copied->paused_at)->toBeNull();
});
