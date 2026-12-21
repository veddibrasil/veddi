<?php

use App\Livewire\Admin\Branches\PrinterSettings;
use App\Models\Branch;
use App\Models\BranchPrinter;
use App\Models\Company;
use App\Models\Permission;
use App\Models\User;
use App\Models\UserPermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function makePrinterTestCompany(): Company
{
    return Company::create([
        'name' => 'Printer Teste '.uniqid(),
        'slug' => 'printer-'.uniqid(),
        'order_prefix' => 'PRT',
        'active' => true,
    ]);
}

function makePrinterTestBranch(Company $company, string $name = 'Filial 1'): Branch
{
    return Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => $name,
        'address' => 'Rua A, 1',
        'city' => 'SP',
        'active' => true,
    ]);
}

test('company_admin salva configuração de impressora da filial', function () {
    $company = makePrinterTestCompany();
    $branch = makePrinterTestBranch($company);

    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(PrinterSettings::class, ['branch' => $branch])
        ->set('ipAddress', '192.168.0.50')
        ->set('port', '9100')
        ->set('paperWidth', '80')
        ->call('save')
        ->assertHasNoErrors();

    expect(BranchPrinter::where('branch_id', $branch->id)->first())
        ->ip_address->toBe('192.168.0.50')
        ->port->toBe(9100);
});

test('branch_manager sem permissão branches.update não consegue salvar', function () {
    $company = makePrinterTestCompany();
    $branch = makePrinterTestBranch($company);

    app()->instance('current.company', $company);
    app()->instance('current.branch', $branch);

    $manager = User::factory()->create();
    $manager->companies()->attach($company->id, ['role' => 'branch_manager', 'branch_id' => $branch->id]);

    Livewire::actingAs($manager)
        ->test(PrinterSettings::class, ['branch' => $branch])
        ->set('ipAddress', '192.168.0.50')
        ->call('save')
        ->assertForbidden();
});

test('branch_manager com permissão concedida salva impressora da própria filial', function () {
    $company = makePrinterTestCompany();
    $branch = makePrinterTestBranch($company);

    app()->instance('current.company', $company);
    app()->instance('current.branch', $branch);

    $manager = User::factory()->create();
    $manager->companies()->attach($company->id, ['role' => 'branch_manager', 'branch_id' => $branch->id]);

    $permission = Permission::firstOrCreate(['name' => 'branches.update'], ['group' => 'branches', 'label' => 'Editar filial']);
    UserPermission::create([
        'user_id' => $manager->id,
        'company_id' => $company->id,
        'permission_id' => $permission->id,
        'granted' => true,
    ]);

    Livewire::actingAs($manager)
        ->test(PrinterSettings::class, ['branch' => $branch])
        ->set('ipAddress', '10.0.0.10')
        ->set('port', '9100')
        ->set('paperWidth', '58')
        ->call('save')
        ->assertHasNoErrors();

    expect(BranchPrinter::where('branch_id', $branch->id)->first()->ip_address)->toBe('10.0.0.10');
});

test('branch_manager não acessa impressora de outra filial', function () {
    $company = makePrinterTestCompany();
    $ownBranch = makePrinterTestBranch($company, 'Filial do gerente');
    $otherBranch = makePrinterTestBranch($company, 'Outra filial');

    app()->instance('current.company', $company);
    app()->instance('current.branch', $ownBranch);

    $manager = User::factory()->create();
    $manager->companies()->attach($company->id, ['role' => 'branch_manager', 'branch_id' => $ownBranch->id]);

    Livewire::actingAs($manager)
        ->test(PrinterSettings::class, ['branch' => $otherBranch])
        ->assertForbidden();
});

test('ip inválido é rejeitado na validação', function () {
    $company = makePrinterTestCompany();
    $branch = makePrinterTestBranch($company);

    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(PrinterSettings::class, ['branch' => $branch])
        ->set('ipAddress', 'não-é-um-ip')
        ->call('save')
        ->assertHasErrors(['ipAddress' => 'ip']);
});

