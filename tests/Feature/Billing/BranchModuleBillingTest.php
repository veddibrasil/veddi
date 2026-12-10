<?php

use App\Contracts\AsaasServiceInterface;
use App\Livewire\Admin\Branches\Form as BranchForm;
use App\Livewire\Admin\Pdv\Terminal;
use App\Livewire\Admin\Settings\BillingSettings;
use App\Livewire\SuperAdmin\Companies\Form;
use App\Models\Branch;
use App\Models\BranchModule;
use App\Models\Company;
use App\Models\User;
use App\Services\Company\AddonModulePricing;
use App\Services\Company\BranchModuleService;
use App\Services\Company\UserPermissionService;
use App\Services\Kiosk\QueueBoard;
use App\Support\Modules\ModuleAccess;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Tests\TestCase::$mirrorCompanyModules = false;
});

/**
 * @return array{0: Company, 1: Branch, 2: Branch}
 */
function branchModuleCompany(array $attributes = []): array
{
    $company = Company::create(array_merge([
        'name' => 'Empresa Filiais',
        'slug' => 'empresa-filiais-'.uniqid(),
        'order_prefix' => strtoupper(substr(uniqid(), -4)),
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'pro',
    ], $attributes));

    $branches = collect(['Matriz', 'Centro'])->map(fn (string $name) => Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => $name, 'active' => true,
    ]));

    return [$company, $branches[0], $branches[1]];
}

function enableModule(Branch $branch, string $module, bool $complimentary = false): void
{
    app(BranchModuleService::class)->enable($branch, $module, $complimentary);
}

test('cada filial com o módulo paga o seu', function () {
    [$company, $first, $second] = branchModuleCompany();
    enableModule($first, 'pdv');
    enableModule($second, 'pdv');

    $extra = AddonModulePricing::extraFor($company->fresh());

    expect($extra['amount'])->toBe(198.0)
        ->and($extra['description'])->toContain('Módulo PDV x 2');
});

test('cortesia libera o acesso sem cobrar', function () {
    [$company, $first, $second] = branchModuleCompany();
    enableModule($first, 'fiscal');
    enableModule($second, 'fiscal', complimentary: true);

    expect(AddonModulePricing::extraFor($company->fresh())['amount'])->toBe(149.0)
        ->and($second->hasModule('fiscal'))->toBeTrue();
});

test('estoque é grátis só na filial com PDV e Fiscal', function () {
    [$company, $first, $second] = branchModuleCompany();
    enableModule($first, 'pdv');
    enableModule($first, 'fiscal');
    enableModule($first, 'stock');
    enableModule($second, 'stock');

    expect(AddonModulePricing::extraFor($company->fresh())['amount'])->toBe(99.0 + 149.0 + 49.0);
});

test('garçom exige o PDV na mesma filial', function () {
    [, $first, $second] = branchModuleCompany();
    enableModule($first, 'pdv');

    expect(fn () => enableModule($second, 'waiter'))->toThrow(InvalidArgumentException::class);
});

test('desligar o PDV da filial leva o garçom e não mexe na outra filial', function () {
    [$company, $first, $second] = branchModuleCompany();
    enableModule($first, 'pdv');
    enableModule($first, 'waiter');
    enableModule($second, 'pdv');

    app(BranchModuleService::class)->disable($first, 'pdv');

    expect(app(ModuleAccess::class)->modulesOf($first->id))->toBe([])
        ->and($second->hasModule('pdv'))->toBeTrue()
        ->and($company->fresh()->pdv_module_enabled)->toBeTrue()
        ->and($company->fresh()->waiter_module_enabled)->toBeFalse();
});

test('cancelar a linha cobrada promove a cortesia do mesmo módulo e o total não muda', function () {
    [$company, $first, $second] = branchModuleCompany();
    enableModule($first, 'pdv');
    enableModule($second, 'pdv', complimentary: true);
    $before = AddonModulePricing::extraFor($company->fresh())['amount'];

    $service = app(BranchModuleService::class);
    $service->disable($first, 'pdv', promote: true);

    expect(AddonModulePricing::extraFor($company->fresh())['amount'])->toBe($before)
        ->and(app(ModuleAccess::class)->modulesOf($second->id))->toBe(['pdv' => false]);
});

