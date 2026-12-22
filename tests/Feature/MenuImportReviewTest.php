<?php

use App\Contracts\MenuImportAiProviderInterface;
use App\Jobs\ExtractMenuWithAiJob;
use App\Livewire\Admin\Products\Import;
use App\Models\Branch;
use App\Models\Company;
use App\Models\MenuImportJob;
use App\Models\Product;
use App\Models\ProductChannelPrice;
use App\Models\User;
use App\Services\Catalog\MenuImportApplierService;
use App\Services\ExternalApi\WebhookUrlGuard;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['ai.menu_import_enabled' => true, 'catalog.channel_prices.enabled' => true, 'catalog.channel_prices.company_ids' => []]);
    $this->seed(PermissionSeeder::class);
    $this->company = Company::create(['name' => 'Loja', 'slug' => 'loja-teste', 'order_prefix' => 'LJ', 'active' => true, 'status' => 'ACTIVE', 'plan' => 'veddi', 'pdv_module_enabled' => true]);
    app()->instance('current.company', $this->company);
    $user = User::factory()->create();
    $user->companies()->attach($this->company, ['role' => 'company_admin']);
    $this->actingAs($user);
    $this->job = MenuImportJob::create([
        'company_id' => $this->company->id, 'user_id' => $user->id, 'source_type' => 'text',
        'source_ref' => 'test.txt', 'status' => MenuImportJob::STATUS_QUEUED,
    ]);
});

test('revisa os detalhes extraídos, altera somente os marcados e grava opções e canais', function () {
    $branch = Branch::create(['company_id' => $this->company->id, 'name' => 'Matriz', 'active' => true, 'address' => 'Rua A', 'city' => 'Curitiba', 'state' => 'PR', 'phone' => '41999990000', 'opens_at' => '09:00:00', 'closes_at' => '23:00:00']);
    Storage::fake('local');
    Storage::disk('local')->put('test.txt', 'Cardápio');
    $provider = Mockery::mock(MenuImportAiProviderInterface::class);
    $provider->shouldReceive('extract')->once()->andReturn(['categories' => [['name' => 'Combos', 'products' => [
        ['name' => 'X-Salada', 'price' => 'R$ 20,00', 'promo_price' => 18, 'description' => '<b>Completo</b>', 'barcode' => '00123', 'prep_time_minutes' => 15,
            'channel_prices' => ['pdv' => 21], 'option_groups' => [
                ['name' => 'Bebida', 'min' => 1, 'max' => 1, 'options' => [['name' => '<i>Suco</i>', 'price' => 2]]],
            ]],
        ['name' => 'Sopa', 'price' => null],
    ]]]]);
    (new ExtractMenuWithAiJob($this->job->id))->handle($provider, app(WebhookUrlGuard::class));
    $page = Livewire::test(Import::class)->call('selectJob', $this->job->id)
        ->assertSee('Edição em massa')->assertSet('reviewRows.0.description', 'Completo')
        ->assertSet('reviewRows.0.option_groups.0.options.0.name', 'Suco')
        ->assertSet('reviewRows.1.price', null);
    $page->call('editOptions', 0, 0)->assertCount('reviewRows.0.option_groups.0.options', 2)
        ->call('editOptions', 0, 0, 1, true)->assertCount('reviewRows.0.option_groups.0.options', 1)
        ->call('editOptions', 0)->assertCount('reviewRows.0.option_groups', 2)
        ->call('editOptions', 0, 1, null, true)->assertCount('reviewRows.0.option_groups', 1)
        ->call('applyImport')->assertHasErrors('rows')
        ->set('reviewRows.1.selected', false)
        ->set('bulkField', 'price')->set('bulkMode', 'percent_up')->set('bulkValue', '10')
        ->call('applyBulk')->assertSet('reviewRows.0.price', 22)->assertSet('reviewRows.1.price', null)
        ->set('bulkField', 'availability.pdv')->set('bulkValue', '0')->call('applyBulk')
        ->assertSet('reviewRows.1.availability.pdv', true)
        ->set('bulkField', 'channel_prices.chat')->set('bulkMode', 'fixed_up')->set('bulkValue', '3')->call('applyBulk')
        ->set('reviewRows.0.option_groups.0.options.0.price', '3.50')
        ->call('applyImport')->assertHasNoErrors();
    $product = Product::sole();
    expect($product->standardPrice())->toBe(18.0)
        ->and($product->price)->toBe('22.00')
        ->and($product->barcode)->toBe('00123')
        ->and($product->prep_time_minutes)->toBe(15)
        ->and($product->available_in_pdv)->toBeFalse()
        ->and($product->branches()->sole()->id)->toBe($branch->id)
        ->and($product->optionGroups()->sole()->options()->sole()->additional_price)->toBe('3.50')
        ->and(ProductChannelPrice::where('channel', 'chat')->sole()->value)->toBe('25.00')
        ->and(ProductChannelPrice::where('channel', 'pdv')->sole()->value)->toBe('21.00');
});

