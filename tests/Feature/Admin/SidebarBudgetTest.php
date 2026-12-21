<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Orçamento de informação da sidebar (lei de Hick/Miller): a empresa com tudo ligado e várias filiais
 * não pode voltar a ter dezenas de links, submenus dentro de submenus ou uma linha por filial.
 */
function sidebarBudgetPage(int $branches = 3): array
{
    config([
        'stock.enabled' => true, 'stock.company_ids' => [],
        'finance.enabled' => true, 'finance.company_ids' => [],
    ]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'Orçamento '.uniqid(), 'slug' => 'orc-'.uniqid(), 'order_prefix' => 'ORC', 'active' => true,
        'status' => 'ACTIVE', 'plan' => 'pro', 'pdv_module_enabled' => true, 'waiter_module_enabled' => true,
        'fiscal_notes_enabled' => true, 'kiosk_module_enabled' => true, 'stock_module_enabled' => true,
        'finance_module_enabled' => true,
    ]);
    app()->instance('current.company', $company);

    foreach (range(1, $branches) as $n) {
        Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => "Filial $n", 'address' => 'Rua A, 1', 'city' => 'Maringá', 'state' => 'PR', 'active' => true]);
    }

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    $html = test()->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->getContent();
    preg_match('#<ui-sidebar.*?</ui-sidebar>#s', $html, $match);
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="UTF-8">'.$match[0]);

    return [new DOMXPath($document), $html];
}

test('sidebar do admin com tudo ligado respeita o orçamento de itens', function () {
    [$xpath] = sidebarBudgetPage();

    // Dois níveis no máximo: grupo > item. Nada de submenu dentro de submenu.
    expect($xpath->query('//ui-disclosure[@data-flux-sidebar-group][ancestor::ui-disclosure]')->length)->toBe(0);
    expect($xpath->query('//ui-disclosure[@data-flux-sidebar-group]')->length)->toBeLessThanOrEqual(8);

    // Total de links (abertos ou fechados) e o que aparece sem clicar (itens soltos + grupos abertos).
    expect($xpath->query('//ui-sidebar//a[@href]')->length)->toBeLessThanOrEqual(36);
    $visible = $xpath->query('//a[@href][not(ancestor::ui-disclosure) or ancestor::ui-disclosure[@open]]')->length
        + $xpath->query('//ui-disclosure[@data-flux-sidebar-group]')->length;
    expect($visible)->toBeLessThanOrEqual(20);
});

test('sidebar não cresce com o número de filiais', function () {
    [$few] = sidebarBudgetPage(1);
    $linksWithOne = $few->query('//a[@href]')->length;

    [$many] = sidebarBudgetPage(6);

    expect($many->query('//a[@href]')->length)->toBe($linksWithOne);
});

test('sidebar do admin deixa utilitários no rodapé e não repete o que já é aba', function () {
    [$xpath, $html] = sidebarBudgetPage();

    // Novidades fica fora de qualquer grupo (rodapé fixo).
    $news = $xpath->query('//a[@href="'.route('admin.announcements.index').'"]');
    expect($news->length)->toBe(1)
        ->and($xpath->query('ancestor::ui-disclosure', $news->item(0))->length)->toBe(0);

    // Seções de módulo, filiais e atalhos de criação não são links da sidebar, mas a busca (Ctrl+K) acha todos.
    foreach (['admin.finance.dre', 'admin.stock.counts', 'admin.branches.create', 'admin.products.import'] as $route) {
        expect($xpath->query('//a[@href="'.route($route).'"]')->length)->toBe(0);
        expect($html)->toContain('href="'.route($route).'"');
    }
});
