<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\DeliverySetting;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Services\ExternalApi\ApiCredentialService;
use Illuminate\Support\Facades\DB;

/**
 * Empresa com API liberada, filial aberta 24 h (entrega com frete fixo de R$ 5 e as quatro formas da API),
 * um produto simples e um com grupo de opção obrigatório. Devolve também a chave em texto.
 */
function apiFixture(string $suffix = 'a', array $companyOverrides = []): array
{
    config(['external_api.enabled' => true, 'external_api.company_ids' => []]);

    $company = Company::create(array_merge([
        'name' => "Empresa {$suffix}",
        'slug' => "empresa-{$suffix}-".uniqid(),
        'email' => "empresa-{$suffix}@example.com",
        'order_prefix' => 'API',
        'active' => true,
        'status' => 'ACTIVE',
    ], $companyOverrides));
    app()->instance('current.company', $company);

    $methods = ['cash', 'card_on_receipt', 'pix_on_receipt', 'pix_online'];
    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => "Filial {$suffix}",
        'address' => 'Rua A, 1',
        'city' => 'Maringá',
        'phone' => '(44) 3000-0000',
        'active' => true,
        'opens_at' => '00:00:00',
        'closes_at' => '23:59:59',
        'payment_methods' => ['chat' => ['delivery' => $methods, 'pickup' => $methods]],
    ]);

    DeliverySetting::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id,
        'fee_type' => 'flat', 'flat_fee' => 5.0, 'minimum_order_value' => 0, 'active' => true,
    ]);

    $category = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Lanches', 'active' => true, 'sort_order' => 1,
    ]);

    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'product_category_id' => $category->id,
        'name' => "Burger {$suffix}", 'price' => 25.0, 'active' => true,
        'available_in_delivery' => true, 'sort_order' => 1,
    ]);

    $combo = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'product_category_id' => $category->id,
        'name' => "Combo {$suffix}", 'price' => 30.0, 'active' => true,
        'available_in_delivery' => true, 'sort_order' => 2,
    ]);

    $group = ProductOptionGroup::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Bebida', 'total_qty' => 1, 'min_qty' => 1, 'sort_order' => 1,
    ]);
    $coke = ProductOption::create(['product_option_group_id' => $group->id, 'name' => 'Coca', 'active' => true, 'additional_price' => 4.0, 'max_qty' => 1, 'sort_order' => 1]);
    $juice = ProductOption::create(['product_option_group_id' => $group->id, 'name' => 'Suco', 'active' => true, 'additional_price' => 0, 'max_qty' => 1, 'sort_order' => 2]);
    DB::table('option_group_product')->insert(['product_id' => $combo->id, 'product_option_group_id' => $group->id, 'sort_order' => 1]);

    DB::table('branch_product')->insert([
        ['branch_id' => $branch->id, 'product_id' => $product->id, 'available' => 1],
        ['branch_id' => $branch->id, 'product_id' => $combo->id, 'available' => 1],
    ]);

    $issued = app(ApiCredentialService::class)->issue($company, branch: $branch);

    return [
        'company' => $company, 'branch' => $branch, 'category' => $category,
        'product' => $product, 'combo' => $combo, 'group' => $group, 'coke' => $coke, 'juice' => $juice,
        'credential' => $issued['credential'], 'token' => $issued['token'],
    ];
}

function apiHeaders(array $ctx, array $extra = []): array
{
    return array_merge(['Authorization' => 'Bearer '.$ctx['token'], 'Accept' => 'application/json'], $extra);
}

/** Corpo de pedido de retirada em dinheiro (1 burger + 1 combo com Coca = 25 + 34 = 59). */
function apiOrderBody(array $ctx, array $overrides = []): array
{
    return array_replace_recursive([
        'branch_id' => $ctx['branch']->id,
        'external_id' => 'conv-1',
        'order_type' => 'pickup',
        'customer' => ['name' => 'Ana Teste', 'phone' => '44999990000'],
        'items' => [
            ['product_id' => $ctx['product']->id, 'quantity' => 1],
            ['product_id' => $ctx['combo']->id, 'quantity' => 1, 'options' => [
                ['group_id' => $ctx['group']->id, 'option_id' => $ctx['coke']->id, 'quantity' => 1],
            ]],
        ],
        'payment' => ['method' => 'cash'],
    ], $overrides);
}
