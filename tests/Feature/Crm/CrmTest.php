<?php

use App\Contracts\EmailMarketingProviderInterface;
use App\Exceptions\EmailProviderException;
use App\Livewire\Admin\Crm\CampaignForm;
use App\Livewire\Admin\Crm\Campaigns;
use App\Livewire\Admin\Crm\CustomerProfile;
use App\Livewire\Admin\Crm\Customers;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Models\Customer;
use App\Models\CustomerEmailSuppression;
use App\Models\Order;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use App\Services\Crm\CrmAutomationService;
use App\Services\Crm\CrmCampaignService;
use App\Services\Crm\CustomerAudienceResolver;
use App\Services\Crm\CustomerConsentService;
use App\Services\Crm\CustomerProfileService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Tests\Fakes\FakeEmailMarketingProvider;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.enabled' => true, 'crm.company_ids' => [], 'marketing.from.address' => 'news@example.test']);
    $this->provider = new FakeEmailMarketingProvider;
    app()->instance(EmailMarketingProviderInterface::class, $this->provider);
});

function crmCompany(string $suffix = 'a'): array
{
    $company = Company::create([
        'name' => 'Loja '.strtoupper($suffix), 'slug' => 'crm-'.$suffix.'-'.uniqid(), 'order_prefix' => 'CR'.strtoupper($suffix),
        'active' => true, 'plan' => 'pro', 'email' => 'loja-'.$suffix.'@example.test',
    ]);
    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Filial', 'address' => 'Rua A', 'city' => 'SP',
        'active' => true, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59',
    ]);

    return [$company, $branch];
}

function crmCustomer(Company $company, string $name, ?string $email = null, bool $optIn = false): Customer
{
    $customer = Customer::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => $name, 'phone' => '4199'.random_int(1000000, 9999999), 'email' => $email,
    ]);

    if ($optIn) {
        $customer->forceFill(['email_marketing_opt_in_at' => now(), 'email_marketing_opt_in_source' => 'manual'])->save();
    }

    return $customer->refresh();
}

function crmOrder(Company $company, Branch $branch, Customer $customer, float $total, string $when, string $channel = 'chat', string $status = 'delivered'): Order
{
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'branch_id' => $branch->id,
        'subtotal' => $total, 'delivery_fee' => 0, 'discount' => 0, 'total' => $total, 'fee' => 0, 'net_value' => $total,
        'status' => $status, 'notes' => '', 'payment_method' => 'pix', 'order_type' => 'pickup', 'channel' => $channel,
    ]);
    Order::withoutGlobalScopes()->whereKey($order->id)->update(['created_at' => now()->parse($when)]);

    return $order->refresh();
}

function crmAdmin(Company $company, string $role = 'company_admin'): User
{
    test()->seed(PermissionSeeder::class);
    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $role, 'branch_id' => null]);
    UserPermissionService::assignRolePermissions($user, $company, $role);
    app()->instance('current.company', $company);

    return $user;
}

test('RFM usa só pedidos próprios confirmados e separa os segmentos', function () {
    [$company, $branch] = crmCompany();
    $champion = crmCustomer($company, 'Campeão');
    $new = crmCustomer($company, 'Novo');
    $atRisk = crmCustomer($company, 'Risco');
    $lost = crmCustomer($company, 'Perdido');
    $ifoodOnly = crmCustomer($company, 'iFood');

    foreach (range(1, 5) as $i) {
        crmOrder($company, $branch, $champion, 20, "-{$i} days");
    }
    crmOrder($company, $branch, $new, 30, '-2 days');
    crmOrder($company, $branch, $new, 30, '-1 day', status: 'cancelled');
    crmOrder($company, $branch, $atRisk, 40, '-60 days');
    crmOrder($company, $branch, $atRisk, 40, '-50 days');
    crmOrder($company, $branch, $lost, 50, '-120 days');
    crmOrder($company, $branch, $ifoodOnly, 70, '-1 day', channel: 'ifood');

    app(CustomerProfileService::class)->refreshCompany($company->id);

    expect($champion->refresh()->rfm_segment)->toBe('champion')
        ->and($champion->orders_count_cached)->toBe(5)
        ->and($champion->total_spent_cents_cached)->toBe(10000)
        ->and($new->refresh()->rfm_segment)->toBe('new')
        ->and($new->orders_count_cached)->toBe(1)
        ->and($atRisk->refresh()->rfm_segment)->toBe('at_risk')
        ->and($lost->refresh()->rfm_segment)->toBe('lost')
        ->and($ifoodOnly->refresh()->rfm_segment)->toBeNull();
});

