<?php

use App\Contracts\MenuImportAiProviderInterface;
use App\Jobs\ExtractMenuWithAiJob;
use App\Livewire\Admin\Pdv\ServiceChargeSettlements;
use App\Livewire\Admin\Reservations\Index as ReservationsIndex;
use App\Livewire\Admin\Team\Schedules;
use App\Models\Branch;
use App\Models\BranchModule;
use App\Models\Company;
use App\Models\Customer;
use App\Models\MenuImportJob;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ServiceChargePayoutRule;
use App\Models\StaffShift;
use App\Models\StaffShiftCheckin;
use App\Models\TableReservation;
use App\Models\TableWaitlistEntry;
use App\Models\User;
use App\Services\Catalog\MenuImportApplierService;
use App\Services\ExternalApi\WebhookUrlGuard;
use App\Services\Pdv\ServiceChargeDistributionService;
use App\Services\Reservations\ReservationService;
use App\Services\Team\ShiftScheduleService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/** Mundo mínimo para o backlog menor da Onda 4: empresa, filial com PDV, admin. */
function w4bWorld(string $name = 'Backlog'): array
{
    config([
        'reservations.enabled' => true,
        'public_store.enabled' => true,
    ]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => $name.' '.uniqid(), 'slug' => strtolower($name).'-'.uniqid(), 'order_prefix' => 'WB',
        'active' => true, 'status' => 'ACTIVE', 'plan' => 'veddi',
        'pdv_module_enabled' => true, 'public_store_enabled' => true,
    ]);
    app()->instance('current.company', $company);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Matriz', 'address' => 'Av. Principal, 100', 'city' => 'Curitiba',
        'state' => 'PR', 'phone' => '41999990000', 'active' => true, 'opens_at' => '09:00:00', 'closes_at' => '23:00:00',
    ]);
    BranchModule::withoutGlobalScopes()->firstOrCreate(
        ['branch_id' => $branch->id, 'module' => 'pdv'],
        ['company_id' => $company->id, 'complimentary' => true, 'enabled_at' => now()]
    );

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    return compact('company', 'branch', 'admin');
}

/** Rascunho de acerto com uma linha (garçom com R$ 10 de taxa). */
function w4bDraftSettlement(Branch $branch, User $admin): array
{
    $svc = app(ServiceChargeDistributionService::class);
    $svc->ruleFor($branch)->update(['distribution_mode' => ServiceChargePayoutRule::MODE_BY_ATTENDANT, 'house_retention_pct' => 0]);

    $waiter = User::factory()->create(['name' => 'Garçom Ana']);
    $waiter->companies()->attach($branch->company_id, ['role' => 'garcom', 'branch_id' => $branch->id]);

    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $branch->company_id, 'name' => 'Cli', 'phone' => '41999991111']);
    Order::withoutGlobalScopes()->create([
        'company_id' => $branch->company_id, 'customer_id' => $customer->id, 'branch_id' => $branch->id, 'attendant_id' => $waiter->id,
        'order_type' => 'pdv', 'channel' => 'pdv', 'status' => 'delivered', 'payment_method' => 'cash',
        'subtotal' => 100, 'service_fee' => 10, 'delivery_fee' => 0, 'discount' => 0, 'total' => 110, 'fee' => 0, 'net_value' => 110, 'notes' => '',
    ]);

    $draft = $svc->createDraft($branch, now()->startOfDay(), now()->endOfDay());

    return [$draft, $draft->lines->first()];
}

// ---------------------------------------------------------------------------
// Rateio: ajuste manual de linha
// ---------------------------------------------------------------------------
test('rateio: ajuste de linha na tela exige motivo, não deixa o valor negativo e soma no final', function () {
    ['branch' => $branch, 'admin' => $admin] = w4bWorld();
    [$draft, $line] = w4bDraftSettlement($branch, $admin);
    expect($line->amount_cents)->toBe(1000);

    $c = Livewire::actingAs($admin)->test(ServiceChargeSettlements::class)
        ->call('startAdjust', $line->id)
        ->assertSet('adjustLineId', $line->id);

    // Sem motivo.
    $c->set('adjustAmount', '-2,50')->set('adjustReason', '')->call('saveAdjust')->assertHasErrors('adjustReason');
    expect($line->fresh()->adjusted_cents)->toBe(0);

    // Abaixo de zero.
    $c->set('adjustAmount', '-10,01')->set('adjustReason', 'Erro')->call('saveAdjust')->assertHasErrors('adjustAmount');
    expect($line->fresh()->adjusted_cents)->toBe(0);

    // Valor inválido.
    $c->set('adjustAmount', 'abc')->set('adjustReason', 'Erro')->call('saveAdjust')->assertHasErrors('adjustAmount');

    // Ajuste válido.
    $c->set('adjustAmount', '-2,50')->set('adjustReason', 'Quebrou um copo')->call('saveAdjust')->assertHasNoErrors()->assertSet('adjustLineId', null);

    $line->refresh();
    expect($line->adjusted_cents)->toBe(-250)
        ->and($line->adjustment_reason)->toBe('Quebrou um copo')
        ->and($line->finalAmountCents())->toBe(750);

    $c->assertSee('Ajuste de −R$ 2,50')->assertSee('Quebrou um copo');
});

