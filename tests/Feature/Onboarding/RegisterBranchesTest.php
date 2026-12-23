<?php

use App\Contracts\AsaasServiceInterface;
use App\Livewire\Admin\Setup\Wizard;
use App\Livewire\Onboarding\RegisterForm;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('cadastro salva a matriz e a filial adicional e abre o guia no primeiro acesso', function () {
    Mail::fake();
    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('createCustomer')->once()->andReturn('cus_filiais');
        $mock->shouldNotReceive('createSubscription');
    });

    Livewire::test(RegisterForm::class)
        ->set('companyName', 'Pizzaria Filiais')
        ->set('slug', 'pizzaria-filiais')
        ->call('nextStep')
        ->assertSeeHtml('wire:click="addExtraBranch"')
        ->set('branchName', 'Matriz')
        ->set('branchPhone', '(11) 91234-5678')
        ->call('addExtraBranch')
        ->assertSee('2 filiais no cadastro')
        ->assertSee('Após o teste grátis')
        ->set('extraBranches.0.name', 'Unidade Sul')
        ->set('extraBranches.0.phone', '(11) 98765-4321')
        ->call('nextStep')
        ->set('userName', 'Maria Admin')
        ->set('userEmail', 'maria@pizzariafiliais.com')
        ->set('userPassword', 'SenhaForte1!')
        ->call('nextStep')
        ->set('plan', 'veddi')
        ->set('termsAccepted', true)
        ->set('asaasCpfCnpj', '529.982.247-25')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.dashboard'));

    $company = Company::where('slug', 'pizzaria-filiais')->firstOrFail();
    expect($company->branches()->pluck('phone', 'name')->all())->toEqual([
        'Matriz' => '(11) 91234-5678',
        'Unidade Sul' => '(11) 98765-4321',
    ]);

    $this->get(route('admin.dashboard'))->assertRedirect(route('admin.setup'));
    $this->get(route('admin.setup'))->assertOk()->assertSeeLivewire(Wizard::class)
        ->assertSee('Unidade Sul')
        ->assertDontSee('Ativar conta e adicionar filiais');
});

test('remover uma filial em branco permite avançar mantendo os dados da outra', function () {
    $form = Livewire::test(RegisterForm::class)
        ->set('companyName', 'Padaria Filiais')
        ->set('slug', 'padaria-filiais')
        ->call('nextStep')
        ->set('branchName', 'Matriz')
        ->set('branchPhone', '(11) 91234-5678')
        ->call('addExtraBranch')
        ->call('addExtraBranch')
        ->set('extraBranches.1.name', 'Unidade Norte')
        ->call('nextStep')
        ->assertHasErrors(['extraBranches.0.name' => 'required']);

    $form->call('removeExtraBranch', $form->get('extraBranches')[0]['key'])
        ->assertCount('extraBranches', 1)
        ->assertSet('extraBranches.0.name', 'Unidade Norte')
        ->call('nextStep')
        ->assertHasNoErrors()
        ->assertSet('currentStep', 3);
});
