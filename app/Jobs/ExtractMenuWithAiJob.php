<?php

namespace App\Jobs;

use App\Contracts\MenuImportAiProviderInterface;
use App\Models\MenuImportJob;
use App\Services\Catalog\JotaJaMenu;
use App\Services\Catalog\MenuImportReview;
use App\Services\Catalog\PdfTextExtractor;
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

    public function handle(
        MenuImportAiProviderInterface $provider,
        WebhookUrlGuard $urlGuard,
        ?PdfTextExtractor $pdfExtractor = null,
    ): void {
        $job = MenuImportJob::withoutGlobalScopes()->find($this->menuImportJobId);
        if (! $job || $job->status === MenuImportJob::STATUS_APPLIED) {
            return;
        }

        $job->update(['status' => MenuImportJob::STATUS_EXTRACTING, 'error_message' => null]);

        try {
            $rawContent = null;

            if ($job->source_type === 'url') {
                $rawContent = $this->fetchUrl($job->source_ref, $urlGuard);
            } elseif (Storage::disk('local')->exists($job->source_ref)) {
                $bytes = Storage::disk('local')->get($job->source_ref);

                if ($job->source_type === 'image') {
                    $rawContent = base64_encode($bytes);
                } elseif ($job->source_type === 'pdf') {
                    $pdfText = ($pdfExtractor ?? app(PdfTextExtractor::class))->extract($bytes);
                    if (trim($pdfText) === '') {
                        throw new RuntimeException('Não conseguimos extrair texto desse PDF (ele pode ser uma imagem escaneada ou protegido). Tente enviar uma foto, um link ou um arquivo .txt.');
                    }
                    $rawContent = mb_substr($pdfText, 0, 200000);
                } else {
                    $rawContent = mb_substr($bytes, 0, 200000);
                }
            }

            // A partir daqui há custo: a importação passa a contar na cota diária mesmo se a IA falhar.
            $job->update(['ai_called_at' => now()]);
            $extracted = null;
            if ($job->source_type === 'url') {
                if (JotaJaMenu::supports($job->source_ref)) {
                    $extracted = app(JotaJaMenu::class)->read($rawContent);
                }
                $rawContent = mb_substr($rawContent, 0, 200000);
            }
            $extracted ??= $provider->extract($job->source_type, $job->source_ref, $rawContent);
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

    public function rereadJotaJa(MenuImportJob $job): ?array
    {
        if ($job->source_type !== 'url' || ! JotaJaMenu::supports($job->source_ref)) {
            return null;
        }

        $result = app(JotaJaMenu::class)->read($this->fetchUrl($job->source_ref, app(WebhookUrlGuard::class)));

        return $result ? $this->sanitizePayload($result) : null;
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
            $catName = MenuImportReview::clean($cat['name'] ?? '', 80) ?: 'Geral';
            $products = [];
            foreach ((array) ($cat['products'] ?? []) as $prod) {
                if (is_array($prod)) {
                    $product = MenuImportReview::product($prod);
                    if ($product['name'] !== '') {
                        $products[] = $product;
                    }
                }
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