test('rateio: acerto fechado e linha de outra empresa não aceitam ajuste', function () {
    ['branch' => $branch, 'admin' => $admin] = w4bWorld();
    [$draft, $line] = w4bDraftSettlement($branch, $admin);

    $other = w4bWorld('Outra');
    [, $foreignLine] = w4bDraftSettlement($other['branch'], $other['admin']);
    app()->instance('current.company', $branch->company);

    $c = Livewire::actingAs($admin)->test(ServiceChargeSettlements::class);
    expect(fn () => $c->call('startAdjust', $foreignLine->id))->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

    app(ServiceChargeDistributionService::class)->closeSettlement($draft, $admin, postToFinance: false);
    $c->call('startAdjust', $line->id)->assertStatus(422);
    expect($line->fresh()->adjusted_cents)->toBe(0);

    expect(fn () => app(ServiceChargeDistributionService::class)->adjustLine($line->fresh(), -100, 'x'))
        ->toThrow(\DomainException::class);
});

// ---------------------------------------------------------------------------
// Fila de espera: posições compactadas
// ---------------------------------------------------------------------------
test('fila de espera: remover ou sentar renumera as posições e refaz a estimativa', function () {
    ['company' => $company, 'branch' => $branch, 'admin' => $admin] = w4bWorld();
    $svc = app(ReservationService::class);
    $svc->settingsFor($branch)->update(['reservations_enabled' => true, 'waitlist_enabled' => true]);

    $a = $svc->joinWaitlist($branch, 'Ana', '41999990001', 2);
    $b = $svc->joinWaitlist($branch, 'Beto', '41999990002', 2);
    $c = $svc->joinWaitlist($branch, 'Caio', '41999990003', 2);
    $d = $svc->joinWaitlist($branch, 'Duda', '41999990004', 2);
    expect($d->position)->toBe(4)->and($d->estimated_wait_minutes)->toBe(40);

    Livewire::actingAs($admin)->test(ReservationsIndex::class)->call('removeWaitlist', $b->id);

    $positions = fn () => TableWaitlistEntry::withoutGlobalScopes()->whereIn('id', [$a->id, $b->id, $c->id, $d->id])->orderBy('id')->get()->mapWithKeys(fn ($e) => [$e->guest_name => $e->position])->all();
    expect($positions()['Ana'])->toBe(1)
        ->and($positions()['Caio'])->toBe(2)
        ->and($positions()['Duda'])->toBe(3)
        ->and($c->fresh()->estimated_wait_minutes)->toBe(20)
        ->and($d->fresh()->estimated_wait_minutes)->toBe(30);

    $svc->seatWaitlistEntry($a->fresh());
    expect($c->fresh()->position)->toBe(1)->and($c->fresh()->estimated_wait_minutes)->toBe(10)
        ->and($d->fresh()->position)->toBe(2);

    // Quem entra depois ocupa a próxima posição, sem pular número.
    $e = $svc->joinWaitlist($branch, 'Edu', '41999990005', 2);
    expect($e->position)->toBe(3);
});

