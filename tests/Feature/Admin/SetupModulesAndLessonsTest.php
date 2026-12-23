<?php

use App\Livewire\Admin\Setup\Wizard;
use App\Livewire\Admin\SetupChecklist;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DeliveryDriver;
use App\Models\FinanceAccount;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\Company\BranchModuleService;
use App\Services\Company\SetupProgress;
use App\Services\Company\UserPermissionService;
use App\Support\Setup\SetupLessons;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'stock.enabled' => true,
        'stock.company_ids' => [],
        'delivery.enabled' => true,
        'delivery.company_ids' => [],
        'finance.enabled' => true,
        'finance.company_ids' => [],
    ]);
});

function setupReadyCompany(array $modules = []): array
{
    $company = Company::create([
        'name' => 'Restaurante Guia',
        'slug' => 'restaurante-guia-'.uniqid(),
        'order_prefix' => 'GUI',
        'plan' => 'veddi',
        'status' => 'ACTIVE',
        'active' => true,
        'email' => 'vindi@restauranteguia.com',
    ]);
    $company->forceFill(['setup_state' => ['redirect' => false, 'completed_at' => now()->toDateTimeString()]])->save();

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Matriz',
        'phone' => '(11) 99999-9999',
        'address' => 'Av Paulista',
        'number' => '100',
        'neighborhood' => 'Bela Vista',
        'city' => 'São Paulo',
        'state' => 'SP',
        'cep' => '01310-000',
        'active' => true,
        'offers_delivery' => false,
        'requires_delivery_config' => false,
        'business_hours' => ['monday' => ['open' => '09:00', 'close' => '22:00', 'closed' => false]],
        'payment_methods' => ['chat' => ['delivery' => ['cash'], 'pickup' => ['cash']]],
    ]);

    $category = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Lanches',
        'active' => true,
    ]);

    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'X-Burguer',
        'price' => 25.00,
        'active' => true,
        'available_in_delivery' => true,
    ]);
    $product->branches()->attach($branch->id);

    $admin = User::factory()->create();
    $company->users()->attach($admin->id, ['role' => 'company_admin', 'branch_id' => null]);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    if ($modules !== []) {
        app(BranchModuleService::class)->applySelection(
            $company,
            [$branch->id => array_fill_keys($modules, 'paid')],
        );
        $company->refresh();
    }

    return [$company, $branch, $admin];
}

test('Primeiros Passos inclui passos de configuração e ensino somente dos módulos adquiridos (incluindo entregas e financeiro)', function () {
    [$company, $branch, $admin] = setupReadyCompany(['delivery', 'finance']);

    $steps = app(SetupProgress::class)->steps($company, $branch);

    expect($steps)->toHaveKeys(['entregas', 'financeiro'])
        ->and($steps)->not->toHaveKeys(['pdv', 'garcom', 'fiscal', 'totem', 'estoque'])
        ->and($steps['entregas']['done'])->toBeFalse()
        ->and($steps['financeiro']['done'])->toBeFalse();

    $this->actingAs($admin);
    app()->instance('current.company', $company);

    // Passo Entregas: mostra aula com vídeo despacho.mp4 e embute Dispatch.
    Livewire::withQueryParams(['passo' => 'entregas', 'filial' => $branch->id])
        ->test(Wizard::class)
        ->assertSet('step', 'entregas')
        ->assertSee('Aprenda a usar: Como operar o Despacho e App dos Entregadores')
        ->assertSee('despacho.mp4')
        ->assertSee('Cadastrar ao menos um entregador ativo');

    // Passo Financeiro: mostra aula com vídeo financeiro.mp4 e sub-abas Contas e Taxas.
    Livewire::withQueryParams(['passo' => 'financeiro', 'filial' => $branch->id])
        ->test(Wizard::class)
        ->assertSet('step', 'financeiro')
        ->assertSee('Aprenda a usar: Como usar o Financeiro')
        ->assertSee('financeiro.mp4')
        ->assertSee('Contas bancárias')
        ->assertSee('Taxas e marketplaces');

    // Sub-aba Taxas também renderiza embutida sem erro.
    Livewire::withQueryParams(['passo' => 'financeiro', 'filial' => $branch->id, 'sub' => 'taxas'])
        ->test(Wizard::class)
        ->assertSee('Taxas da maquininha');
});

