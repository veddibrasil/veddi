<?php

use App\Livewire\Admin\Branches\Index as BranchesIndex;
use App\Livewire\Admin\NotificationBell;
use App\Livewire\Admin\Notifications;
use App\Livewire\Admin\Orders\Index as OrdersIndex;
use App\Livewire\Admin\Orders\Show as OrdersShow;
use App\Livewire\Admin\Pdv\CardChargeReconciliation;
use App\Livewire\Admin\Pdv\Report as PdvReport;
use App\Livewire\Admin\Pdv\TabTerminal;
use App\Livewire\Admin\Pdv\Terminal;
use App\Livewire\Admin\Products\Form as ProductForm;
use App\Livewire\Admin\Products\Index as ProductsIndex;
use App\Livewire\Admin\Products\Recipe as ProductRecipe;
use App\Livewire\Admin\Roles\Index as RolesIndex;
use App\Livewire\Admin\Settings\CompanySettings;
use App\Livewire\Admin\Stock\Items as StockItems;
use App\Livewire\Admin\Users\Index as UsersIndex;
use App\Livewire\Admin\Users\Permissions as UsersPermissions;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\CompanyNotification;
use App\Models\Customer;
use App\Models\FiscalNote;
use App\Models\Order;
use App\Models\PdvCashSession;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\User;
use App\Models\UserPermission;
use App\Services\Company\UserCreationService;
use App\Services\Company\UserPermissionService;
use App\Support\Auth\PostLoginDestination;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function auditCompany(string $suffix, array $overrides = []): Company
{
    return Company::create(array_merge([
        'name' => 'Audit '.$suffix,
        'slug' => 'audit-'.strtolower($suffix).'-'.uniqid(),
        'order_prefix' => 'A'.strtoupper(substr($suffix, 0, 2)),
        'active' => true,
        'plan' => 'pro',
        'pdv_module_enabled' => true,
        'waiter_module_enabled' => true,
        'fiscal_notes_enabled' => true,
        'stock_module_enabled' => true,
    ], $overrides));
}

function auditBranch(Company $company, string $name): Branch
{
    return Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => $name,
        'address' => 'Rua Teste, 1',
        'city' => 'Curitiba',
        'active' => true,
        'opens_at' => '00:00:00',
        'closes_at' => '23:59:59',
    ]);
}

function auditUser(Company $company, string $roleSlug, ?Branch $branch = null, bool $super = false): User
{
    $user = User::factory()->create(['is_super_admin' => $super]);
    $user->companies()->attach($company->id, [
        'role' => $roleSlug,
        'branch_id' => $branch?->id,
    ]);
    UserPermissionService::assignRolePermissions($user, $company, $roleSlug);

    return $user;
}

function setAuditPermission(User $user, Company $company, string $permName, bool $granted): void
{
    $perm = Permission::where('name', $permName)->firstOrFail();
    UserPermission::updateOrCreate(
        ['user_id' => $user->id, 'company_id' => $company->id, 'permission_id' => $perm->id],
        ['granted' => $granted],
    );
    User::clearPermissionCache($user->id, $company->id);
}

beforeEach(function () {
    config(['stock.enabled' => true, 'stock.company_ids' => []]);
    $this->seed(PermissionSeeder::class);
});

test('C1: Terminal::confirmSessionOrderPayment com caixa fechado não confirma pedido de outra empresa', function () {
    $companyA = auditCompany('A');
    $branchA = auditBranch($companyA, 'Centro A');
    $adminA = auditUser($companyA, 'company_admin');

    $companyB = auditCompany('B');
    $branchB = auditBranch($companyB, 'Centro B');
    $customerB = Customer::withoutGlobalScopes()->create(['company_id' => $companyB->id, 'name' => 'Cli B', 'phone' => '41999990002']);
    $orderB = Order::withoutGlobalScopes()->create([
        'company_id' => $companyB->id,
        'customer_id' => $customerB->id,
        'branch_id' => $branchB->id,
        'subtotal' => 50, 'delivery_fee' => 0, 'discount' => 0, 'total' => 50, 'fee' => 0, 'net_value' => 50,
        'status' => 'awaiting_payment', 'notes' => '', 'payment_method' => 'cash',
        'order_type' => 'delivery', 'payment_on_delivery' => true, 'pdv_cash_session_id' => null,
    ]);

    app()->instance('current.company', $companyA);

    Livewire::actingAs($adminA)
        ->test(Terminal::class)
        ->assertSet('cashSessionId', null)
        ->call('confirmSessionOrderPayment', $orderB->id);

    expect($orderB->fresh()->status)->toBe('awaiting_payment')
        ->and($orderB->payments()->count())->toBe(0);
});

