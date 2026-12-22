<?php

use App\Services\Catalog\MenuImportImages;

function menuPdfPhoto(int $color = 0, int $width = 120): string
{
    $image = imagecreatetruecolor($width, 100);
    imagefill($image, 0, 0, $color);
    ob_start();
    imagejpeg($image);

    return ob_get_clean();
}

function menuPdfObject(string $jpeg, int $number = 1): string
{
    $size = strlen($jpeg);

    return "{$number} 0 obj\n<</Subtype/Image/Filter /DCTDecode/Length {$size}>>\nstream\r\n{$jpeg}\nendstream\nendobj\n";
}

it('retorna fotos JPEG sem duplicatas, metadados ou página presumida', function () {
    $jpeg = menuPdfPhoto();
    $jpeg = substr_replace($jpeg, "\xff\xfe\x00\x09privado", 2, 0);
    $pdf = "%PDF-1.7\n".menuPdfObject($jpeg).menuPdfObject($jpeg, 2);

    $images = (new MenuImportImages)->extract($pdf);

    expect($images)->toHaveCount(1)
        ->and($images[0]['page'])->toBeNull()
        ->and($images[0]['bytes'])->not->toContain('privado')
        ->and(getimagesizefromstring($images[0]['bytes'])[2])->toBe(IMAGETYPE_JPEG);
})->skip(! function_exists('imagejpeg'));

it('ignora arquivos inválidos, ícones, streams corrompidos e outros objetos', function () {
    $object = menuPdfObject(menuPdfPhoto());
    $pdf = "%PDF-1.7\n".menuPdfObject(menuPdfPhoto(width: 32))
        .menuPdfObject("\xff\xd8\xffinvalido\xff\xd9")
        .str_replace('/Image', '/Form', $object)
        .substr($object, 0, -40);

    expect((new MenuImportImages)->extract($object))->toBe([])
        ->and((new MenuImportImages)->extract($pdf))->toBe([]);
})->skip(! function_exists('imagejpeg'));

it('limita a revisão a sessenta fotos por PDF', function () {
    $pdf = "%PDF-1.7\n";
    for ($i = 1; $i <= 65; $i++) {
        $pdf .= menuPdfObject(menuPdfPhoto($i * 0x030303), $i);
    }

    expect((new MenuImportImages)->extract($pdf))->toHaveCount(60);
})->skip(! function_exists('imagejpeg'));
