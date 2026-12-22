<?php

use App\Jobs\ImportMenuPhoto;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\ExternalApi\WebhookUrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('s3');
    Http::preventStrayRequests();
    $this->guard = Mockery::mock(WebhookUrlGuard::class);
    $this->guard->allows('refusal')->andReturnNull()->byDefault();
    $company = Company::create(['name' => 'Loja', 'slug' => 'loja', 'order_prefix' => 'LJ', 'status' => 'ACTIVE', 'plan' => 'veddi']);
    $category = ProductCategory::create(['company_id' => $company->id, 'name' => 'Pratos', 'sort_order' => 1]);
    $this->product = Product::create(['company_id' => $company->id, 'product_category_id' => $category->id, 'name' => 'Prato', 'price' => 20, 'sort_order' => 1]);
    $this->job = new ImportMenuPhoto($company->id, $this->product->id, 'https://imagens.jotaja.com/produtos/12/a-B2.png');
    $this->png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
});

it('aceita somente os caminhos de fotos da JotaJá', function () {
    $base = 'https://imagens.jotaja.com/produtos/';
    expect(ImportMenuPhoto::allowed($base.'1.jpg'))->toBeTrue()
        ->and(ImportMenuPhoto::allowed($base.'123/aa-1.jpeg'))->toBeTrue()
        ->and(ImportMenuPhoto::allowed($this->job->url))->toBeTrue();

    foreach (['../a.jpg', 'foo/a.jpg', '1/2/a.jpg', '1.jpg?q=1', "a.jpg\n", 'a.svg'] as $suffix) {
        expect(ImportMenuPhoto::allowed($base.$suffix))->toBeFalse();
    }

    expect(ImportMenuPhoto::allowed('http://imagens.jotaja.com/produtos/1.jpg'))->toBeFalse()
        ->and(ImportMenuPhoto::allowed('https://imagens.jotaja.com.evil.test/produtos/1.jpg'))->toBeFalse();
});

it('salva a foto em JPEG e não a baixa outra vez', function () {
    Http::fake([$this->job->url => Http::response($this->png.'dados privados')]);
    $this->job->handle($this->guard);
    $this->job->handle($this->guard);
    Http::assertSentCount(1);
    $path = $this->product->fresh()->image_path;
    expect($this->job->queue)->toBe('low')
        ->and($path)->toMatch('~^products/[a-f0-9-]{36}\.jpg$~');
    $photo = Storage::disk('s3')->get($path);
    expect(getimagesizefromstring($photo)[2])->toBe(IMAGETYPE_JPEG)
        ->and($photo)->not->toContain('dados privados');
})->skip(! function_exists('imagejpeg'));

it('não baixa fotos de outra empresa ou recusadas pelo guard', function () {
    Http::fake();
    $wrongCompany = clone $this->job;
    $wrongCompany->companyId++;
    $this->guard->expects('refusal')->once()->andReturn('Bloqueado');
    $wrongCompany->handle($this->guard);
    $this->job->handle($this->guard);
    Http::assertNothingSent();
})->skip(! function_exists('imagejpeg'));

it('recusa redirecionamentos, arquivos inválidos, excesso de bytes e de pixels', function () {
    Http::fakeSequence()
        ->push($this->png, 302, ['Location' => 'https://example.org'])
        ->push('invalido')
        ->push($this->png.str_repeat('x', 5242880))
        ->push(substr_replace($this->png, pack('NN', 4000, 4000), 16, 8));
    for ($i = 0; $i < 4; $i++) {
        $this->job->handle($this->guard);
    }
    expect($this->product->fresh()->image_path)->toBeNull()
        ->and(Storage::disk('s3')->allFiles())->toBeEmpty();
})->skip(! function_exists('imagejpeg'));

it('preserva a foto escolhida durante o download e limpa a cópia', function () {
    Http::fake(function () {
        $this->product->update(['image_path' => 'products/manual.jpg']);

        return Http::response($this->png);
    });
    $this->job->handle($this->guard);
    expect($this->product->fresh()->image_path)->toBe('products/manual.jpg')
        ->and(Storage::disk('s3')->allFiles())->toBeEmpty();
})->skip(! function_exists('imagejpeg'));

it('remove a foto do disco se o produto recusar a atualização', function () {
    Http::fake([$this->job->url => Http::response($this->png)]);
    Product::updating(fn () => false);
    $this->job->handle($this->guard);

    expect($this->product->fresh()->image_path)->toBeNull()
        ->and(Storage::disk('s3')->allFiles())->toBeEmpty();
})->skip(! function_exists('imagejpeg'));