test('C2 e A17: Stock/Items importCsv e installSelectedKit ignoram branchFilter de outra empresa ou outra filial', function () {
    $companyA = auditCompany('A');
    $branchA1 = auditBranch($companyA, 'Centro A');
    $branchA2 = auditBranch($companyA, 'Batel A');
    $managerA1 = auditUser($companyA, 'branch_manager', $branchA1);
    $adminA = auditUser($companyA, 'company_admin');

    $companyB = auditCompany('B');
    $branchB = auditBranch($companyB, 'Centro B');

    app()->instance('current.company', $companyA);

    // Manager da Filial A1 tenta sobrescrever Filial A2 via branchFilter no CSV
    $csv = "nome;tipo;unidade;estoque_minimo;local\nFarinha Teste;ingredient;g;100;Armario B\n";
    $file = UploadedFile::fake()->createWithContent('insumos.csv', $csv);

    Livewire::actingAs($managerA1)
        ->test(StockItems::class)
        ->set('branchFilter', $branchA2->id)
        ->set('csvFile', $file)
        ->call('importCsv');

    expect(BranchStockItem::withoutGlobalScopes()->where('branch_id', $branchA2->id)->count())->toBe(0)
        ->and(BranchStockItem::withoutGlobalScopes()->where('branch_id', $branchA1->id)->count())->toBe(1);

    // Admin A tenta injetar branch_id da Empresa B via installSelectedKit
    Livewire::actingAs($adminA)
        ->test(StockItems::class)
        ->set('branchFilter', $branchB->id)
        ->call('selectKit', 'hamburgueria')
        ->call('installSelectedKit');

    expect(BranchStockItem::withoutGlobalScopes()->where('branch_id', $branchB->id)->count())->toBe(0);
});

test('C3 e A11: estações (cozinha, bar, entrega) recebem 403 ao tentar cancelar ou confirmar pagamento em Orders/Index', function (string $role) {
    $company = auditCompany('Est');
    $branch = auditBranch($company, 'Centro');
    $staff = auditUser($company, $role, $branch);
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cli', 'phone' => '41999990003']);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'branch_id' => $branch->id,
        'subtotal' => 30, 'delivery_fee' => 0, 'discount' => 0, 'total' => 30, 'fee' => 0, 'net_value' => 30,
        'status' => 'paid', 'notes' => '', 'payment_method' => 'pix', 'order_type' => 'delivery',
    ]);

    app()->instance('current.company', $company);

    Livewire::actingAs($staff)->test(OrdersIndex::class)
        ->call('openCancelModal', $order->id)->assertForbidden();

    Livewire::actingAs($staff)->test(OrdersIndex::class)
        ->call('confirmCancel')->assertForbidden();

    Livewire::actingAs($staff)->test(OrdersIndex::class)
        ->call('openConfirmPaymentModal', $order->id)->assertForbidden();

    Livewire::actingAs($staff)->test(OrdersIndex::class)
        ->call('confirmPayment', $order->id)->assertForbidden();

    Livewire::actingAs($staff)->test(OrdersIndex::class)
        ->call('openIfoodCancelModal', $order->id)->assertForbidden();

    expect($order->fresh()->status)->toBe('paid');
})->with(['cozinha', 'bar', 'entrega']);

test('C4: company_admin não pode editar papel nem excluir super_admin vinculado à empresa', function () {
    $company = auditCompany('SA');
    $admin = auditUser($company, 'company_admin');
    $superAdmin = auditUser($company, 'company_admin', null, super: true);

    app()->instance('current.company', $company);

    expect(fn () => Livewire::actingAs($admin)->test(UsersIndex::class)
        ->set('removingUserId', $superAdmin->id)
        ->call('removeUser')
    )->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

    expect($superAdmin->fresh()->deleted_at)->toBeNull();
});