test('filial pode ter uma impressora por estação, não mais 1:1 por filial', function () {
    $company = makePrinterTestCompany();
    $branch = makePrinterTestBranch($company);

    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    $component = Livewire::actingAs($admin)->test(PrinterSettings::class, ['branch' => $branch]);

    $component->set('station', 'geral')
        ->set('ipAddress', '192.168.0.10')
        ->set('autoPrint', true)
        ->call('save')
        ->assertHasNoErrors();

    $component->set('station', 'cozinha')
        ->set('ipAddress', '192.168.0.20')
        ->set('autoPrint', true)
        ->call('save')
        ->assertHasNoErrors();

    expect(BranchPrinter::where('branch_id', $branch->id)->count())->toBe(2);
    expect(BranchPrinter::where('branch_id', $branch->id)->where('station', 'geral')->first()->ip_address)->toBe('192.168.0.10');
    expect(BranchPrinter::where('branch_id', $branch->id)->where('station', 'cozinha')->first()->ip_address)->toBe('192.168.0.20');
});

test('salvar de novo na mesma estação atualiza a impressora existente em vez de duplicar', function () {
    $company = makePrinterTestCompany();
    $branch = makePrinterTestBranch($company);

    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    $component = Livewire::actingAs($admin)->test(PrinterSettings::class, ['branch' => $branch]);

    $component->set('station', 'geral')->set('ipAddress', '192.168.0.10')->call('save');
    $component->set('station', 'geral')->set('ipAddress', '192.168.0.99')->call('save');

    expect(BranchPrinter::where('branch_id', $branch->id)->count())->toBe(1);
    expect(BranchPrinter::where('branch_id', $branch->id)->first()->ip_address)->toBe('192.168.0.99');
});

test('edit() carrega os dados da impressora selecionada no formulário', function () {
    $company = makePrinterTestCompany();
    $branch = makePrinterTestBranch($company);

    app()->instance('current.company', $company);

    $printer = BranchPrinter::create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'station' => 'bar',
        'ip_address' => '10.10.10.10',
        'port' => 9100,
        'paper_width' => 58,
        'auto_print' => true,
        'print_fiscal_note' => false,
        'active' => true,
    ]);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(PrinterSettings::class, ['branch' => $branch])
        ->call('edit', $printer->id)
        ->assertSet('station', 'bar')
        ->assertSet('ipAddress', '10.10.10.10')
        ->assertSet('paperWidth', '58')
        ->assertSet('autoPrint', true);
});

test('salva e carrega a opção de imprimir vendas diretas do PDV', function () {
    $company = makePrinterTestCompany();
    $branch = makePrinterTestBranch($company);

    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    $component = Livewire::actingAs($admin)
        ->test(PrinterSettings::class, ['branch' => $branch])
        ->assertSet('printDirectSales', true)
        ->set('station', 'cozinha')
        ->set('ipAddress', '192.168.0.60')
        ->set('autoPrint', true)
        ->assertSee('Imprimir vendas diretas do PDV')
        ->set('printDirectSales', false)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('sem vendas diretas do PDV');

    $printer = BranchPrinter::where('branch_id', $branch->id)->sole();
    expect($printer->auto_print)->toBeTrue()
        ->and($printer->print_direct_sales)->toBeFalse();

    $component->assertSet('printDirectSales', true) // formulário limpo volta ao padrão
        ->call('edit', $printer->id)
        ->assertSet('printDirectSales', false);
});

test('delete() remove a impressora da filial', function () {
    $company = makePrinterTestCompany();
    $branch = makePrinterTestBranch($company);

    app()->instance('current.company', $company);

    $printer = BranchPrinter::create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'station' => 'entrega',
        'ip_address' => '10.10.10.10',
        'port' => 9100,
        'paper_width' => 80,
        'active' => true,
    ]);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(PrinterSettings::class, ['branch' => $branch])
        ->call('delete', $printer->id);

    expect(BranchPrinter::find($printer->id))->toBeNull();
});

test('salva impressora USB com nome, sem exigir IP/porta', function () {
    $company = makePrinterTestCompany();
    $branch = makePrinterTestBranch($company);

    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(PrinterSettings::class, ['branch' => $branch])
        ->set('connectionType', 'usb')
        ->assertSee('Baixe o QZ Tray')
        ->assertSee('Buscar impressoras neste computador')
        ->set('printerName', 'EPSON TM-T20')
        ->call('save')
        ->assertHasNoErrors();

    $printer = BranchPrinter::where('branch_id', $branch->id)->first();
    expect($printer->connection_type)->toBe('usb');
    expect($printer->printer_name)->toBe('EPSON TM-T20');
    expect($printer->ip_address)->toBeNull();
});

