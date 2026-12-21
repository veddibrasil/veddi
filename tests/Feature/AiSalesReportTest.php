<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Services\Ai\ReportPeriod;
use App\Services\Ai\Tools\SalesSummaryTool;
use App\Services\Company\UserPermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

test('resolve os períodos de vendas com fim exclusivo', function () {
    $this->travelTo(now()->parse('2026-01-02 13:30:00'));
    foreach ([
        'hoje' => ['2026-01-02 00:00', '2026-01-02 13:30'],
        'ontem' => ['2026-01-01 00:00', '2026-01-02 00:00'],
        'anteontem' => ['2025-12-31 00:00', '2026-01-01 00:00'],
        'ultimos 7 dias' => ['2025-12-27 00:00', '2026-01-02 13:30'],
        'semana passada' => ['2025-12-22 00:00', '2025-12-29 00:00'],
        'mes passado' => ['2025-12-01 00:00', '2026-01-01 00:00'],
    ] as $question => $expected) {
        expect(array_map(fn ($date) => $date->format('Y-m-d H:i'), ReportPeriod::resolve($question)))->toBe($expected);
    }
    expect(fn () => ReportPeriod::resolve('ultimos 91 dias'))->toThrow(ValidationException::class);
});

test('soma somente vendas confirmadas da filial permitida e compara até o mesmo horário', function () {
    $this->seed(PermissionSeeder::class);
    config(['ai.enabled' => true, 'ai.company_ids' => []]);
    $company = Company::create(['name' => 'Teste', 'slug' => 'teste-ai', 'order_prefix' => 'TST', 'active' => true, 'plan' => 'pro']);
    $branch = fn ($name) => Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => $name, 'address' => 'Rua A', 'city' => 'SP',
        'active' => true, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59',
    ]);
    $local = $branch('Centro');
    $other = $branch('Sul');
    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => 'branch_manager', 'branch_id' => $local->id]);
    UserPermissionService::assignRolePermissions($user, $company, 'branch_manager');
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'phone' => '41999999999', 'name' => 'Cliente']);
    $this->travelTo(now()->parse('2026-01-02 13:30:00'));
    $create = function ($date, $total, $status = 'paid', $branch = null) use ($company, $local, $customer) {
        Order::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'branch_id' => ($branch ?? $local)->id, 'customer_id' => $customer->id,
            'subtotal' => $total, 'delivery_fee' => 0, 'discount' => 0, 'total' => $total, 'fee' => 0, 'net_value' => $total,
            'status' => $status, 'notes' => '', 'payment_method' => 'pix', 'order_type' => 'pdv',
        ])->forceFill(['created_at' => $date])->saveQuietly();
    };
    $create('2026-01-01 12:00', 10);
    $create('2026-01-01 14:00', 50);
    $create('2026-01-02 00:00', 12.01);
    $create('2026-01-02 12:00', 20, 'delivered');
    $create('2026-01-02 12:30', 100, 'cancelled');
    $create('2026-01-02 13:00', 100, 'paid', $other);
    $create('2026-01-02 13:30', 100);
    $report = fn ($branch) => app(SalesSummaryTool::class)->run($user, $company, $branch->id, ...ReportPeriod::resolve('hoje'));
    expect($report($local))->toMatchArray([
        'Pedidos' => 2, 'Vendas (centavos)' => 3201, 'Ticket médio (centavos)' => 1601,
        'PDV (centavos)' => 3201, 'Pedidos · PDV' => 2, 'Pedidos cancelados' => 1,
        'Vendas no dia anterior até 13:30 (centavos)' => 1000,
    ]);
    expect(fn () => $report($other))->toThrow(HttpException::class);
});
