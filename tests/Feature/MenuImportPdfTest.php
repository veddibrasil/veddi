<?php

use App\Contracts\MenuImportAiProviderInterface;
use App\Jobs\ExtractMenuWithAiJob;
use App\Models\Company;
use App\Models\MenuImportJob;
use App\Models\User;
use App\Services\Catalog\DefaultMenuImportAiProvider;
use App\Services\Catalog\PdfTextExtractor;
use App\Services\ExternalApi\WebhookUrlGuard;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function makeMinimalCmapPdf(): string
{
    // CMap estilo Canva (2-byte CIDFont com beginbfchar + beginbfrange)
    $cmap = <<<'CMAP'
/CIDInit /ProcSet findresource begin
12 dict begin
begincmap
1 begincodespacerange
<0000> <FFFF>
endcodespacerange
4 beginbfchar
<0001> <0020>
<0002> <0024>
<0003> <002C>
<0004> <003A>
endbfchar
3 beginbfrange
<0010> <0019> <0030>
<0020> <0039> <0041>
<0040> <0059> <0061>
endbfrange
endcmap
end
end
CMAP;
    $cmapStream = gzcompress($cmap);

    // "CALDOS" na linha 1; "Caldo Verde: R$ 21,00" em dois blocos BT na mesma linha visual (estilo Canva)
    $content = implode("\n", [
        'q',
        '1 0 0 1 50 700 cm',
        'BT',
        '/F1 16 Tf',
        '1 0 0 -1 0 20 Tm',
        '<00220020002B0023002E0032> Tj', // CALDOS
        'ET',
        'BT',
        '/F1 12 Tf',
        '1 0 0 -1 0 50 Tm',
        '<0022> Tj', // C
        'ET',
        'BT',
        '/F1 12 Tf',
        '1 0 0 -1 8 50 Tm',
        '<0040004B0043004E0001003500440051004300440004000100310002000100120011000300100010> Tj', // aldo Verde: R$ 21,00
        'ET',
        'Q',
    ]);
    $contentStream = gzcompress($content);

    return "%PDF-1.4\n"
        ."1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
        ."2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n"
        ."3 0 obj\n<< /Type /Page /Parent 2 0 R /Resources << /Font << /F1 4 0 R >> >> /Contents 6 0 R >>\nendobj\n"
        ."4 0 obj\n<< /Type /Font /Subtype /Type0 /Encoding /Identity-H /ToUnicode 5 0 R >>\nendobj\n"
        ."5 0 obj\n<< /Filter /FlateDecode /Length ".strlen($cmapStream)." >>\nstream\n{$cmapStream}\nendstream\nendobj\n"
        ."6 0 obj\n<< /Filter /FlateDecode /Length ".strlen($contentStream)." >>\nstream\n{$contentStream}\nendstream\nendobj\n"
        ."%%EOF\n";
}

function makeImageOnlyPdf(): string
{
    $content = "q\n100 0 0 100 0 0 cm\n/Im1 Do\nQ\n";

    return "%PDF-1.4\n"
        ."1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
        ."2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n"
        ."3 0 obj\n<< /Type /Page /Parent 2 0 R /Contents 4 0 R >>\nendobj\n"
        ."4 0 obj\n<< /Length ".strlen($content)." >>\nstream\n{$content}\nendstream\nendobj\n"
        ."%%EOF\n";
}

test('PdfTextExtractor extrai texto de PDF gerado pelo DomPDF e de PDF CIDFont com ToUnicode CMap', function () {
    $extractor = new PdfTextExtractor;

    $dompdfBytes = Pdf::loadHTML('<h1>LANCHES</h1><p>X-Bacon - R$ 29,90</p><p>Suco Natural - R$ 12,00</p>')->output();
    $dompdfText = $extractor->extract($dompdfBytes);

    expect($dompdfText)
        ->toContain('LANCHES')
        ->toContain('X-Bacon - R$ 29,90')
        ->toContain('Suco Natural - R$ 12,00');

    $cmapText = $extractor->extract(makeMinimalCmapPdf());
    expect($cmapText)
        ->toContain('CALDOS')
        ->toContain('Caldo Verde: R$ 21,00');

    expect($extractor->extract(makeImageOnlyPdf()))->toBe('');
    expect($extractor->extract('não é um pdf'))->toBe('');
});

test('ExtractMenuWithAiJob extrai itens de PDF real sem IA configurada e coloca para revisão', function () {
    Storage::fake('local');
    config(['ai.endpoint' => '', 'ai.key' => '', 'ai.model' => '']);

    $company = Company::create([
        'name' => 'Empresa PDF '.uniqid(),
        'slug' => 'empresa-pdf-'.uniqid(),
        'order_prefix' => 'PD',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'veddi',
    ]);
    $user = User::factory()->create();

    $pdfBytes = makeMinimalCmapPdf();
    Storage::disk('local')->put('menu-imports/cardapio.pdf', $pdfBytes);

    $job = MenuImportJob::create([
        'company_id' => $company->id,
        'user_id' => $user->id,
        'source_type' => 'pdf',
        'source_ref' => 'menu-imports/cardapio.pdf',
        'status' => MenuImportJob::STATUS_QUEUED,
    ]);

    (new ExtractMenuWithAiJob($job->id))->handle(
        app(MenuImportAiProviderInterface::class),
        app(WebhookUrlGuard::class),
    );

    $job->refresh();
    expect($job->status)->toBe(MenuImportJob::STATUS_READY_FOR_REVIEW)
        ->and($job->error_message)->toBeNull()
        ->and($job->extracted_payload['categories'])->toHaveCount(1)
        ->and($job->extracted_payload['categories'][0]['name'])->toBe('Caldos')
        ->and($job->extracted_payload['categories'][0]['products'][0]['name'])->toBe('Caldo Verde')
        ->and($job->extracted_payload['categories'][0]['products'][0]['price'])->toBe(21);
});

