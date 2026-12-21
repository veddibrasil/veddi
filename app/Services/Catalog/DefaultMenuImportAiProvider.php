<?php

namespace App\Services\Catalog;

use App\Contracts\MenuImportAiProviderInterface;
use Illuminate\Support\Facades\Http;

/**
 * Provedor padrão de extração de cardápio com IA (M-Card-3, onda 4).
 * Quando VEDDI_AI_ENDPOINT/KEY/MODEL estão configurados, usa o endpoint multimodal com saída JSON estrita;
 * caso contrário, aplica parser textual estruturado como fallback local sem erro.
 */
class DefaultMenuImportAiProvider implements MenuImportAiProviderInterface
{
    public function extract(string $sourceType, string $sourceRef, ?string $rawContent = null): array
    {
        $endpoint = (string) config('ai.endpoint', '');
        $key = (string) config('ai.key', '');
        $model = (string) config('ai.model', '');

        if ($endpoint !== '' && $key !== '' && $model !== '') {
            $prompt = 'Extraia o cardápio como JSON estrito {"categories":[{"name":"...","products":[{"name":"...","description":"...","price":19.90}]}]}. Sem markdown, sem dados pessoais.';
            $payload = [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $prompt],
                    ['role' => 'user', 'content' => mb_substr((string) ($rawContent ?: $sourceRef), 0, 12000)],
                ],
                'temperature' => 0.1,
            ];

            $response = Http::withToken($key)->timeout(30)->post($endpoint, $payload);
            if ($response->successful()) {
                $content = (string) data_get($response->json(), 'choices.0.message.content', '');
                $decoded = json_decode($content, true);
                if (is_array($decoded) && isset($decoded['categories']) && is_array($decoded['categories'])) {
                    return $decoded;
                }
            }
        }

        // Fallback determinístico: extrai linhas no formato "Nome - R$ 25,90" ou "Nome 25.90".
        $text = strip_tags((string) ($rawContent ?? ''));
        $products = [];
        foreach (preg_split('/\R+/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^(.+?)\s*(?:[-–—:]\s*)?(?:R\$\s*)?(\d{1,4}[.,]\d{2})\s*$/u', $line, $m)) {
                $name = trim($m[1]);
                $price = (float) str_replace(',', '.', $m[2]);
                if (mb_strlen($name) >= 2 && $price >= 0) {
                    $products[] = [
                        'name' => mb_substr($name, 0, 120),
                        'description' => null,
                        'price' => round($price, 2),
                    ];
                }
            }
        }

        return [
            'categories' => $products !== []
                ? [['name' => 'Cardápio importado', 'products' => $products]]
                : [],
        ];
    }
}