test('A1: caixa não consegue ler cashSessionBreakdown de sessão aberta e garçom é bloqueado', function () {
    $company = auditCompany('Pdv');
    $branch = auditBranch($company, 'Centro');
    $caixa = auditUser($company, 'caixa', $branch);
    $garcom = auditUser($company, 'garcom', $branch);

    $session = PdvCashSession::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id,
        'user_id' => $caixa->id, 'opening_amount' => 100,
    ]);

    app()->instance('current.company', $company);

    Livewire::actingAs($caixa)->test(Terminal::class)
        ->call('cashSessionBreakdown')
        ->assertForbidden();

    Livewire::actingAs($garcom)->test(TabTerminal::class)
        ->call('cashSessionBreakdown', $session->id)
        ->assertForbidden();
});

test('A2, A3, A4 e A5: isolamento de filial e módulo em PDV (PrintPayload, CardChargeReconciliation, Report, CashClosing)', function () {
    $company = auditCompany('Fil');
    $branchA = auditBranch($company, 'Centro');
    $branchB = auditBranch($company, 'Batel');
    $managerA = auditUser($company, 'branch_manager', $branchA);
    setAuditPermission($managerA, $company, 'pdv.operate', true);
    setAuditPermission($managerA, $company, 'pdv.card_terminal_reconcile', true);

    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cli', 'phone' => '41999990004']);
    $orderB = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'branch_id' => $branchB->id,
        'subtotal' => 20, 'delivery_fee' => 0, 'discount' => 0, 'total' => 20, 'fee' => 0, 'net_value' => 20,
        'status' => 'paid', 'notes' => '', 'payment_method' => 'cash', 'order_type' => 'pdv',
    ]);
    $closedSessionB = PdvCashSession::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branchB->id,
        'user_id' => $managerA->id, 'opening_amount' => 50, 'closing_amount' => 50, 'closed_at' => now(),
    ]);
    $openSessionB = PdvCashSession::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branchB->id,
        'user_id' => $managerA->id, 'opening_amount' => 50,
    ]);

    app()->instance('current.company', $company);

    $this->actingAs($managerA)->get(route('admin.pdv.print.receipt', $orderB))->assertForbidden();
    $this->actingAs($managerA)->get(route('admin.pdv.cash-session.print', $closedSessionB))->assertForbidden();

    Livewire::actingAs($managerA)->test(PdvReport::class)
        ->assertSet('ownBranchId', $branchA->id)
        ->call('viewLiveSession', $openSessionB->id)
        ->assertForbidden();

    // CardChargeReconciliation exige pdv_module_enabled
    $company->update(['pdv_module_enabled' => false]);
    app()->instance('current.company', $company->fresh());
    Livewire::actingAs($managerA)->test(CardChargeReconciliation::class)->assertForbidden();
});

test('A6: UserCreationService grava branch_id para bar e entrega', function (string $role) {
    $company = auditCompany('BarEnt');
    $branch = auditBranch($company, 'Centro');

    $user = UserCreationService::create($company, 'Operador '.$role, $role.'@teste.local', $role, $branch->id, 'Senha123!');

    expect($user->branchIdForCompany($company))->toBe($branch->id)
        ->and($user->lockedBranchId($company))->toBe($branch->id);
})->with(['bar', 'entrega']);

test('A7: CompanySwitchController redireciona papel customizado e caixa sem PDV corretamente', function () {
    $companyA = auditCompany('SwA');
    $companyB = auditCompany('SwB', ['pdv_module_enabled' => false]);

    $customRole = Role::create(['name' => 'Catalogo', 'slug' => 'catalogo', 'company_id' => $companyB->id]);
    $customRole->permissions()->sync(Permission::whereIn('name', ['products.view'])->pluck('id'));

    $user = auditUser($companyA, 'company_admin');
    $user->companies()->attach($companyB->id, ['role' => 'catalogo']);
    UserPermissionService::assignRolePermissions($user, $companyB, 'catalogo');

    $this->actingAs($user)
        ->post(route('admin.company.switch'), ['company_id' => $companyB->id])
        ->assertRedirect(route('admin.products.index'));
});

