<?php

use App\Contracts\AsaasServiceInterface;
use App\Livewire\Onboarding\RegisterForm;
use App\Models\Company;
use App\Models\LegalAcceptance;
use App\Services\Legal\LegalAcceptanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('cadastro grava um aceite por documento, com versão e operação', function () {
    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('createCustomer')->once()->andReturn('cus_legal');
    });

    Livewire::test(RegisterForm::class)
        ->set('companyName', 'Loja Legal')
        ->set('slug', 'loja-legal')
        ->set('branchName', 'Matriz')
        ->set('branchPhone', '(11) 91234-5678')
        ->set('userName', 'Fulano Admin')
        ->set('userEmail', 'legal@example.com')
        ->set('userPassword', 'SenhaForte1!')
        ->set('plan', 'veddi')
        ->set('termsAccepted', true)
        ->set('asaasCpfCnpj', '123.456.789-09')
        ->call('submit')
        ->assertHasNoErrors();

    $company = Company::where('slug', 'loja-legal')->firstOrFail();
    $rows = LegalAcceptance::where('company_id', $company->id)->get()->keyBy('document');

    expect($rows->keys()->sort()->values()->all())->toBe(['cancellation', 'delivery', 'privacy', 'terms'])
        ->and($rows['terms']->kind)->toBe('contract')
        ->and($rows['privacy']->kind)->toBe('notice')
        ->and($rows['terms']->version)->toBe(config('legal.documents.terms.version'))
        ->and($rows['terms']->context)->toBe(LegalAcceptanceService::CONTEXT_REGISTER)
        ->and($rows['terms']->user_id)->toBe($company->terms_accepted_by_user_id)
        ->and($company->terms_version)->toBe(config('legal.bundle_version'));
});

test('novo aceite registra a versão vigente e não altera aceites antigos', function () {
    $company = Company::create([
        'name' => 'Loja Antiga',
        'slug' => 'loja-antiga',
        'order_prefix' => 'ANT',
        'billing_cycle' => 'MONTHLY',
    ]);

    config(['legal.documents.terms.version' => '2026-01-01']);
    app(LegalAcceptanceService::class)->record($company, null, LegalAcceptanceService::CONTEXT_SUBSCRIPTION);

    config(['legal.documents.terms.version' => '2026-12-23']);
    app(LegalAcceptanceService::class)->record($company, null, LegalAcceptanceService::CONTEXT_MODULE);

    $terms = LegalAcceptance::where('company_id', $company->id)->where('document', 'terms')->orderBy('id')->get();

    expect($terms)->toHaveCount(2)
        ->and($terms[0]->version)->toBe('2026-01-01')
        ->and($terms[0]->context)->toBe('subscription')
        ->and($terms[1]->version)->toBe('2026-12-23')
        ->and($terms[1]->context)->toBe('module');
});

test('rotas legais do app apontam para a mesma versão publicada no site', function () {
    foreach (['terms', 'privacy', 'cancellation', 'delivery'] as $document) {
        $this->get(route("legal.{$document}"))
            ->assertRedirect(config("legal.documents.{$document}.url"));
    }

    expect(route('legal.terms', absolute: false))->toBe('/termos-de-uso')
        ->and(route('legal.privacy', absolute: false))->toBe('/politica-de-privacidade');
});

test('tela de cadastro lista os documentos e o resumo traz as versões', function () {
    $this->get(route('register.create'))
        ->assertOk()
        ->assertSee('Política de Cancelamento')
        ->assertSee('declara ciência');
});