test('bloqueia promoção inválida e grupos inconsistentes antes de gravar e aceita variações', function () {
    $this->job->update(['status' => MenuImportJob::STATUS_READY_FOR_REVIEW]);
    $service = app(MenuImportApplierService::class);
    $base = ['name' => 'Pizza', 'price' => 20];
    $group = ['name' => 'Tamanho', 'min' => 1, 'max' => 1, 'options' => [['name' => 'Grande', 'price' => 45]]];
    foreach ([$base + ['promo_price' => 21], $base + ['option_groups' => [['min' => 2] + $group]], ['name' => 'Sem preço', 'price' => null]] as $bad) {
        expect(fn () => $service->apply($this->company, $this->job, [$base, $bad]))->toThrow(ValidationException::class);
    }
    expect(Product::count())->toBe(0);
    config(['catalog.channel_prices.enabled' => false]);
    App\Services\Catalog\ProductPriceResolver::flushAll();
    $service->apply($this->company, $this->job, [['name' => 'Pizza', 'price' => 0, 'is_variant' => true, 'option_groups' => [$group], 'channel_prices' => ['pdv' => 9], 'availability' => ['totem' => true]]]);
    expect(Product::sole()->is_variant)->toBeTrue()->and(Product::sole()->available_in_totem)->toBeFalse()->and(ProductChannelPrice::count())->toBe(0);
});

test('revisão e aplicação recusam importação de outra empresa', function () {
    $other = Company::create(['name' => 'Outra', 'slug' => 'outra-loja', 'order_prefix' => 'OT', 'active' => true, 'status' => 'ACTIVE', 'plan' => 'veddi']);
    $this->job->update(['status' => MenuImportJob::STATUS_READY_FOR_REVIEW]);
    app()->instance('current.company', $other);
    auth()->user()->companies()->attach($other, ['role' => 'company_admin']);
    expect(fn () => Livewire::test(Import::class)->call('selectJob', $this->job->id))->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
    expect(fn () => app(MenuImportApplierService::class)->apply($other, $this->job, [['name' => 'Pizza', 'price' => 35]]))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(Product::withoutGlobalScopes()->count())->toBe(0);
});

test('desconto percentual acompanha o reajuste do preço base na revisão em massa', function () {
    config(['ai.endpoint' => '']);
    $payload = (new App\Services\Catalog\DefaultMenuImportAiProvider)->extract('text', 'menu.txt', "Pizza R$ 40,00\nDesconto: 15%");
    $this->job->update(['status' => MenuImportJob::STATUS_READY_FOR_REVIEW, 'extracted_payload' => $payload]);
    Livewire::test(Import::class)->call('selectJob', $this->job->id)
        ->assertSet('reviewRows.0.promo_type', 'percentage')->assertSet('reviewRows.0.promo_price', 15)
        ->set('bulkField', 'promo_price')->set('bulkMode', 'percentage')->set('bulkValue', '20')->call('applyBulk')
        ->set('bulkField', 'price')->set('bulkMode', 'fixed_up')->set('bulkValue', '10')->call('applyBulk')
        ->call('applyImport')->assertHasNoErrors();
    expect(Product::sole()->standardPrice())->toBe(40.0);
});