test('público exige e-mail, opt-in, sem opt-out e fora da lista de descadastro da empresa', function () {
    [$company] = crmCompany('a');
    [$other] = crmCompany('b');
    $ok = crmCustomer($company, 'Ok', 'ok@example.test', true);
    crmCustomer($company, 'Sem consentimento', 'no@example.test');
    crmCustomer($company, 'Sem email', null, true);
    $out = crmCustomer($company, 'Saiu', 'out@example.test', true);
    $out->forceFill(['email_marketing_opt_out_at' => now()])->save();
    $suppressed = crmCustomer($company, 'Bloqueado', 'Bounce@Example.test', true);
    CustomerEmailSuppression::create(['company_id' => $company->id, 'email' => 'bounce@example.test', 'reason' => 'bounce']);
    // Descadastro em outra empresa não vale aqui, e cliente da outra empresa nunca entra.
    CustomerEmailSuppression::create(['company_id' => $other->id, 'email' => 'ok@example.test', 'reason' => 'unsubscribe']);
    crmCustomer($other, 'Outra', 'outra@example.test', true);

    $ids = app(CustomerAudienceResolver::class)->query($company->id, [])->pluck('customers.id')->all();

    expect($ids)->toBe([$ok->id])
        ->and(app(CustomerAudienceResolver::class)->stillEligible($suppressed))->toBeFalse();
});

test('campanha envia uma vez por cliente, com descadastro One-Click e variáveis escapadas', function () {
    [$company] = crmCompany();
    $a = crmCustomer($company, '<b>Ana</b> Souza', 'ana@example.test', true);
    $b = crmCustomer($company, 'Bruno', 'bruno@example.test', true);
    crmCustomer($company, 'Sem aceite', 'x@example.test');

    $campaign = CrmCampaign::create([
        'company_id' => $company->id, 'name' => 'Teste', 'kind' => 'campaign', 'status' => 'draft',
        'email_subject' => 'Oi {{primeiro_nome}}', 'email_body' => "Olá {{nome}}\n\nVenha para a {{loja}} <script>x</script>",
        'segment_filter' => [],
    ]);

    $service = app(CrmCampaignService::class);
    expect($service->dispatch($campaign))->toBe(2)
        ->and($service->dispatch($campaign->refresh()))->toBe(0);

    expect($this->provider->sentTo())->toEqualCanonicalizing(['ana@example.test', 'bruno@example.test']);
    $mail = collect($this->provider->sent)->firstWhere('toEmail', 'ana@example.test');
    expect($mail->subject)->toBe('Oi <b>Ana</b>')
        ->and($mail->html)->toContain('&lt;b&gt;Ana&lt;/b&gt; Souza')
        ->and($mail->html)->not->toContain('<script>')
        ->and($mail->headers['List-Unsubscribe-Post'])->toBe('List-Unsubscribe=One-Click')
        ->and($mail->fromName)->toBe($company->name)
        ->and($mail->replyTo)->toBe($company->email);

    $campaign->refresh();
    expect($campaign->status)->toBe('sent')
        ->and($campaign->sent_count)->toBe(2)
        ->and(CrmCampaignRecipient::where('campaign_id', $campaign->id)->count())->toBe(2);

    // Rodar o job de novo não reenvia.
    $recipient = CrmCampaignRecipient::where('customer_id', $a->id)->first();
    $service->send($recipient->id, $this->provider);
    expect($this->provider->sent)->toHaveCount(2);
});