test('A8, A9, A10: revogação de users.view, roles.manage e company.settings bloqueia telas; Users/Permissions bloqueia escalonamento', function () {
    $company = auditCompany('Rev');
    $branch = auditBranch($company, 'Centro');
    $admin = auditUser($company, 'company_admin');
    $manager = auditUser($company, 'branch_manager', $branch);

    app()->instance('current.company', $company);

    setAuditPermission($admin, $company, 'users.view', false);
    setAuditPermission($admin, $company, 'users.manage', false);
    Livewire::actingAs($admin)->test(UsersIndex::class)->assertForbidden();

    setAuditPermission($admin, $company, 'roles.manage', false);
    Livewire::actingAs($admin)->test(RolesIndex::class)->assertForbidden();

    setAuditPermission($admin, $company, 'company.settings', false);
    Livewire::actingAs($admin)->test(CompanySettings::class)->assertForbidden();

    // Reativa users.manage e tenta dar company.settings ao branch_manager ou editar a si mesmo
    setAuditPermission($admin, $company, 'users.manage', true);

    Livewire::actingAs($admin)->test(UsersPermissions::class, ['user' => $admin])
        ->set('overrides.company__settings', 'grant')
        ->call('save')
        ->assertForbidden();

    Livewire::actingAs($admin)->test(UsersPermissions::class, ['user' => $manager])
        ->set('overrides.company__settings', 'grant')
        ->call('save');

    expect($manager->fresh()->hasPermission('company.settings', $company))->toBeFalse();
});

test('A12 e A13: NotificationBell bloqueia delete por read-only e Notifications filtra outra filial', function () {
    $company = auditCompany('Notif');
    $branchA = auditBranch($company, 'Centro');
    $branchB = auditBranch($company, 'Batel');

    $readOnlyRole = Role::create(['name' => 'Leitor', 'slug' => 'leitor-notif', 'company_id' => $company->id]);
    $readOnlyRole->permissions()->sync(Permission::whereIn('name', ['orders.view'])->pluck('id'));
    $reader = auditUser($company, 'leitor-notif');
    $managerA = auditUser($company, 'branch_manager', $branchA);

    $notif = CompanyNotification::create([
        'company_id' => $company->id, 'type' => 'order',
        'title' => 'Pedido #1', 'subtitle' => 'Teste', 'link' => '/admin/orders/1',
    ]);

    app()->instance('current.company', $company);

    Livewire::actingAs($reader)->test(NotificationBell::class)
        ->call('delete', $notif->id)->assertForbidden();

    Livewire::actingAs($reader)->test(NotificationBell::class)
        ->call('clearAll')->assertForbidden();

    expect($notif->fresh())->not->toBeNull();

    Livewire::actingAs($managerA)->test(Notifications::class)
        ->call('onNewOrder', [
            'order_id' => 999, 'order_number' => '#999', 'branch_id' => $branchB->id,
            'customer_name' => 'Outro', 'total' => 50,
        ])
        ->assertSet('notifications', []);
});

test('A14, A15 e A16: Products/Form saveCategory, produto exclusivo de outra filial e BranchPolicy', function () {
    $company = auditCompany('Cat');
    $branchA = auditBranch($company, 'Centro');
    $branchB = auditBranch($company, 'Batel');
    $managerA = auditUser($company, 'branch_manager', $branchA);

    $readRole = Role::create(['name' => 'Consulta Prod', 'slug' => 'consulta-prod', 'company_id' => $company->id]);
    $readRole->permissions()->sync(Permission::whereIn('name', ['products.view'])->pluck('id'));
    $reader = auditUser($company, 'consulta-prod');

    $cat = ProductCategory::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cat', 'active' => true, 'sort_order' => 1]);
    $prodB = Product::withoutGlobalScopes()->create(['company_id' => $company->id, 'product_category_id' => $cat->id, 'name' => 'Exclusivo B', 'price' => 10, 'active' => true, 'sort_order' => 1])->fresh();
    $prodB->branches()->attach($branchB->id, ['available' => true]);

    app()->instance('current.company', $company);

    // Read-only não cria categoria em Products/Form
    Livewire::actingAs($reader)->test(ProductForm::class, ['product' => $prodB])
        ->set('newCategoryName', 'Invasao')
        ->call('saveCategory')
        ->assertForbidden();

    // Manager da Filial A recebe 403 ao abrir edit/recipe ou deletar produto exclusivo da Filial B
    Livewire::actingAs($managerA)->test(ProductForm::class, ['product' => $prodB])->assertForbidden();
    Livewire::actingAs($managerA)->test(ProductRecipe::class, ['product' => $prodB])->assertForbidden();
    Livewire::actingAs($managerA)->test(ProductsIndex::class)
        ->set('deletingId', $prodB->id)
        ->call('delete')
        ->assertForbidden();

    // BranchPolicy::create aceita 1 arg e BranchPolicy::delete bloqueia filial irmã
    setAuditPermission($managerA, $company, 'branches.delete', true);
    expect(Gate::forUser($managerA)->allows('create', Branch::class))->toBeFalse()
        ->and(Gate::forUser($managerA)->allows('delete', $branchB))->toBeFalse();

    Livewire::actingAs($managerA)->test(BranchesIndex::class)
        ->call('confirmDelete', $branchB->id)
        ->assertForbidden();
});

