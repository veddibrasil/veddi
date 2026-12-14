<?php

use App\Exceptions\Finance\FinanceException;
use App\Livewire\Admin\Finance\Accountant;
use App\Mail\AccountantInvitation;
use App\Mail\AccountingPackageReady;
use App\Models\BankTransaction;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Models\FinanceEntry;
use App\Models\FinancePeriodClose;
use App\Models\FiscalExport;
use App\Models\FiscalNote;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use App\Services\Finance\Accountant\AccountantAccessService;
use App\Services\Finance\Accountant\AccountingPackageService;
use App\Services\Finance\Bank\BankReconciliationService;
use App\Services\Finance\FinanceSetupService;
use App\Services\Finance\Tax\TaxEstimationService;
use App\Services\Finance\Tax\TaxRevenueService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Fechamento do módulo financeiro (docs/plano-modulo-financeiro.md): R7, convite do contador, tipo de contador
 * criado pela empresa, lote fiscal gerado pelo pacote, ICMS do Presumido pelas notas e guia de imposto conciliada.
 */
function fcWorld(string $role = 'company_admin', array $company = []): array
{
    config(['finance.enabled' => true, 'finance.company_ids' => [], 'stock.enabled' => false]);
    Cache::flush();
    test()->seed(PermissionSeeder::class);

    $company = Company::create($company + [
        'name' => 'FC '.uniqid(), 'slug' => 'fc-'.uniqid(), 'order_prefix' => 'FC', 'owner_cpf_cnpj' => '52.997.689/0001-74',
        'active' => true, 'status' => 'ACTIVE', 'plan' => 'pro', 'finance_module_enabled' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'address' => 'Rua A', 'city' => 'Apucarana', 'state' => 'PR', 'active' => true]);
    app()->instance('current.company', $company);
    app(FinanceSetupService::class)->ensure($company);
    $bank = FinanceAccount::withoutGlobalScopes()->create(['company_id' => $company->id, 'type' => 'bank', 'name' => 'Banco', 'active' => true]);

    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $role, 'branch_id' => null]);
    UserPermissionService::assignRolePermissions($user, $company, $role);

    return [$company, $branch, $bank, $user];
}

function fcMonth(): CarbonImmutable
{
    return CarbonImmutable::today()->subMonthNoOverflow()->startOfMonth();
}

function fcOrder(Company $company, Branch $branch, int $cents, string $date): Order
{
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'subtotal' => $cents / 100, 'total' => $cents / 100, 'delivery_fee' => 0,
        'discount' => 0, 'fee' => 0, 'net_value' => 0, 'status' => 'delivered', 'payment_method' => 'cash', 'order_type' => 'pickup',
        'channel' => 'chat', 'order_number' => 'FC-'.random_int(100000, 999999),
    ]);
    DB::table('orders')->where('id', $order->id)->update(['created_at' => $date.' 12:00:00']);

    return $order->refresh();
}

/** Nota autorizada de produção com o payload enviado à Focus (itens com ICMS) e o XML arquivado. */
function fcNote(Company $company, Branch $branch, string $issuedAt, array $items, array $attributes = []): FiscalNote
{
    $key = '41261052997689000174650010000000021336013563';
    $note = FiscalNote::withoutGlobalScopes()->create($attributes + [
        'company_id' => $company->id, 'branch_id' => $branch->id, 'model' => '65', 'status' => 'authorized', 'environment' => 'producao',
        'issuer_cnpj' => '52997689000174', 'access_key' => $key,
        'data' => ['request_payload' => ['data_emissao' => $issuedAt, 'items' => $items]],
    ]);
    DB::table('fiscal_notes')->where('id', $note->id)->update(['created_at' => CarbonImmutable::parse($issuedAt)->setTimezone(config('app.timezone'))->toDateTimeString()]);
    Storage::disk('local')->put('fiscal/'.$company->id.'/'.$note->id.'/xml.xml',
        '<?xml version="1.0" encoding="UTF-8"?><nfeProc xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><NFe><infNFe Id="NFe'.$key.'"><ide><mod>65</mod><nNF>2</nNF><serie>1</serie><tpAmb>1</tpAmb><dhEmi>'.$issuedAt.'</dhEmi></ide><emit><CNPJ>52997689000174</CNPJ></emit><total><ICMSTot><vNF>100.00</vNF></ICMSTot></total></infNFe></NFe><protNFe><infProt><chNFe>'.$key.'</chNFe><cStat>100</cStat></infProt></protNFe></nfeProc>');

    return $note->refresh();
}