test('normaliza códigos de barras e impede duplicação no lote ou no catálogo da empresa', function () {
    $this->job->update(['status' => MenuImportJob::STATUS_READY_FOR_REVIEW]);
    $service = app(MenuImportApplierService::class);
    $row = ['name' => 'Suco', 'price' => 10, 'barcode' => '00 456'];
    $duplicate = ['barcode' => '00456'] + $row;
    expect(fn () => $service->apply($this->company, $this->job, [$row, $duplicate]))->toThrow(ValidationException::class);
    $service->apply($this->company, $this->job, [$row]);
    expect(Product::sole()->barcode)->toBe('00456');
    $next = $this->job->replicate();
    $next->save();
    expect(fn () => $service->apply($this->company, $next, [$duplicate]))->toThrow(ValidationException::class);
});

test('releitura local preserva a prévia se faltar o arquivo e grava detalhes dos complementos sem outra importação', function () {
    Storage::fake('local');
    $this->job->update(['status' => MenuImportJob::STATUS_READY_FOR_REVIEW, 'extracted_payload' => [
        'categories' => [['name' => 'Pratos', 'products' => [['name' => 'Anterior', 'price' => 10]]]],
    ]]);
    $page = Livewire::test(Import::class)->call('selectJob', $this->job->id)
        ->assertSee('Reler arquivo')->call('rereadFile')->assertHasErrors('rows')->assertSet('reviewRows.0.name', 'Anterior');
    Storage::disk('local')->put('test.txt', "PRATOS\nBowl R$ 20,00\nArroz, frango e salada\nEscolha até 2 molhos:\n- Verde: salsa e alho + R$ 1,50");
    $page->call('rereadFile')->assertHasNoErrors()->assertSee('Arroz, frango e salada')
        ->set('expandedRow', 0)->assertSet('reviewRows.0.option_groups.0.options.0.description', 'salsa e alho')
        ->call('applyImport')->assertHasNoErrors();
    $option = Product::sole()->optionGroups()->sole()->options()->sole();
    expect($option->description)->toBe('salsa e alho')->and($option->additional_price)->toBe('1.50')
        ->and(MenuImportJob::count())->toBe(1);
});