test('desativar a filial tira os módulos dela da cobrança', function () {
    [$company, $first, $second] = branchModuleCompany();
    enableModule($first, 'pdv');
    enableModule($second, 'fiscal');

    $second->update(['active' => false]);

    expect(BranchModule::withoutGlobalScopes()->where('branch_id', $second->id)->count())->toBe(0)
        ->and($company->fresh()->fiscal_notes_enabled)->toBeFalse()
        ->and(AddonModulePricing::extraFor($company->fresh())['amount'])->toBe(99.0);
});

test('a migration de filiais preserva a mensalidade de quem já tinha módulos', function () {
    [$company, $first, $second] = branchModuleCompany();
    // Estado anterior ao deploy: só as colunas da empresa, sem linha por filial.
    $company->update(['pdv_module_enabled' => true, 'fiscal_notes_enabled' => true]);
    BranchModule::withoutGlobalScopes()->delete();

    $migration = require database_path('migrations/2026_12_12_000001_create_branch_modules_table.php');
    $migration->down();
    $migration->up();
    app(ModuleAccess::class)->flush();

    expect(AddonModulePricing::extraFor($company->fresh())['amount'])->toBe(99.0 + 149.0)
        ->and(app(ModuleAccess::class)->modulesOf($first->id))->toEqual(['pdv' => false, 'fiscal' => false])
        ->and(app(ModuleAccess::class)->modulesOf($second->id))->toEqual(['pdv' => true, 'fiscal' => true]);
});

test('super admin grava a grade por filial, com cortesia, e ignora filial de outra empresa', function () {
    [$company, $first, $second] = branchModuleCompany();
    [, $foreign] = branchModuleCompany();
    $superAdmin = User::factory()->create(['is_super_admin' => true]);

    Livewire::actingAs($superAdmin)
        ->test(Form::class, ['company' => $company->refresh()])
        ->set("branchModules.{$first->id}.pdv", 'paid')
        ->set("branchModules.{$second->id}.pdv", 'complimentary')
        ->set("branchModules.{$foreign->id}.pdv", 'paid')
        ->assertSee('R$ 218,00') // Pro 119 + um PDV cobrado
        ->call('save')
        ->assertHasNoErrors();

    $access = app(ModuleAccess::class);
    $access->flush();

    expect($access->modulesOf($first->id))->toBe(['pdv' => false])
        ->and($access->modulesOf($second->id))->toBe(['pdv' => true])
        ->and($access->modulesOf($foreign->id))->toBe([])
        ->and($company->fresh()->pdv_module_enabled)->toBeTrue();
});

test('super admin não grava garçom sem PDV na filial', function () {
    [$company, $first] = branchModuleCompany();
    $superAdmin = User::factory()->create(['is_super_admin' => true]);

    Livewire::actingAs($superAdmin)
        ->test(Form::class, ['company' => $company->refresh()])
        ->set("branchModules.{$first->id}.waiter", 'paid')
        ->call('save')
        ->assertHasErrors("branchModules.{$first->id}.waiter");

    expect(BranchModule::withoutGlobalScopes()->count())->toBe(0);
});

test('PDV só abre na filial com o módulo', function () {
    [$company, $first, $second] = branchModuleCompany();
    enableModule($first, 'pdv');
    app()->instance('current.company', $company->fresh());

    $caixaCom = User::factory()->create();
    $caixaCom->companies()->attach($company->id, ['role' => 'caixa', 'branch_id' => $first->id]);
    UserPermissionService::assignRolePermissions($caixaCom, $company->fresh(), 'caixa');

    $caixaSem = User::factory()->create();
    $caixaSem->companies()->attach($company->id, ['role' => 'caixa', 'branch_id' => $second->id]);
    UserPermissionService::assignRolePermissions($caixaSem, $company->fresh(), 'caixa');

    Livewire::actingAs($caixaCom)->test(Terminal::class)->assertOk()->assertSet('selectedBranchId', $first->id);
    Livewire::actingAs($caixaSem)->test(Terminal::class)->assertForbidden();

    expect($caixaCom->homeRouteName())->toBe('admin.pdv')
        ->and($caixaSem->homeRouteName())->not->toBe('admin.pdv');
});