// ---------------------------------------------------------------- R7

it('R7: some com company_balances e company_withdrawals vazias e mantém tabela com saque registrado', function () {
    expect(Schema::hasTable('company_balances'))->toBeFalse()
        ->and(Schema::hasTable('company_withdrawals'))->toBeFalse()
        ->and(Schema::hasColumn('company_transactions', 'withdrawal_id'))->toBeFalse();

    $migration = require database_path('migrations/2026_12_23_000001_drop_legacy_wallet_balance_tables.php');
    $migration->down();
    [$company] = fcWorld();
    DB::table('company_withdrawals')->insert(['company_id' => $company->id, 'amount' => 10, 'payout_type' => 'PIX', 'created_at' => now(), 'updated_at' => now()]);

    $migration->up();

    // Há saque antigo: a tabela fica (alguém confere antes); a vazia vai embora.
    expect(Schema::hasTable('company_withdrawals'))->toBeTrue()
        ->and(Schema::hasColumn('company_transactions', 'withdrawal_id'))->toBeTrue()
        ->and(Schema::hasTable('company_balances'))->toBeFalse();
});

// ---------------------------------------------------------------- convite do contador

it('convida contador novo: cria o acesso sem senha no e-mail e o link leva à definição de senha', function () {
    Mail::fake();
    [$company, , , $admin] = fcWorld();

    $this->actingAs($admin);
    Livewire::test(Accountant::class)->set('inviteName', 'Escritório Silva')->set('inviteEmail', 'Contato@Silva.com.br')
        ->call('inviteAccountant')->assertHasNoErrors();

    $accountant = User::where('email', 'contato@silva.com.br')->firstOrFail();
    expect($accountant->roleForCompany($company))->toBe('contador')
        ->and($accountant->hasPermission('finance.export', $company))->toBeTrue()
        ->and($accountant->hasPermission('orders.view', $company))->toBeFalse();

    $sent = null;
    Mail::assertQueued(AccountantInvitation::class, function (AccountantInvitation $mail) use ($accountant, &$sent) {
        $sent = $mail;

        return $mail->hasTo($accountant->email);
    });
    $html = $sent->render();
    expect($html)->toContain('convite-contador')->toContain($company->name)->not->toContain('Senha:');

    // O link gera o token na hora e cai na tela do Fortify.
    auth()->logout();
    $response = $this->get($sent->url);
    $response->assertRedirect();
    expect($response->headers->get('Location'))->toContain('/admin/reset-password/')->toContain(urlencode($accountant->email));

    // Depois que a senha muda, o mesmo link não vale mais.
    $accountant->forceFill(['password' => Hash::make('nova-senha-123')])->save();
    $this->get($sent->url)->assertRedirect(route('login'));

    // Link adulterado não passa da assinatura.
    $this->get(str_replace('h=', 'h=x', $sent->url))->assertForbidden();
});

it('convite recusa e-mail de outra empresa e de funcionário com outro tipo; reenvia para quem já é contador', function () {
    Mail::fake();
    [$company, , , $admin] = fcWorld();
    [$other, , , $stranger] = fcWorld();
    app()->instance('current.company', $company);
    $cook = User::factory()->create();
    $cook->companies()->attach($company->id, ['role' => 'cozinha']);
    $service = app(AccountantAccessService::class);

    expect(fn () => $service->invite($company, 'X', $stranger->email))->toThrow(FinanceException::class, 'Não é possível convidar')
        ->and(fn () => $service->invite($company, 'X', $cook->email))->toThrow(FinanceException::class, 'outro tipo')
        ->and($stranger->fresh()->companies()->pluck('companies.id')->all())->toBe([$other->id]);

    $first = $service->invite($company, 'Ana', 'ana@contab.com');
    $again = $service->invite($company, 'Ana', 'ana@contab.com');
    expect($first['status'])->toBe('created')->and($again['status'])->toBe('resent');
    Mail::assertQueued(AccountantInvitation::class, 2);

    // Usuário solto (sem empresa) é vinculado como contador.
    $loose = User::factory()->create(['email' => 'solto@contab.com']);
    expect($service->invite($company, 'Solto', 'solto@contab.com')['status'])->toBe('linked')
        ->and($loose->fresh()->roleForCompany($company))->toBe('contador');
});