// ---------------------------------------------------------------------------
// Check-in só no dia do turno
// ---------------------------------------------------------------------------
test('escala: check-in de turno de outra data é recusado e do dia é registrado', function () {
    ['branch' => $branch, 'admin' => $admin] = w4bWorld();
    $waiter = User::factory()->create();
    $waiter->companies()->attach($branch->company_id, ['role' => 'garcom', 'branch_id' => $branch->id]);

    $mk = fn (string $date) => StaffShift::withoutGlobalScopes()->create([
        'company_id' => $branch->company_id, 'branch_id' => $branch->id, 'user_id' => $waiter->id, 'role' => 'garcom',
        'shift_date' => $date, 'starts_at' => '18:00', 'ends_at' => '23:00', 'status' => 'scheduled',
    ]);
    $tomorrow = $mk(now()->addDay()->toDateString());
    $today = $mk(now()->toDateString());

    $svc = app(ShiftScheduleService::class);
    expect(fn () => $svc->checkIn($branch, $waiter, $admin->id, $tomorrow->id))->toThrow(ValidationException::class);
    expect(StaffShiftCheckin::withoutGlobalScopes()->count())->toBe(0);

    $checkin = $svc->checkIn($branch, $waiter, $admin->id, $today->id);
    expect($checkin->staff_shift_id)->toBe($today->id);

    // Pela tela: o erro aparece e nada é gravado.
    $checkin->update(['checked_out_at' => now()]);
    Livewire::actingAs($admin)->test(Schedules::class)
        ->call('checkIn', $waiter->id, $tomorrow->id)
        ->assertHasErrors('shift');
    expect(StaffShiftCheckin::withoutGlobalScopes()->whereNull('checked_out_at')->count())->toBe(0);
});

test('escala: botão de check-in só aparece no turno de hoje', function () {
    ['branch' => $branch, 'admin' => $admin] = w4bWorld();
    $waiter = User::factory()->create(['name' => 'Turno Teste']);
    $waiter->companies()->attach($branch->company_id, ['role' => 'garcom', 'branch_id' => $branch->id]);
    StaffShift::withoutGlobalScopes()->create([
        'company_id' => $branch->company_id, 'branch_id' => $branch->id, 'user_id' => $waiter->id, 'role' => 'garcom',
        'shift_date' => now()->toDateString(), 'starts_at' => '18:00', 'ends_at' => '23:00', 'status' => 'scheduled',
    ]);

    Livewire::actingAs($admin)->test(Schedules::class)
        ->set('weekStart', now()->startOfWeek()->toDateString())
        ->assertSeeHtml('checkIn('.$waiter->id.', ');
});

// ---------------------------------------------------------------------------
// Loja pública: cache e JSON-LD
// ---------------------------------------------------------------------------
test('loja pública: editar produto, filial ou empresa descarta o cache da vitrine na hora', function () {
    ['company' => $company, 'branch' => $branch] = w4bWorld();
    $cat = ProductCategory::create(['company_id' => $company->id, 'name' => 'Salgados', 'active' => true, 'sort_order' => 1]);
    $product = Product::create([
        'company_id' => $company->id, 'product_category_id' => $cat->id, 'name' => 'Coxinha', 'price' => 8.5,
        'active' => true, 'available_in_delivery' => true, 'sort_order' => 1,
    ]);
    $url = route('public.store', ['company' => $company->slug]);

    $this->get($url)->assertOk()->assertSee('"price":"8.50"', false);

    $product->update(['price' => 9.9]);
    $this->get($url)->assertOk()->assertSee('"price":"9.90"', false)->assertDontSee('"price":"8.50"', false);

    $product->update(['name' => 'Coxinha de frango']);
    $this->get($url)->assertSee('Coxinha de frango');

    $branch->update(['phone' => '41988887777']);
    $this->get($url)->assertSee('41988887777');

    $company->update(['tagline' => 'Sabor de verdade']);
    $this->get($url)->assertSee('Sabor de verdade');

    $product->delete();
    $this->get($url)->assertDontSee('Coxinha de frango');
});

test('loja pública: JSON-LD de horário traz dayOfWeek, agrupa dias iguais e respeita dias fechados', function () {
    ['company' => $company, 'branch' => $branch] = w4bWorld();
    // Fechada às segundas (1); sábado (6) e domingo (0) com horário próprio.
    $branch->update([
        'available_days' => [0, 2, 3, 4, 5, 6],
        'business_hours' => [
            0 => ['opens_at' => '11:00', 'closes_at' => '16:00'],
            6 => ['opens_at' => '11:00', 'closes_at' => '16:00'],
        ],
    ]);

    $html = $this->get(route('public.store', ['company' => $company->slug]))->assertOk()->getContent();
    preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
    $ld = json_decode($m[1], true);
    $specs = collect($ld['openingHoursSpecification']);

    expect($specs)->toHaveCount(2);

    $weekend = $specs->firstWhere('opens', '11:00');
    expect($weekend['closes'])->toBe('16:00')
        ->and($weekend['dayOfWeek'])->toEqualCanonicalizing(['https://schema.org/Sunday', 'https://schema.org/Saturday']);

    $week = $specs->firstWhere('opens', '09:00');
    expect($week['closes'])->toBe('23:00')
        ->and($week['dayOfWeek'])->toEqualCanonicalizing([
            'https://schema.org/Tuesday', 'https://schema.org/Wednesday', 'https://schema.org/Thursday', 'https://schema.org/Friday',
        ])
        ->and(json_encode($ld))->not->toContain('Monday');
});