test('ExtractMenuWithAiJob falha com mensagem clara em PDF sem texto selecionável e não gasta a cota', function () {
    Storage::fake('local');

    $company = Company::create([
        'name' => 'Empresa PDF '.uniqid(),
        'slug' => 'empresa-pdf-'.uniqid(),
        'order_prefix' => 'PD',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'veddi',
    ]);
    $user = User::factory()->create();

    Storage::disk('local')->put('menu-imports/escaneado.pdf', makeImageOnlyPdf());

    $job = MenuImportJob::create([
        'company_id' => $company->id,
        'user_id' => $user->id,
        'source_type' => 'pdf',
        'source_ref' => 'menu-imports/escaneado.pdf',
        'status' => MenuImportJob::STATUS_QUEUED,
    ]);

    (new ExtractMenuWithAiJob($job->id))->handle(
        app(MenuImportAiProviderInterface::class),
        app(WebhookUrlGuard::class),
    );

    $job->refresh();
    expect($job->status)->toBe(MenuImportJob::STATUS_FAILED)
        ->and($job->ai_called_at)->toBeNull()
        ->and($job->error_message)->toContain('extrair texto desse PDF');
});

test('DefaultMenuImportAiProvider fallback lê preços com milhar, linha seguinte, notas e categorias de preço único', function () {
    config(['ai.endpoint' => '', 'ai.key' => '', 'ai.model' => '']);
    $provider = new DefaultMenuImportAiProvider;

    $menuText = <<<'TXT'
REFEIÇÕES
Unidade 300g: R$26,00
60 REFEIÇÕES: R$1.410,00
R$23,50 unidade
Acréscimo de R$2,00 por unidade com peixe

KIT 5 REFEIÇÕES + 5 CALDOS
R$225,00

CALDOS
10 CALDOS: R$ 200,00 (R$ 20,00 por unidade)

PIZZAS - R$ 26,00
Pizza Marguerita Congelada
Pizza Calabresa Congelada
Pizza Frango com Cream Cheese

Avenida Brasil 1000
(44) 9 9992-8186
@cardapio
TXT;

    $result = $provider->extract('pdf', 'menu-imports/teste.pdf', $menuText);
    $allProducts = collect($result['categories'])->flatMap(fn ($c) => $c['products'])->keyBy('name');

    expect($allProducts->get('Unidade 300g')['price'] ?? null)->toBe(26.0)
        ->and($allProducts->get('60 REFEIÇÕES')['price'] ?? null)->toBe(1410.0)
        ->and($allProducts->get('KIT 5 REFEIÇÕES + 5 CALDOS')['price'] ?? null)->toBe(225.0)
        ->and($allProducts->get('10 CALDOS')['price'] ?? null)->toBe(200.0)
        ->and($allProducts->get('Pizza Marguerita Congelada')['price'] ?? null)->toBe(26.0)
        ->and($allProducts->get('Pizza Calabresa Congelada')['price'] ?? null)->toBe(26.0)
        ->and($allProducts->get('Pizza Frango com Cream Cheese')['price'] ?? null)->toBe(26.0)
        ->and($allProducts->has('Acréscimo de'))->toBeFalse();
});

test('DefaultMenuImportAiProvider com IA configurada envia image_url multimodal e aceita JSON em bloco markdown', function () {
    config([
        'ai.endpoint' => 'https://ai.example.test/v1/chat/completions',
        'ai.key' => 'test-key',
        'ai.model' => 'gpt-4o-mini',
    ]);

    Http::fake([
        'https://ai.example.test/*' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => "```json\n{\"categories\":[{\"name\":\"Lanches\",\"products\":[{\"name\":\"X-Tudo\",\"description\":\"Completo\",\"price\":32.5}]}]}\n```",
                ],
            ]],
        ], 200),
    ]);

    $provider = new DefaultMenuImportAiProvider;
    $result = $provider->extract('image', 'menu-imports/foto.png', base64_encode('fake-png-bytes'));

    expect($result['categories'][0]['products'][0]['name'])->toBe('X-Tudo')
        ->and($result['categories'][0]['products'][0]['price'])->toBe(32.5);

    Http::assertSent(function ($request) {
        $userContent = data_get($request->data(), 'messages.1.content');

        return is_array($userContent)
            && data_get($userContent, '1.type') === 'image_url'
            && str_starts_with((string) data_get($userContent, '1.image_url.url'), 'data:image/png;base64,');
    });
});