test('lê o catálogo JotaJá após o corte antigo do HTML e grava detalhes e fotos apenas dos itens confirmados', function () {
    Illuminate\Support\Facades\Queue::fake();
    config(['external_api.webhooks.allow_private_hosts' => true]);
    $url = 'https://app.jotaja.com/loja';
    $base = ['Nome' => 'Combo', 'Categoria' => 'Combos', 'Valor' => 35, 'UsarValorPromocional' => true, 'ValorExibicao' => 30, 'QtdOpcionais' => 1, 'Descricao' => 'Bebida e lanche', 'Imagem' => 'produtos/12/a.jpg'];
    $items = [['Id' => 1] + $base, ['Id' => 2, 'Nome' => 'Outro'] + $base, ['Id' => 3, 'Nome' => 'Suco', 'QtdOpcionais' => 0] + $base];
    $html = str_repeat(' ', 210000).'<script id="__NEXT_DATA__" type="application/json">'.json_encode(['props' => ['pageProps' => ['produtosAPI' => $items]]]).'</script>';
    $endpoint = 'https://app-secproxy.jotaja.com/secproxy/Produtos/ById?produtoId=';
    Illuminate\Support\Facades\Http::preventStrayRequests();
    Illuminate\Support\Facades\Http::fake([
        $url => Illuminate\Support\Facades\Http::response($html),
        $endpoint.'1' => Illuminate\Support\Facades\Http::response(['produto' => ['Id' => 1, 'OpcionaisProdutos' => [
            ['Nome' => 'Bebidas', 'Obrigatorio' => true, 'Minimo' => 1, 'Maximo' => 2, 'OpcionaisItensProdutos' => [
                ['Nome' => 'Verde', 'Descricao' => 'Couve e limão', 'Valor' => 2.50], ['Nome' => 'Antigo', 'Deletado' => true],
            ]],
            ['Nome' => 'Lanche', 'Obrigatorio' => true, 'QtdEscolha' => 1, 'OpcionaisItensProdutos' => [['Nome' => 'Natural']]],
        ]]]),
        $endpoint.'2' => Illuminate\Support\Facades\Http::response('', 503),
    ]);
    $this->job->update(['source_type' => 'url', 'source_ref' => $url]);
    (new ExtractMenuWithAiJob($this->job->id))->handle(app(MenuImportAiProviderInterface::class), app(WebhookUrlGuard::class));
    Livewire::test(Import::class)->call('selectJob', $this->job->id)->assertSee('Reler link')
        ->assertSet('reviewRows.0.description', 'Bebida e lanche')->assertSet('reviewRows.0.promo_price', 30)
        ->assertSet('reviewRows.0.option_groups.0.max', '2')->assertSet('reviewRows.0.option_groups.1.min', '1')
        ->assertCount('reviewRows.0.option_groups.0.options', 1)
        ->assertSet('reviewRows.1.selected', false)->assertSet('reviewRows.1.missing_groups', true)
        ->set('reviewRows.2.import_photo', false)->call('applyImport')->assertHasNoErrors();
    expect(Product::count())->toBe(2)
        ->and(Product::where('name', 'Combo')->sole()->optionGroups()->where('name', 'Bebidas')->sole()->options()->sole()->description)->toBe('Couve e limão');
    Illuminate\Support\Facades\Queue::assertPushed(App\Jobs\ImportMenuPhoto::class, 1);
});

test('a revisão antiga é recuperada com os detalhes sem criar outra importação', function () {
    Storage::fake('local');
    Storage::disk('local')->put('test.txt', "PRATOS\nBowl R$ 20,00\nArroz, frango e salada\nAdicionais:\n- Ovo + R$ 2,00");
    $this->job->update(['status' => 'ready_for_review', 'extracted_payload' => ['categories' => [['name' => 'Pratos', 'products' => [['name' => 'Bowl', 'price' => 20, 'description' => '']]]]]]);
    Livewire::test(Import::class)->call('selectJob', $this->job->id)->assertSet('reviewRows.0.description', 'Arroz, frango e salada')
        ->assertSet('reviewRows.0.option_groups.0.options.0.name', 'Ovo');
    expect(MenuImportJob::count())->toBe(1);
});

test('a foto do PDF só é copiada depois da seleção e da confirmação', function () {
    Storage::fake('local');
    Storage::fake('s3');
    Illuminate\Support\Facades\Queue::fake();
    $image = imagecreatetruecolor(120, 120);
    ob_start();
    imagejpeg($image);
    $bytes = ob_get_clean();
    Storage::disk('local')->put('arquivo.pdf', "%PDF-1.7\n1 0 obj\n<</Subtype/Image/Filter /DCTDecode/Length ".strlen($bytes).">>\nstream\n".$bytes."\nendstream\nendobj");
    $this->job->update(['status' => 'ready_for_review', 'source_type' => 'pdf', 'source_ref' => 'arquivo.pdf', 'extracted_payload' => ['categories' => [['name' => 'Pratos', 'products' => [['name' => 'Bowl', 'price' => 20, 'option_groups' => []]]]]]]);
    $page = Livewire::test(Import::class)->call('selectJob', $this->job->id)->set('expandedRow', 0)->assertSee('Sem foto')->assertSet('reviewRows.0.pdf_photo', '');
    $key = array_key_first(app(App\Services\Catalog\MenuImportImages::class)->previews($this->job));
    $page->set('reviewRows.0.pdf_photo', $key)->call('applyImport')->assertHasNoErrors();
    $product = Product::sole();
    expect($product->image_path)->toBeNull();
    Illuminate\Support\Facades\Queue::assertPushed(App\Jobs\ImportMenuPhoto::class, function ($queued) {
        $queued->handle(app(WebhookUrlGuard::class));

        return true;
    });
    Storage::disk('s3')->assertExists($product->fresh()->image_path);
})->skip(! function_exists('imagejpeg'));