// ---------------------------------------------------------------------------
// Reservas: tolerância de atraso (hold_minutes)
// ---------------------------------------------------------------------------
test('reservas: a tolerância de atraso da filial marca a reserva que ainda não sentou', function () {
    Carbon::setTestNow('2026-12-21 20:00:00');
    ['company' => $company, 'branch' => $branch, 'admin' => $admin] = w4bWorld();
    $svc = app(ReservationService::class);
    $settings = $svc->settingsFor($branch);
    $settings->update(['reservations_enabled' => true, 'hold_minutes' => 15]);

    $mk = fn (string $name, string $when, string $status) => TableReservation::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'code' => 'R'.strtoupper(substr(md5($name), 0, 7)),
        'guest_name' => $name, 'guest_phone' => '41999990000', 'party_size' => 2, 'reserved_for' => $when, 'status' => $status,
    ]);
    $late = $mk('Atrasada', '2026-12-21 19:30:00', 'confirmed');
    $withinHold = $mk('Dentro', '2026-12-21 19:50:00', 'confirmed');
    $seated = $mk('Sentada', '2026-12-21 19:00:00', 'seated');

    expect($svc->isPastHold($late, $settings->fresh()))->toBeTrue()
        ->and($svc->isPastHold($withinHold, $settings->fresh()))->toBeFalse()
        ->and($svc->isPastHold($seated, $settings->fresh()))->toBeFalse();

    Livewire::actingAs($admin)->test(ReservationsIndex::class)
        ->assertSee('Passou da tolerância de 15 min');

    Carbon::setTestNow();
});

// ---------------------------------------------------------------------------
// Importar cardápio: só conta na cota quem chegou à IA
// ---------------------------------------------------------------------------
test('importar cardápio: falha antes da IA não gasta a cota diária; falha da IA gasta', function () {
    ['company' => $company, 'admin' => $admin] = w4bWorld();
    config(['ai.menu_import_daily_limit' => 1, 'external_api.webhooks.allow_private_hosts' => false]);
    $applier = app(MenuImportApplierService::class);

    // Link interno: recusado antes de qualquer chamada à IA.
    $ssrf = MenuImportJob::create([
        'company_id' => $company->id, 'user_id' => $admin->id,
        'source_type' => 'url', 'source_ref' => 'http://127.0.0.1/admin', 'status' => MenuImportJob::STATUS_QUEUED,
    ]);
    (new ExtractMenuWithAiJob($ssrf->id))->handle(app(MenuImportAiProviderInterface::class), app(WebhookUrlGuard::class));
    expect($ssrf->fresh()->status)->toBe(MenuImportJob::STATUS_FAILED)->and($ssrf->fresh()->ai_called_at)->toBeNull();
    $applier->assertDailyLimit($company); // não lança: a cota segue livre

    // IA chamada e falhou: custo já ocorreu.
    $failingProvider = new class implements MenuImportAiProviderInterface
    {
        public function extract(string $sourceType, string $sourceRef, ?string $rawContent = null): array
        {
            throw new RuntimeException('Provedor fora do ar.');
        }
    };
    $job = MenuImportJob::create([
        'company_id' => $company->id, 'user_id' => $admin->id,
        'source_type' => 'image', 'source_ref' => 'menu-imports/fake.png', 'status' => MenuImportJob::STATUS_QUEUED,
    ]);
    (new ExtractMenuWithAiJob($job->id))->handle($failingProvider, app(WebhookUrlGuard::class));
    expect($job->fresh()->status)->toBe(MenuImportJob::STATUS_FAILED)->and($job->fresh()->ai_called_at)->not->toBeNull();

    expect(fn () => $applier->assertDailyLimit($company))->toThrow(ValidationException::class);
});
