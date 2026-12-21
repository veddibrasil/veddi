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
                $rawContent = mb_substr($this->fetchUrl($job->source_ref, $urlGuard), 0, 200000);
            } elseif (Storage::disk('local')->exists($job->source_ref)) {
                $bytes = Storage::disk('local')->get($job->source_ref);
                $rawContent = $job->source_type === 'image'
                    ? base64_encode($bytes)
                    : mb_substr($bytes, 0, 200000);
            }

            // A partir daqui há custo: a importação passa a contar na cota diária mesmo se a IA falhar.
            $job->update(['ai_called_at' => now()]);
            $extracted = $provider->extract($job->source_type, $job->source_ref, $rawContent);
            $sanitized = $this->sanitizePayload($extracted);

            if ($sanitized['categories'] === []) {
                throw new RuntimeException('Não encontramos itens com nome e preço nesse conteúdo. Tente outro link, uma foto mais nítida ou o cardápio em texto.');
            }

            $job->update([
                'status' => MenuImportJob::STATUS_READY_FOR_REVIEW,
                'extracted_payload' => $sanitized,
                'error_message' => null,
            ]);
        } catch (Throwable $e) {
            // Só as mensagens próprias (RuntimeException) vão para a tela; erro de biblioteca/HTTP fica genérico.
            $job->update([
                'status' => MenuImportJob::STATUS_FAILED,
                'error_message' => $e instanceof RuntimeException
                    ? mb_substr($e->getMessage(), 0, 500)
                    : 'Não foi possível ler esse cardápio agora. Tente de novo ou use outro link ou arquivo.',
            ]);
            report($e);
        }
    }

    /**
     * Busca a URL seguindo no máximo 3 redirecionamentos, validando cada destino contra SSRF
     * (um redirect para IP interno burlaria a checagem feita só na URL inicial).
     */
    private function fetchUrl(string $url, WebhookUrlGuard $urlGuard): string
    {
        for ($hop = 0; $hop <= 3; $hop++) {
            $refusal = $urlGuard->refusal($url);
            if ($refusal !== null) {
                throw new RuntimeException($refusal);
            }

            $response = Http::timeout(15)->withOptions(['allow_redirects' => false])->get($url);

            if ($response->redirect()) {
                $location = (string) $response->header('Location');
                if ($location === '') {
                    break;
                }
                $url = $this->absoluteUrl($url, $location);

                continue;
            }

            if (! $response->successful()) {
                throw new RuntimeException('Não foi possível acessar a URL informada.');
            }

            return $response->body();
        }

        throw new RuntimeException('A URL redireciona demais ou para um destino inválido.');
    }

    private function absoluteUrl(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $p = parse_url($base);
        $origin = ($p['scheme'] ?? 'https').'://'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '');

        return str_starts_with($location, '/') ? $origin.$location : $origin.'/'.ltrim($location, '/');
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