it('só quem gerencia usuários convida e remove; remover tira o acesso só desta empresa', function () {
    Mail::fake();
    [$company, , , $accountant] = fcWorld('contador');

    $this->actingAs($accountant);
    Livewire::test(Accountant::class)->set('inviteName', 'X')->set('inviteEmail', 'x@x.com')->call('inviteAccountant')->assertForbidden();
    Livewire::test(Accountant::class)->call('revokeAccountant', $accountant->id)->assertForbidden();

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    $this->actingAs($admin);
    Livewire::test(Accountant::class)->assertSee($accountant->email)
        ->call('resendInvite', $accountant->id)
        ->call('revokeAccountant', $admin->id)
        ->call('revokeAccountant', $accountant->id);

    Mail::assertQueued(AccountantInvitation::class, 1);
    expect($admin->fresh()->roleForCompany($company))->toBe('company_admin')
        ->and($accountant->fresh()->trashed())->toBeTrue(); // último vínculo: a conta é encerrada (soft delete)
});

// ---------------------------------------------------------------- tipo de contador criado pela empresa

it('tipo criado pela empresa com exportar pacote vira contador: lista, aviso do pacote e tela inicial no financeiro', function () {
    Mail::fake();
    Storage::fake('local');
    [$company, , , $admin] = fcWorld();

    $role = Role::create(['name' => 'Escritório', 'slug' => 'escritorio-'.$company->id, 'company_id' => $company->id, 'is_system' => false]);
    $role->permissions()->sync(Permission::whereIn('name', ['finance.view', 'finance.reports', 'finance.export'])->pluck('id'));
    $office = User::factory()->create();
    $office->companies()->attach($company->id, ['role' => $role->slug]);
    UserPermissionService::assignRolePermissions($office, $company, $role->slug);

    $plain = Role::create(['name' => 'Só leitura', 'slug' => 'leitura-'.$company->id, 'company_id' => $company->id, 'is_system' => false]);
    $plain->permissions()->sync(Permission::whereIn('name', ['finance.view'])->pluck('id'));
    $reader = User::factory()->create();
    $reader->companies()->attach($company->id, ['role' => $plain->slug]);

    $service = app(AccountantAccessService::class);
    expect($service->accountants($company)->pluck('id')->all())->toBe([$office->id])
        ->and($service->isAccountant($office, $company))->toBeTrue()
        ->and($office->homeRouteName())->toBe('admin.finance.dashboard');

    $this->actingAs($office)->get(route('admin.finance.dashboard'))->assertOk();

    $package = app(AccountingPackageService::class)->request($company, fcMonth(), $admin->id);
    (new \App\Jobs\BuildAccountingPackageJob($package->id))->handle(app(AccountingPackageService::class));
    Mail::assertQueued(AccountingPackageReady::class, fn ($m) => $m->hasTo($office->email));
    Mail::assertNotQueued(AccountingPackageReady::class, fn ($m) => $m->hasTo($reader->email));

    // Sem o módulo, o tipo não tem para onde ir no financeiro.
    $company->update(['finance_module_enabled' => false]);
    Cache::flush();
    expect($office->fresh()->homeRouteName())->not->toStartWith('admin.finance.');
});

// ---------------------------------------------------------------- lote fiscal pelo pacote

it('pacote sem lote fiscal do mês gera o lote primeiro e sai com as notas', function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    [$company, $branch, , $admin] = fcWorld('company_admin', ['fiscal_notes_enabled' => true]);
    $month = fcMonth();
    fcNote($company, $branch, $month->addDays(14)->format('Y-m-d').'T10:00:00-03:00', [['valor_bruto' => 100.0, 'icms_situacao_tributaria' => '102']]);

    $package = app(AccountingPackageService::class)->queue($company, $month, $admin->id);

    $export = FiscalExport::withoutGlobalScopes()->where('company_id', $company->id)->sole();
    expect($export->status)->toBe('ready')->and($export->branch_id)->toBeNull()->and($export->month)->toBe($month->format('Y-m'))
        ->and($package->refresh()->status)->toBe('ready');

    $zip = new ZipArchive;
    $zip->open(Storage::disk('local')->path($package->path));
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
    }
    $zip->close();
    expect(implode(' ', $names))->toContain('notas/xml/52997689000174/65/authorized/')
        ->and(implode(' ', (array) $package->warnings))->not->toContain('lote fiscal');

    // Segundo pacote do mesmo mês reaproveita o lote pronto (gerado depois do fim do mês).
    app(AccountingPackageService::class)->queue($company, $month, $admin->id);
    expect(FiscalExport::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe(1);
});

