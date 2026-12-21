<?php

namespace App\Jobs;

use App\Contracts\MenuImportAiProviderInterface;
use App\Models\MenuImportJob;
use App\Services\ExternalApi\WebhookUrlGuard;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ExtractMenuWithAiJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public readonly int $menuImportJobId)
    {
        $this->onQueue('low');
    }

    public function handle(MenuImportAiProviderInterface $provider, WebhookUrlGuard $urlGuard): void
    {
        $job = MenuImportJob::withoutGlobalScopes()->find($this->menuImportJobId);
        if (! $job || $job->status === MenuImportJob::STATUS_APPLIED) {
            return;
        }

        $job->update(['status' => MenuImportJob::STATUS_EXTRACTING, 'error_message' => null]);

        try {
            $rawContent = null;

            if ($job->source_type === 'url') {
                $refusal = $urlGuard->refusal($job->source_ref);
                if ($refusal !== null) {
                    throw new RuntimeException($refusal);
                }
                $response = Http::timeout(15)->get($job->source_ref);
                if (! $response->successful()) {
                    throw new RuntimeException('Não foi possível acessar a URL informada.');
                }
                $rawContent = mb_substr($response->body(), 0, 200000);
            } elseif (Storage::disk('local')->exists($job->source_ref)) {
                $bytes = Storage::disk('local')->get($job->source_ref);
                $rawContent = $job->source_type === 'image'
                    ? base64_encode($bytes)
                    : mb_substr($bytes, 0, 200000);
            }

            $extracted = $provider->extract($job->source_type, $job->source_ref, $rawContent);
            $sanitized = $this->sanitizePayload($extracted);

            $job->update([
                'status' => MenuImportJob::STATUS_READY_FOR_REVIEW,
                'extracted_payload' => $sanitized,
                'error_message' => null,
            ]);
        } catch (Throwable $e) {
            $job->update([
                'status' => MenuImportJob::STATUS_FAILED,
                'error_message' => mb_substr($e->getMessage(), 0, 500),
            ]);
        }
    }

    /**
     * Remove qualquer HTML/script da saída do modelo antes de gravar para revisão.
     *
     * @param  array<string, mixed>  $payload
     * @return array{categories: list<array<string, mixed>>}
     */
    private function sanitizePayload(array $payload): array
    {
        $categories = [];
        foreach ((array) ($payload['categories'] ?? []) as $cat) {
            $catName = trim(strip_tags((string) ($cat['name'] ?? '')));
            if ($catName === '') {
                continue;
            }

            $products = [];
            foreach ((array) ($cat['products'] ?? []) as $prod) {
                $name = trim(strip_tags((string) ($prod['name'] ?? '')));
                $price = (float) ($prod['price'] ?? 0);
                if ($name === '' || $price < 0) {
                    continue;
                }

                $desc = isset($prod['description']) ? trim(strip_tags((string) $prod['description'])) : null;
                $products[] = [
                    'name' => mb_substr($name, 0, 120),
                    'description' => $desc !== '' ? mb_substr((string) $desc, 0, 500) : null,
                    'price' => round($price, 2),
                    'selected' => true,
                ];
            }

            if ($products !== []) {
                $categories[] = [
                    'name' => mb_substr($catName, 0, 80),
                    'products' => $products,
                ];
            }
        }

        return ['categories' => $categories];
    }
}