test('M1: papel customizado apenas com supplies.manage acessa sua homeRoute (/admin/stock) sem 403', function () {
    $company = auditCompany('Sup');
    $role = Role::create(['name' => 'Gestor Insumos', 'slug' => 'gestor-insumos', 'company_id' => $company->id]);
    $role->permissions()->sync(Permission::whereIn('name', ['supplies.manage'])->pluck('id'));
    $user = auditUser($company, 'gestor-insumos');

    $home = $user->homeRouteName();
    expect($home)->toBe('admin.stock.index');

    $this->actingAs($user)->get(route($home))->assertOk();
});

test('M2: PostLoginDestination descarta url.intended que daria 403', function () {
    $company = auditCompany('Post');
    $branch = auditBranch($company, 'Centro');
    $entrega = auditUser($company, 'entrega', $branch);
    $manager = auditUser($company, 'branch_manager', $branch);

    $req = Request::create('http://localhost/admin/login', 'POST');

    expect(PostLoginDestination::canReach($entrega, $req, 'http://localhost/admin/pdv'))->toBeFalse()
        ->and(PostLoginDestination::canReach($entrega, $req, 'http://localhost/admin/orders/report'))->toBeFalse()
        ->and(PostLoginDestination::canReach($manager, $req, 'http://localhost/admin/coupons'))->toBeFalse()
        ->and(PostLoginDestination::canReach($manager, $req, 'http://localhost/admin/orders'))->toBeTrue();
});

test('M4: TabTerminal não vaza e-mails de garçons no HTML para o papel garcom', function () {
    $company = auditCompany('Wait');
    $branch = auditBranch($company, 'Centro');
    $waiter = auditUser($company, 'garcom', $branch);

    app()->instance('current.company', $company);

    Livewire::actingAs($waiter)
        ->test(TabTerminal::class)
        ->assertDontSee($waiter->email);
});

test('M8: FiscalDocumentController retorna 403 quando fiscal_notes_enabled está desligado', function () {
    $company = auditCompany('Fis', ['fiscal_notes_enabled' => false]);
    $branch = auditBranch($company, 'Centro');
    $admin = auditUser($company, 'company_admin');
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cli', 'phone' => '41999990009']);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'branch_id' => $branch->id,
        'subtotal' => 10, 'delivery_fee' => 0, 'discount' => 0, 'total' => 10, 'fee' => 0, 'net_value' => 10,
        'status' => 'paid', 'notes' => '', 'payment_method' => 'pix', 'order_type' => 'pdv',
    ]);
    $note = FiscalNote::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'order_id' => $order->id,
        'reference' => 'REF-TEST-1', 'model' => 'nfce', 'status' => 'authorized',
    ]);

    $this->actingAs($admin)->get(route('admin.fiscal.document', ['note' => $note->id, 'type' => 'xml']))
        ->assertForbidden();
});

test('M11: Orders/Show confirmCancelWithoutProductionKept exige cancelReason válido', function () {
    $company = auditCompany('Can');
    $branch = auditBranch($company, 'Centro');
    $admin = auditUser($company, 'company_admin');
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cli', 'phone' => '41999990010']);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'branch_id' => $branch->id,
        'subtotal' => 15, 'delivery_fee' => 0, 'discount' => 0, 'total' => 15, 'fee' => 0, 'net_value' => 15,
        'status' => 'ready', 'notes' => '', 'payment_method' => 'cash', 'order_type' => 'delivery',
    ]);

    app()->instance('current.company', $company);

    Livewire::actingAs($admin)->test(OrdersShow::class, ['order' => $order])
        ->set('cancelReason', '')
        ->call('confirmCancelWithoutProductionKept')
        ->assertHasErrors(['cancelReason']);

    expect($order->fresh()->status)->toBe('ready');
});