it('pacote ignora lote de uma filial só e não abre lote com outro em andamento', function () {
    Storage::fake('local');
    [$company, $branch, , $admin] = fcWorld('company_admin', ['fiscal_notes_enabled' => true]);
    $month = fcMonth();
    FiscalExport::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'user_id' => $admin->id, 'month' => $month->format('Y-m'),
        'environment' => 'producao', 'note_ids' => [], 'status' => 'processing']);

    // Lote de filial não conta; sem nota no mês, nada a gerar: o pacote sai com aviso.
    $package = app(AccountingPackageService::class)->queue($company, $month, $admin->id);
    expect($package->refresh()->status)->toBe('ready')->and(implode(' ', $package->warnings))->toContain('Sem lote fiscal do mês');

    FiscalExport::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => null, 'user_id' => $admin->id, 'month' => $month->format('Y-m'),
        'environment' => 'producao', 'note_ids' => [1], 'status' => 'processing']);
    fcNote($company, $branch, $month->addDays(3)->format('Y-m-d').'T10:00:00-03:00', [['valor_bruto' => 10.0]]);
    app(AccountingPackageService::class)->queue($company, $month, $admin->id);
    expect(FiscalExport::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe(2);
});

// ---------------------------------------------------------------- ICMS do Presumido pelas notas

it('Presumido: ICMS vem das notas autorizadas; venda sem nota e item sem alíquota usam a alíquota padrão', function () {
    Storage::fake('local');
    [$company, $branch] = fcWorld();
    $tax = app(TaxEstimationService::class);
    $profile = $tax->ensureProfiles($company)->first();
    $profile->update(['regime' => 'presumido', 'icms_rate_default' => '12']);
    $month = Carbon::parse('2026-11-01');

    fcOrder($company, $branch, 100000, '2026-11-10'); // R$ 1.000 vendidos no mês
    fcNote($company, $branch, '2026-11-10T12:00:00-03:00', [
        ['valor_bruto' => 200.0, 'icms_situacao_tributaria' => '00', 'icms_aliquota' => 18],             // 36,00
        ['valor_bruto' => 100.0, 'valor_desconto' => 10.0, 'icms_situacao_tributaria' => '20', 'icms_aliquota' => 18, 'icms_reducao_base_calculo' => 50], // 90 × 50% × 18% = 8,10
        ['valor_bruto' => 50.0, 'icms_situacao_tributaria' => '60'],                                      // ST: 0
        ['valor_bruto' => 40.0, 'icms_situacao_tributaria' => '00', 'icms_valor' => 5.55],               // valor informado
        ['valor_bruto' => 60.0, 'icms_situacao_tributaria' => '00'],                                      // sem alíquota: 60 pela padrão
    ]);
    // Cancelada, homologação e outro mês ficam de fora.
    fcNote($company, $branch, '2026-11-11T12:00:00-03:00', [['valor_bruto' => 999.0, 'icms_situacao_tributaria' => '00', 'icms_aliquota' => 18]], ['status' => 'cancelled']);
    fcNote($company, $branch, '2026-11-11T12:00:00-03:00', [['valor_bruto' => 999.0, 'icms_situacao_tributaria' => '00', 'icms_aliquota' => 18]], ['environment' => 'homologacao']);
    fcNote($company, $branch, '2026-12-01T00:30:00-03:00', [['valor_bruto' => 999.0, 'icms_situacao_tributaria' => '00', 'icms_aliquota' => 18]]);

    $notes = app(TaxRevenueService::class)->icmsFromNotes($company, $profile->fresh(), $month);
    expect($notes)->toBe(['icms' => 3600 + 810 + 555, 'covered' => 44000, 'unrated' => 6000, 'notes' => 1]);

    $estimate = $tax->estimate($company, $profile->fresh(), $month);
    // Sem nota: 1.000 − 440 = 560; + 60 sem alíquota = 620 × 12% = 74,40.
    expect((int) $estimate->breakdown['icms'])->toBe(4965 + 7440)
        ->and((int) $estimate->breakdown['icms_notes'])->toBe(4965)
        ->and((int) round((float) $estimate->estimated_amount * 100))->toBe((int) $estimate->breakdown['pis'] + (int) $estimate->breakdown['cofins'] + 4965 + 7440)
        ->and(implode(' ', $estimate->warnings))->toContain('alíquota padrão');
});