test('concluir configuração de entregas e financeiro respeita isolamento multi-tenant', function () {
    [$companyA, $branchA] = setupReadyCompany(['delivery', 'finance']);
    [$companyB, $branchB] = setupReadyCompany(['delivery', 'finance']);

    // Dados cadastrados na empresa B não concluem os passos da empresa A.
    DeliveryDriver::withoutGlobalScopes()->create([
        'company_id' => $companyB->id,
        'branch_id' => $branchB->id,
        'name' => 'João B',
        'phone' => '(11) 98888-7777',
        'vehicle_type' => 'moto',
        'payout_model' => 'per_delivery',
        'active' => true,
        'status' => 'available',
    ]);

    FinanceAccount::withoutGlobalScopes()->create([
        'company_id' => $companyB->id,
        'name' => 'Banco B',
        'type' => 'bank',
        'active' => true,
    ]);

    $progress = app(SetupProgress::class);
    $stepsA = $progress->steps($companyA, $branchA);
    $stepsB = $progress->steps($companyB, $branchB);

    expect($stepsA['entregas']['done'])->toBeFalse()
        ->and($stepsA['financeiro']['done'])->toBeFalse()
        ->and($stepsB['entregas']['done'])->toBeTrue()
        ->and($stepsB['financeiro']['done'])->toBeTrue();
});

test('marcar e desmarcar aula de ensino persiste em setup_state.learned e rejeita chave inválida', function () {
    [$company, $branch, $admin] = setupReadyCompany(['pdv', 'finance']);

    $this->actingAs($admin);
    app()->instance('current.company', $company);

    Livewire::withQueryParams(['passo' => 'financeiro', 'filial' => $branch->id])
        ->test(Wizard::class)
        ->assertSee('Marcar aula como concluída')
        ->call('toggleLesson', 'financeiro')
        ->assertSee('Aula concluída');

    expect($company->refresh()->setup_state['learned'])->toContain('financeiro');

    Livewire::withQueryParams(['passo' => 'financeiro', 'filial' => $branch->id])
        ->test(Wizard::class)
        ->call('toggleLesson', 'financeiro')
        ->assertSee('Marcar aula como concluída');

    expect($company->refresh()->setup_state['learned'])->not->toContain('financeiro');

    Livewire::withQueryParams(['passo' => 'financeiro', 'filial' => $branch->id])
        ->test(Wizard::class)
        ->call('toggleLesson', 'chave-inexistente')
        ->assertStatus(404);
});

test('contratar novos módulos após concluir o setup reexibe Primeiros Passos na sidebar e no checklist do Dashboard', function () {
    [$company, $branch, $admin] = setupReadyCompany();

    $this->actingAs($admin);
    app()->instance('current.company', $company);

    // Sem módulos pendentes e com obrigatórios concluídos: checklist completo e sidebar oculta o guia.
    $checklistBefore = Livewire::test(SetupChecklist::class);
    expect($checklistBefore->instance()->isComplete())->toBeTrue();

    $this->get(route('admin.dashboard'))
        ->assertOk()
        ->assertDontSee('Configure seus módulos adquiridos');

    // Adquire Financeiro + Entregas (mesmo após completed_at preenchido).
    app(BranchModuleService::class)->applySelection($company, [
        $branch->id => ['finance' => 'paid', 'delivery' => 'paid'],
    ]);
    $company->refresh();
    app()->instance('current.company', $company);

    expect(app(SetupProgress::class)->hasPendingModuleSteps($company))->toBeTrue();

    $checklistAfter = Livewire::test(SetupChecklist::class);
    expect($checklistAfter->instance()->isComplete())->toBeFalse();
    $checklistAfter->assertSee('Configure seus módulos adquiridos')
        ->assertSee('Entregas próprias')
        ->assertSee('Financeiro');

    $this->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee('Primeiros passos')
        ->assertSee('Configure seus módulos adquiridos');
});

test('todos os passos de módulos em SetupLessons referenciam apenas mídias existentes ou nulas', function () {
    foreach (SetupProgress::ACQUIRED_MODULE_STEPS as $stepKey) {
        $lesson = SetupLessons::for($stepKey);
        expect($lesson)->not->toBeNull("Falta aula para o passo {$stepKey}");
        expect($lesson['steps'])->not->toBeEmpty();

        $media = SetupLessons::mediaFiles($stepKey);
        expect($media['video'] !== null || $media['image'] !== null)->toBeTrue("Falta mídia real em public/images/docs para {$stepKey}");
    }
});