test('falha permanente marca falha e temporária volta para a fila', function () {
    [$company] = crmCompany();
    crmCustomer($company, 'Perm', 'perm@example.test', true);
    $temp = crmCustomer($company, 'Temp', 'temp@example.test', true);
    $this->provider->failures['perm@example.test'] = EmailProviderException::permanent('recusado');
    $this->provider->failures['temp@example.test'] = EmailProviderException::temporary('timeout');

    $campaign = CrmCampaign::create([
        'company_id' => $company->id, 'name' => 'F', 'kind' => 'campaign', 'status' => 'draft',
        'email_subject' => 'A', 'email_body' => 'B', 'segment_filter' => [],
    ]);

    Illuminate\Support\Facades\Queue::fake();
    $service = app(CrmCampaignService::class);
    expect($service->dispatch($campaign))->toBe(2);

    foreach (CrmCampaignRecipient::where('campaign_id', $campaign->id)->orderBy('id')->get() as $recipient) {
        try {
            $service->send($recipient->id, $this->provider);
        } catch (EmailProviderException $e) {
            expect($e->permanent)->toBeFalse(); // o job relança e a fila tenta de novo
        }
    }

    $statuses = CrmCampaignRecipient::where('campaign_id', $campaign->id)->pluck('status', 'customer_id')->all();
    expect($statuses[$temp->id])->toBe('queued')
        ->and(collect($statuses)->filter(fn ($s) => $s === 'failed')->count())->toBe(1)
        ->and($campaign->refresh()->failed_count)->toBe(1)
        ->and($campaign->status)->toBe('sending');
});

test('descadastro One-Click e pela página valem só para a loja e bloqueiam envios seguintes', function () {
    [$company] = crmCompany();
    $customer = crmCustomer($company, 'Ana', 'Ana@Example.test', true);
    $campaign = CrmCampaign::create([
        'company_id' => $company->id, 'name' => 'T', 'kind' => 'campaign', 'status' => 'sending',
        'email_subject' => 'A', 'email_body' => 'B', 'segment_filter' => [],
    ]);
    $recipient = CrmCampaignRecipient::create([
        'company_id' => $company->id, 'campaign_id' => $campaign->id, 'customer_id' => $customer->id, 'status' => 'sent',
    ]);

    $url = URL::signedRoute('crm.unsubscribe', ['recipient' => $recipient->id]);

    $this->get($url)->assertOk()->assertSee('Não quero mais receber');
    $this->get(str_replace('signature=', 'signature=x', $url))->assertForbidden();

    $this->post($url)->assertOk()->assertSee('Descadastro registrado.');

    expect($customer->refresh()->email_marketing_opt_out_at)->not->toBeNull()
        ->and(CustomerEmailSuppression::where('company_id', $company->id)->where('email', 'ana@example.test')->exists())->toBeTrue();

    // Painel não sobrescreve quem saiu pelo link.
    expect(fn () => app(CustomerConsentService::class)->optIn($customer, 'manual'))->toThrow(RuntimeException::class);

    // O próprio cliente volta pelo link.
    $this->post($url, ['action' => 'resubscribe'])->assertRedirect();
    expect($customer->refresh()->canReceiveEmailMarketing())->toBeTrue();
});

test('automações: reconquista uma vez por cliente e pós-primeiro pedido na janela', function () {
    [$company, $branch] = crmCompany();
    $risk = crmCustomer($company, 'Risco', 'risco@example.test', true);
    crmOrder($company, $branch, $risk, 30, '-50 days');
    $first = crmCustomer($company, 'Primeiro', 'primeiro@example.test', true);
    crmOrder($company, $branch, $first, 30, '-2 days');
    $today = crmCustomer($company, 'Hoje', 'hoje@example.test', true);
    crmOrder($company, $branch, $today, 30, '-2 hours');
    app(CustomerProfileService::class)->refreshCompany($company->id);

    $automations = app(CrmAutomationService::class);
    $automations->ensureDefaults($company);
    CrmCampaign::where('company_id', $company->id)->where('kind', 'automation')->update(['status' => 'active']);

    expect($automations->run())->toBe(2);
    expect($automations->run())->toBe(0);
    expect($this->provider->sentTo())->toEqualCanonicalizing(['risco@example.test', 'primeiro@example.test']);

    // Empresa fora do piloto não roda.
    config(['crm.company_ids' => [999999]]);
    $late = crmCustomer($company, 'Outro risco', 'late@example.test', true);
    crmOrder($company, $branch, $late, 30, '-50 days');
    app(CustomerProfileService::class)->refreshCompany($company->id);
    expect($automations->run())->toBe(0);
});