it('Presumido sem nenhuma nota no mês segue pela alíquota padrão sobre a receita', function () {
    [$company, $branch] = fcWorld();
    $tax = app(TaxEstimationService::class);
    $profile = $tax->ensureProfiles($company)->first();
    $profile->update(['regime' => 'presumido', 'icms_rate_default' => '18']);
    fcOrder($company, $branch, 100000, '2026-11-10');

    $estimate = $tax->estimate($company, $profile->fresh(), Carbon::parse('2026-11-01'));
    expect((int) $estimate->breakdown['icms'])->toBe(18000)->and($estimate->breakdown)->not->toHaveKey('icms_notes');
});

// ---------------------------------------------------------------- guia de imposto na conciliação

function fcTaxWorld(): array
{
    [$company, $branch, $bank, $admin] = fcWorld();
    $company->update(['finance_settings' => ['tax' => ['provision' => true]]]);
    $tax = app(TaxEstimationService::class);
    $profile = $tax->ensureProfiles($company)->first();
    fcOrder($company, $branch, 5000000, '2026-11-10'); // R$ 50 mil: DAS estimado de 4% = R$ 2.000
    $estimate = $tax->estimate($company, $profile->fresh(), Carbon::parse('2026-11-01'), true);
    $entry = FinanceEntry::withoutGlobalScopes()->findOrFail($estimate->entry_id);

    return [$company, $bank, $estimate, $entry];
}

function fcStatement(Company $company, FinanceAccount $bank, int $cents, string $date, string $memo): BankTransaction
{
    return BankTransaction::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'account_id' => $bank->id, 'external_id' => 'x'.uniqid(),
        'posted_at' => $date, 'amount' => number_format($cents / 100, 2, '.', ''), 'memo' => $memo, 'status' => 'unmatched',
    ]);
}

it('guia do DAS no extrato com valor diferente casa com o imposto provisionado; o pago vem do banco', function () {
    [$company, $bank, $estimate, $entry] = fcTaxWorld();
    $estimated = (int) round((float) $estimate->estimated_amount * 100);
    $service = app(BankReconciliationService::class);

    // "VENDAS" não é "DAS": palavra inteira.
    expect(collect($service->suggestions(fcStatement($company, $bank, -$estimated, '2026-12-15', 'PIX VENDAS')))->pluck('type'))->not->toContain('tax');

    $tx = fcStatement($company, $bank, -($estimated + 12345), '2026-12-12', 'PAGTO DAS - SIMPLES NACIONAL');
    $suggestions = $service->suggestions($tx);
    $tax = collect($suggestions)->firstWhere('type', 'tax');
    expect($tax)->not->toBeNull()->and($tax['entry_ids'])->toBe([$entry->id])->and($tax['diff'])->toBe(12345)->and($tax['confidence'])->toBe('near');

    // Nunca aplica sozinho.
    $service->autoMatch($bank);
    expect($tx->fresh()->status)->toBe('unmatched');

    $service->applyTax($tx, $entry->id);
    expect($entry->fresh()->status)->toBe(FinanceEntry::STATUS_SETTLED)
        ->and((int) round((float) $entry->fresh()->amount * 100))->toBe($estimated + 12345)
        ->and((float) $estimate->fresh()->paid_amount)->toBe(($estimated + 12345) / 100.0)
        ->and((float) $estimate->fresh()->estimated_amount)->toBe($estimated / 100.0)
        ->and($tx->fresh()->status)->toBe('matched');

    // Desfazer volta o pago para zero; a próxima estimativa devolve o título ao estimado.
    $service->unmatch($tx->fresh());
    expect((float) $estimate->fresh()->paid_amount)->toBe(0.0);
    app(TaxEstimationService::class)->estimate($company, $estimate->profile()->withoutGlobalScopes()->first(), Carbon::parse('2026-11-01'), true);
    expect((int) round((float) $entry->fresh()->amount * 100))->toBe($estimated);
});

it('competência fechada: a guia casa com a diferença como juros na baixa e o pago continua real', function () {
    [$company, $bank, $estimate, $entry] = fcTaxWorld();
    $estimated = (int) round((float) $estimate->estimated_amount * 100);
    FinancePeriodClose::withoutGlobalScopes()->create(['company_id' => $company->id, 'month' => '2026-11-01', 'closed_at' => now()]);

    $tx = fcStatement($company, $bank, -($estimated + 5000), '2026-12-19', 'DARF/DAS RFB');
    $settlement = app(BankReconciliationService::class)->applyTax($tx, $entry->id);

    expect((int) round((float) $entry->fresh()->amount * 100))->toBe($estimated)
        ->and((int) round((float) $settlement->interest * 100))->toBe(5000)
        ->and((float) $estimate->fresh()->paid_amount)->toBe(($estimated + 5000) / 100.0);
});