test('nome da impressora USB é salvo sem espaço nas pontas', function () {
    $company = makePrinterTestCompany();
    $branch = makePrinterTestBranch($company);

    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(PrinterSettings::class, ['branch' => $branch])
        ->set('station', 'cozinha')
        ->set('name', '  cozinha  ')
        ->set('connectionType', 'usb')
        ->set('printerName', 'Elgin i7 Plus ')
        ->call('save')
        ->assertHasNoErrors();

    $printer = BranchPrinter::where('branch_id', $branch->id)->first();
    expect($printer->printer_name)->toBe('Elgin i7 Plus');
    expect($printer->name)->toBe('cozinha');
});

test('impressora USB sem nome é rejeitada na validação', function () {
    $company = makePrinterTestCompany();
    $branch = makePrinterTestBranch($company);

    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(PrinterSettings::class, ['branch' => $branch])
        ->set('connectionType', 'usb')
        ->set('printerName', '')
        ->call('save')
        ->assertHasErrors(['printerName' => 'required_if']);
});

test('testConnection é bloqueado para impressora USB (nada pra testar do servidor)', function () {
    $company = makePrinterTestCompany();
    $branch = makePrinterTestBranch($company);

    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(PrinterSettings::class, ['branch' => $branch])
        ->set('connectionType', 'usb')
        ->set('printerName', 'EPSON TM-T20')
        ->call('testConnection')
        ->assertStatus(422);
});

test('salva as colunas por linha do modelo da impressora e rejeita valor fora da lista', function () {
    $company = makePrinterTestCompany();
    $branch = makePrinterTestBranch($company);
    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(PrinterSettings::class, ['branch' => $branch])
        ->set('ipAddress', '192.168.0.50')
        ->set('paperWidth', '80')
        ->set('columns', '42')
        ->call('save')
        ->assertHasNoErrors();

    $printer = BranchPrinter::where('branch_id', $branch->id)->first();
    expect($printer->columns)->toBe(42)->and($printer->receiptColumns())->toBe(42);

    Livewire::actingAs($admin)
        ->test(PrinterSettings::class, ['branch' => $branch])
        ->call('edit', $printer->id)
        ->assertSet('columns', '42')
        ->set('columns', '7')
        ->call('save')
        ->assertHasErrors(['columns']);

    // Automático volta ao padrão da bobina.
    Livewire::actingAs($admin)
        ->test(PrinterSettings::class, ['branch' => $branch])
        ->call('edit', $printer->id)
        ->set('columns', '')
        ->call('save')
        ->assertHasNoErrors();

    expect($printer->fresh()->columns)->toBeNull()->and($printer->fresh()->receiptColumns())->toBe(48);
});

test('página de teste de largura: só quem edita a filial pede e a régua cabe nas colunas', function () {
    $company = makePrinterTestCompany();
    $branch = makePrinterTestBranch($company);
    app()->instance('current.company', $company);

    $printer = BranchPrinter::create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Balcao', 'station' => 'geral',
        'connection_type' => 'usb', 'printer_name' => 'Elgin i7', 'paper_width' => 80, 'columns' => 42, 'active' => true,
    ]);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    $response = $this->actingAs($admin)->getJson(route('admin.pdv.print.test', $printer))->assertOk();
    $bytes = base64_decode($response->json('payload'));

    expect($response->json('printer.name'))->toBe('Elgin i7')
        ->and($bytes)->toContain('TESTE DE LARGURA')->toContain('Colunas configuradas: 42')
        ->toContain(substr(str_repeat('1234567890', 5), 0, 42)."\n")
        ->and(\Tests\Support\EscPosDecoder::overflow($bytes, 42))->toBe([]);

    // Quem só opera caixa não abre a página de teste; outra empresa recebe 404.
    $cashier = User::factory()->create();
    $cashier->companies()->attach($company->id, ['role' => 'caixa', 'branch_id' => $branch->id]);
    $this->actingAs($cashier)->getJson(route('admin.pdv.print.test', $printer))->assertForbidden();

    $other = makePrinterTestCompany();
    $otherAdmin = User::factory()->create();
    $otherAdmin->companies()->attach($other->id, ['role' => 'company_admin']);
    app()->instance('current.company', $other);
    $this->actingAs($otherAdmin)->getJson(route('admin.pdv.print.test', $printer))->assertNotFound();
});