test('atribuição liga o pedido ao último envio dentro de 7 dias, uma vez só', function () {
    [$company, $branch] = crmCompany();
    $customer = crmCustomer($company, 'Ana', 'ana@example.test', true);
    $campaign = CrmCampaign::create([
        'company_id' => $company->id, 'name' => 'T', 'kind' => 'campaign', 'status' => 'sent',
        'email_subject' => 'A', 'email_body' => 'B', 'segment_filter' => [],
    ]);
    CrmCampaignRecipient::create([
        'company_id' => $company->id, 'campaign_id' => $campaign->id, 'customer_id' => $customer->id,
        'status' => 'sent', 'sent_at' => now()->subDays(2),
    ]);
    $order = crmOrder($company, $branch, $customer, 45.5, '-1 day');
    crmOrder($company, $branch, $customer, 10, '-1 day', channel: 'ifood');

    $service = app(CrmAutomationService::class);
    expect($service->attributeConversions())->toBe(1)
        ->and($service->attributeConversions())->toBe(0);

    $campaign->refresh();
    expect($campaign->attributed_orders_count)->toBe(1)
        ->and($campaign->attributed_revenue_cents)->toBe(4550)
        ->and(CrmCampaignRecipient::first()->converted_order_id)->toBe($order->id);
});

test('telas: admin abre, outra empresa não vê o cliente, sem flag é 404 e sem permissão 403', function () {
    [$company, $branch] = crmCompany('a');
    [$other] = crmCompany('b');
    $mine = crmCustomer($company, 'Meu cliente', 'meu@example.test');
    $foreign = crmCustomer($other, 'Cliente alheio', 'alheio@example.test');
    $admin = crmAdmin($company);

    $this->actingAs($admin);
    Livewire::test(Customers::class)->assertOk()->assertSee('Meu cliente')->assertDontSee('Cliente alheio');
    Livewire::test(CustomerProfile::class, ['customer' => $mine->id])->assertOk();
    Livewire::test(CustomerProfile::class, ['customer' => $foreign->id])->assertNotFound();

    Livewire::test(Campaigns::class)->assertOk()->assertSee('Reconquista');

    config(['crm.company_ids' => [$other->id]]);
    Livewire::test(Customers::class)->assertNotFound();

    config(['crm.company_ids' => []]);
    $manager = User::factory()->create();
    $manager->companies()->attach($company->id, ['role' => 'branch_manager', 'branch_id' => $branch->id]);
    UserPermissionService::assignRolePermissions($manager, $company, 'branch_manager');
    $this->actingAs($manager)->get(route('admin.crm.customers'))->assertForbidden();
});

test('consentimento manual exige confirmação e trocar o e-mail zera o aceite', function () {
    [$company] = crmCompany();
    $customer = crmCustomer($company, 'Ana', 'ana@example.test');
    $this->actingAs(crmAdmin($company));

    Livewire::test(CustomerProfile::class, ['customer' => $customer->id])
        ->call('registerConsent')
        ->assertHasErrors('consentConfirmed')
        ->set('consentConfirmed', true)
        ->call('registerConsent');

    expect($customer->refresh()->canReceiveEmailMarketing())->toBeTrue()
        ->and($customer->email_marketing_opt_in_source)->toBe('manual');

    Livewire::test(CustomerProfile::class, ['customer' => $customer->id])
        ->set('email', 'nova@example.test')
        ->call('saveEmail');

    expect($customer->refresh()->email)->toBe('nova@example.test')
        ->and($customer->canReceiveEmailMarketing())->toBeFalse();
});

