<?php

namespace App\Jobs;

use App\Models\MenuImportJob;
use App\Models\Product;
use App\Services\Catalog\MenuImportImages;
use App\Services\ExternalApi\WebhookUrlGuard;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ImportMenuPhoto implements ShouldQueue
{
    use Queueable;

    private const MAX_BYTES = 5 * 1024 * 1024;

    public function __construct(public int $companyId, public int $productId, public string $url, public ?int $pdfJobId = null)
    {
        $this->onQueue('low');
    }

    public static function allowed(string $url): bool
    {
        return preg_match('~\Ahttps://imagens\.jotaja\.com/produtos/(?:[0-9]+/)?[A-Za-z0-9-]+\.(?:jpe?g|png)\z~', $url) === 1;
    }

    public function handle(WebhookUrlGuard $guard): void
    {
        if (! function_exists('imagejpeg')) {
            return;
        }

        $query = Product::where('company_id', $this->companyId)->whereKey($this->productId)
            ->where(fn ($q) => $q->whereNull('image_path')->orWhere('image_path', ''));

        if (! $query->exists()) {
            return;
        }

        if ($this->pdfJobId !== null) {
            $job = MenuImportJob::withoutGlobalScopes()->where('company_id', $this->companyId)
                ->where('status', MenuImportJob::STATUS_APPLIED)->where('source_type', 'pdf')->find($this->pdfJobId);
            $jpeg = $job ? (app(MenuImportImages::class)->forPdf($job)[$this->url] ?? null) : null;
        } else {
            if (! self::allowed($this->url) || $guard->refusal($this->url) !== null) {
                return;
            }
            $jpeg = $this->download();
        }
        if ($jpeg === null) {
            return;
        }

        $disk = Storage::disk('s3');
        $path = 'products/'.Str::uuid().'.jpg';
        $saved = false;
        try {
            if (! $disk->put($path, $jpeg)) {
                return;
            }

            // O lojista pode ter definido uma foto durante o download.
            $saved = DB::transaction(function () use ($query, $path) {
                $product = $query->lockForUpdate()->first();

                return $product && $product->update(['image_path' => $path]);
            });
        } finally {
            if (! $saved) {
                $disk->delete($path);
            }
        }
    }

    private function download(): ?string
    {
        $response = Http::withoutRedirecting()->timeout(12)
            ->withOptions(['stream' => true, 'read_timeout' => 8, 'decode_content' => false])
            ->get($this->url);

        try {
            if (! $response->ok() || (int) $response->header('Content-Length') > self::MAX_BYTES) {
                return null;
            }

            $bytes = Utils::copyToString($response->toPsrResponse()->getBody(), self::MAX_BYTES + 1);
        } finally {
            $response->close();
        }

        if (strlen($bytes) > self::MAX_BYTES) {
            return null;
        }

        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)
            || $info[0] * $info[1] > 8_000_000) {
            return null;
        }

        $image = @imagecreatefromstring($bytes);
        if (! $image) {
            return null;
        }

        ob_start();
        try {
            return @imagejpeg($image, null, 90) && ob_get_length() > 0 ? ob_get_contents() : null;
        } finally {
            ob_end_clean();
        }
    }
}
