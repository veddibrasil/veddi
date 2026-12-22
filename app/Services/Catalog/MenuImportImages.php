<?php

namespace App\Services\Catalog;

use App\Models\MenuImportJob;
use Illuminate\Support\Facades\Storage;

final class MenuImportImages
{
    public function forPdf(MenuImportJob $job): array
    {
        if ($job->source_type !== 'pdf' || ! $job->source_ref) {
            return [];
        }
        $images = [];
        foreach ($this->extract(Storage::disk('local')->get($job->source_ref) ?? '') as $photo) {
            $images[hash('sha256', $photo['bytes'])] = $photo['bytes'];
        }

        return $images;
    }

    public function previews(MenuImportJob $job): array
    {
        $previews = [];
        foreach ($this->forPdf($job) as $key => $bytes) {
            $image = imagecreatefromstring($bytes);
            $ratio = min(1, 150 / max(imagesx($image), imagesy($image)));
            $small = imagescale($image, max(1, (int) (imagesx($image) * $ratio)), max(1, (int) (imagesy($image) * $ratio)));
            ob_start();
            try {
                imagejpeg($small, null, 80);
                $previews[$key] = 'data:image/jpeg;base64,'.base64_encode(ob_get_contents());
            } finally {
                ob_end_clean();
            }
        }

        return $previews;
    }

    /**
     * Candidatas para revisão manual. A ordem dos objetos JPEG no PDF
     * não indica a página nem a posição da foto no cardápio.
     *
     * @return list<array{bytes: string, page: int|null}>
     */
    public function extract(string $bytes): array
    {
        if (! str_contains(substr($bytes, 0, 1024), '%PDF-') || ! function_exists('imagejpeg')) {
            return [];
        }

        $images = [];
        $seen = [];
        $offset = 0;
        $remainingPixels = 60_000_000;
        $remainingBytes = 12 * 1024 * 1024;

        while (count($images) < 60 && count($seen) < 500
            && preg_match('/\bstream[ \t]*[\r\n]{1,2}(?=\xff\xd8\xff)/', $bytes, $match, PREG_OFFSET_CAPTURE, $offset)) {
            [$marker, $position] = $match[0];
            $offset = $position + strlen($marker);
            $start = max(0, $position - 4096);
            $header = substr($bytes, $start, $position - $start);
            $object = strrpos($header, 'obj');
            if ($object === false) {
                continue;
            }

            $dictionary = substr($header, $object + 3);
            if (! preg_match('~/Subtype\s*/Image\b~', $dictionary)
                || ! preg_match('~/Filter\s*\[?\s*/DCTDecode\b~', $dictionary)
                || ! preg_match('~/Length\s+(\d{1,8})\b~', $dictionary, $length)) {
                continue;
            }

            $size = (int) $length[1];
            if ($size < 4 || $offset + $size > strlen($bytes) || substr($bytes, $offset + $size - 2, 2) !== "\xff\xd9") {
                continue;
            }

            $jpeg = substr($bytes, $offset, $size);
            $offset += $size;
            $hash = hash('sha256', $jpeg);
            if (isset($seen[$hash])) {
                continue;
            }
            $seen[$hash] = true;

            $info = @getimagesizefromstring($jpeg);
            if (! $info || $info[2] !== IMAGETYPE_JPEG || min($info[0], $info[1]) < 80) {
                continue;
            }

            $pixels = $info[0] * $info[1];
            if ($pixels > min(8_000_000, $remainingPixels)) {
                continue;
            }
            $remainingPixels -= $pixels;

            $clean = $this->reencode($jpeg);
            if ($clean !== '' && strlen($clean) <= $remainingBytes) {
                $remainingBytes -= strlen($clean);
                $images[] = ['bytes' => $clean, 'page' => null];
            }
        }

        return $images;
    }

    // Decodifica e remove metadados e eventuais dados anexados ao JPEG.
    private function reencode(string $jpeg): string
    {
        $image = @imagecreatefromstring($jpeg);
        if (! $image) {
            return '';
        }

        ob_start();
        try {
            return @imagejpeg($image, null, 90) ? (string) ob_get_contents() : '';
        } finally {
            ob_end_clean();
        }
    }
}