test('operador sem filial fixa não troca o PDV para uma filial sem o módulo', function () {
    [$company, $first, $second] = branchModuleCompany();
    enableModule($first, 'pdv');
    app()->instance('current.company', $company->fresh());

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($admin, $company->fresh(), 'company_admin');
    UserPermissionService::grantPdvPermissions($company->fresh());

    Livewire::actingAs($admin)->test(Terminal::class)->assertOk()
        ->assertSet('selectedBranchId', $first->id)
        ->set('selectedBranchId', $second->id)
        ->assertForbidden();
});

test('totem de filial sem o módulo não atende', function () {
    [$company, $first, $second] = branchModuleCompany();
    enableModule($first, 'kiosk');

    $board = app(QueueBoard::class);
    $first->forceFill(['queue_display_token' => QueueBoard::newToken()])->save();
    $second->forceFill(['queue_display_token' => QueueBoard::newToken()])->save();

    expect($board->resolve($first->queue_display_token))->not->toBeNull()
        ->and($board->resolve($second->queue_display_token))->toBeNull();
});

test('estoque e fiscal listam só as filiais com o módulo', function () {
    [$company, $first, $second] = branchModuleCompany();
    enableModule($first, 'fiscal');
    enableModule($second, 'stock');

    $names = fn (string $module) => Branch::withModule($module)->withoutGlobalScopes()
        ->where('company_id', $company->id)->orderBy('id')->pluck('id')->all();

    expect($names('fiscal'))->toBe([$first->id])
        ->and($names('stock'))->toBe([$second->id]);
});

test('faturamento recusa filial de outra empresa', function () {
    [$company] = branchModuleCompany();
    [, $foreign] = branchModuleCompany();
    app()->instance('current.company', $company->fresh());

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)->test(BillingSettings::class)
        ->call('confirmModuleActivation', 'pdv', $foreign->id);
})->throws(ModelNotFoundException::class);

test('desativar filial com módulo cobrado pede confirmação antes de mexer na assinatura', function () {
    [$company, $first, $second] = branchModuleCompany([
        'asaas_customer_id' => 'cus_filiais',
        'asaas_subscription_id' => 'sub_filiais',
        'setup_fee_paid_at' => now()->subMonth(),
    ]);
    enableModule($first, 'pdv');
    enableModule($second, 'pdv');
    app()->instance('current.company', $company->fresh());

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($admin, $company->fresh(), 'company_admin');

    $this->mock(AsaasServiceInterface::class, fn ($mock) => $mock->shouldNotReceive('getSubscription', 'updateSubscriptionValue'));

    $form = Livewire::actingAs($admin)->test(BranchForm::class, ['branch' => $second])
        ->set('address', 'Rua B, 2')
        ->set('city', 'Maringá')
        ->set('state', 'PR')
        ->set('cep', '87000-000')
        ->set('active', false)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('A mensalidade vai mudar');

    expect($form->get('deactivationQuote'))->toBe(['current_total' => 317.0, 'monthly_total' => 218.0])
        ->and($second->fresh()->active)->toBeTrue();

    $form->call('cancelDeactivation')->assertSet('active', true)->assertSet('deactivationQuote', null);
});

test('com cancelamento agendado não abre o modal de ativação de módulo', function () {
    [$company, $first] = branchModuleCompany([
        'asaas_customer_id' => 'cus_filiais',
        'setup_fee_paid_at' => now()->subMonth(),
        'cancels_at' => now()->addWeeks(3),
    ]);
    app()->instance('current.company', $company->fresh());

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)->test(BillingSettings::class)
        ->call('confirmModuleActivation', 'pdv', $first->id)
        ->assertSet('confirmingModuleActivation', false)
        ->assertSee('Desfaça o cancelamento antes de contratar módulos.');
});