test('formulário recusa variável fora da lista e envia para o público certo', function () {
    [$company, $branch] = crmCompany();
    $risk = crmCustomer($company, 'Risco', 'risco@example.test', true);
    crmOrder($company, $branch, $risk, 30, '-50 days');
    $fresh = crmCustomer($company, 'Novo', 'novo@example.test', true);
    crmOrder($company, $branch, $fresh, 30, '-1 day');
    app(CustomerProfileService::class)->refreshCompany($company->id);
    $this->actingAs(crmAdmin($company));

    Livewire::test(CampaignForm::class)
        ->set('name', 'Volta')
        ->set('subject', 'Oi {{telefone}}')
        ->set('body', 'Texto')
        ->call('save')
        ->assertHasErrors('body');

    Livewire::test(CampaignForm::class)
        ->set('name', 'Volta')
        ->set('subject', 'Oi {{primeiro_nome}}')
        ->set('body', 'Saudade!')
        ->set('segments', ['at_risk'])
        ->assertSet('audienceCount', 1)
        ->call('send')
        ->assertRedirect(route('admin.crm.campaigns'));

    expect($this->provider->sentTo())->toBe(['risco@example.test']);
});

test('CRM exclui clientes exclusivos de marketplace, filtra pedidos da ficha e trata revogação manual/resubscribe sem erro 500', function () {
    [$company, $branch] = crmCompany();
    $ownAndMkt = crmCustomer($company, 'Cliente Próprio', 'proprio@example.test', true);
    $ifoodOnly = crmCustomer($company, 'Só iFood', 'ifood@example.test', true);
    crmOrder($company, $branch, $ownAndMkt, 40, '-2 days', channel: 'chat');
    crmOrder($company, $branch, $ownAndMkt, 25, '-1 day', channel: 'ifood');
    crmOrder($company, $branch, $ifoodOnly, 60, '-1 day', channel: 'ifood');

    app(CustomerProfileService::class)->refreshCompany($company->id);

    // Público e listagem excluem cliente exclusivo de marketplace.
    expect(app(CustomerAudienceResolver::class)->query($company->id, [])->pluck('customers.id')->all())
        ->toBe([$ownAndMkt->id]);

    $this->actingAs(crmAdmin($company));
    Livewire::test(Customers::class)
        ->assertSee('Cliente Próprio')
        ->assertDontSee('Só iFood');

    Livewire::test(CustomerProfile::class, ['customer' => $ifoodOnly->id])->assertNotFound();

    // Ficha 360 só mostra pedidos de canais próprios (nunca iFood).
    $profile = app(CustomerProfileService::class)->profile($ownAndMkt);
    expect($profile['orders']->pluck('channel')->all())->toBe(['chat']);

    // Revogação manual no painel permite re-registrar consentimento manual depois.
    Livewire::test(CustomerProfile::class, ['customer' => $ownAndMkt->id])
        ->call('revokeConsent');
    expect($ownAndMkt->refresh()->canReceiveEmailMarketing())->toBeFalse();

    Livewire::test(CustomerProfile::class, ['customer' => $ownAndMkt->id])
        ->set('consentConfirmed', true)
        ->call('registerConsent');
    expect($ownAndMkt->refresh()->canReceiveEmailMarketing())->toBeTrue();

    // Resubscribe via link assinado com bloqueio permanente (bounce) redireciona com aviso, sem 500.
    CustomerEmailSuppression::create(['company_id' => $company->id, 'email' => 'proprio@example.test', 'reason' => 'bounce']);
    $campaign = CrmCampaign::create([
        'company_id' => $company->id, 'name' => 'B', 'kind' => 'campaign', 'status' => 'sent',
        'email_subject' => 'A', 'email_body' => 'B', 'segment_filter' => [],
    ]);
    $recipient = CrmCampaignRecipient::create([
        'company_id' => $company->id, 'campaign_id' => $campaign->id, 'customer_id' => $ownAndMkt->id, 'status' => 'sent',
    ]);
    $url = URL::signedRoute('crm.unsubscribe', ['recipient' => $recipient->id]);
    $this->post($url, ['action' => 'resubscribe'])->assertRedirect()->assertSessionHas('crm_preferences_error');
});