test('atualiza o link antigo na primeira revisão e mantém os detalhes quando o site falha', function () {
    config(['external_api.webhooks.allow_private_hosts' => true]);
    $url = 'https://app.jotaja.com/loja';
    $data = ['props' => ['pageProps' => ['produtosAPI' => [
        ['Id' => 1, 'Nome' => 'Prato', 'Descricao' => 'Arroz e feijão', 'Valor' => 18, 'Imagem' => 'produtos/a.jpg'],
    ]]]];
    Illuminate\Support\Facades\Http::preventStrayRequests();
    Illuminate\Support\Facades\Http::fake([$url => Illuminate\Support\Facades\Http::sequence()
        ->push('<script id="__NEXT_DATA__">'.json_encode($data).'</script>')
        ->pushStatus(503)]);
    $original = ['categories' => [['name' => 'Pratos', 'products' => [['name' => 'Prato', 'price' => 18]]]]];
    $this->job->update(['source_type' => 'url', 'source_ref' => $url, 'status' => 'ready_for_review', 'extracted_payload' => $original]);
    $page = Livewire::test(Import::class)->call('selectJob', $this->job->id)
        ->assertSet('reviewRows.0.description', 'Arroz e feijão')->assertSet('reviewRows.0.import_photo', true);
    expect($this->job->fresh()->extracted_payload['categories'][0]['products'][0]['photo_url'])->toBe('https://imagens.jotaja.com/produtos/a.jpg');
    $page->set('reviewRows.0.description', 'Minha edição')->call('rereadFile')->assertHasErrors('rows')
        ->assertSet('reviewRows.0.description', 'Minha edição');
    expect(MenuImportJob::count())->toBe(1);
});

test('preserva centavos, distingue totais de preços por unidade e confere o preço salvo', function () {
    $group = ['name' => 'Refeições', 'min' => 10, 'max' => 10, 'options' => [['name' => 'Frango', 'price' => 0]]];
    $variable = ['name' => 'Refeições', 'min' => 60, 'max' => 100, 'options' => [['name' => 'Frango', 'price' => '23,50'], ['name' => 'Peixe', 'price' => '25,50']]];
    $this->job->update(['status' => 'ready_for_review', 'extracted_payload' => ['categories' => [['name' => 'Pratos', 'products' => [
        ['name' => 'Avulso', 'price' => 'R$ 25,50'],
        ['name' => '10 REFEIÇÕES', 'price' => '250,00', 'option_groups' => [$group]],
        ['name' => 'Kit misto', 'price' => 225, 'option_groups' => [array_merge($group, ['min' => 5, 'max' => 5]), array_merge($group, ['name' => 'Caldos', 'min' => 5, 'max' => 5])]],
        ['name' => 'Combo variável', 'price' => null, 'selected' => false, 'option_groups' => [$variable]],
    ]]]]]);
    Livewire::test(Import::class)->call('selectJob', $this->job->id)
        ->assertSet('reviewRows.0.price', 25.5)->assertSet('reviewRows.1.price', 250)
        ->assertSee('10 × R$ 25,00 = R$ 250,00')->assertSee('Total do combo de R$ 225,00')
        ->assertSee('R$ 23,50 a R$ 25,50 por unidade')->assertSet('reviewRows.3.price', null)
        ->call('applyImport')->assertHasNoErrors();
    expect(Product::where('name', 'Avulso')->sole()->price)->toBe('25.50')
        ->and(Product::where('name', '10 REFEIÇÕES')->sole()->price)->toBe('250.00')
        ->and(Product::where('name', 'Kit misto')->sole()->price)->toBe('225.00')
        ->and(Product::count())->toBe(3);
});
