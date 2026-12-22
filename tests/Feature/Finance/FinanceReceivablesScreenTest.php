<?php

use App\Livewire\Admin\Finance\Receivables;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinanceEntry;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function recWorld(string $tag): array
{
    config(['finance.enabled' => true, 'finance.company_ids' => []]);
    Cache::flush();
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => "Rec $tag", 'slug' => "rec-$tag-".uniqid(), 'order_prefix' => 'REC', 'email' => "$tag@teste.com",
        'active' => true, 'plan' => 'pro', 'status' => 'ACTIVE', 'finance_module_enabled' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'address' => 'Rua 1', 'city' => 'SP', 'active' => true, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59']);
    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    app()->instance('current.company', $company);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'subtotal' => 50, 'total' => 50, 'delivery_fee' => 0, 'discount' => 0,
        'fee' => 0, 'net_value' => 0, 'status' => 'paid', 'payment_method' => 'pix', 'order_type' => 'delivery', 'order_number' => 'REC-'.random_int(100000, 999999),
    ]);
    Payment::create([
        'order_id' => $order->id, 'payment_gateway' => 'vindi', 'vindi_transaction_token' => 'tok'.uniqid(), 'amount' => 50.00,
        'platform_fee' => 0, 'company_net_amount' => 50.00, 'status' => 'paid', 'paid_at' => now(), 'payment_token' => hash('sha256', uniqid()),
    ]);

    return compact('company', 'branch', 'admin');
}

it('tela Recebíveis lista só os agregados da própria empresa', function () {
    $a = recWorld('a');
    $b = recWorld('b');

    expect(FinanceEntry::withoutGlobalScopes()->where('source_type', 'daily_receivable')->count())->toBe(2);

    app()->instance('current.company', $a['company']);
    $this->actingAs($a['admin']);

    $component = Livewire::test(Receivables::class)->assertOk();
    $entries = $component->viewData('entries');

    expect($entries->total())->toBe(1)
        ->and($entries->first()->company_id)->toBe($a['company']->id)
        ->and($component->viewData('summary')['month'])->toBe(5000);
});

it('Recebíveis recusa quem não tem finance.view', function () {
    $w = recWorld('c');
    $user = User::factory()->create();
    $user->companies()->attach($w['company']->id, ['role' => 'caixa']);
    UserPermissionService::assignRolePermissions($user, $w['company'], 'caixa');

    app()->instance('current.company', $w['company']);
    $this->actingAs($user);

    Livewire::test(Receivables::class)->assertForbidden();
});

it('inclui o último dia na lista e calcula o saldo parcial por conta', function () {
    $w = recWorld('limite');
    $this->actingAs($w['admin']);
    $entry = FinanceEntry::query()->where('source_type', 'daily_receivable')->firstOrFail();
    $entry->update(['due_date' => today(), 'status' => 'partial', 'settled_amount' => '40.00', 'expected_net' => '49.00']);

    $screen = Livewire::test(Receivables::class)->set('dueTo', today()->toDateString());
    expect($screen->viewData('entries')->total())->toBe(1)
        ->and($screen->viewData('summary')['today'])->toBe(1000);
    $screen->set('accountFilter', '999999');
    expect($screen->viewData('summary')['today'])->toBe(0);
});
