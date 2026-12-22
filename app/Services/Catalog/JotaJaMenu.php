<?php

namespace App\Services\Catalog;

use App\Jobs\ImportMenuPhoto;
use App\Services\ExternalApi\WebhookUrlGuard;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

final class JotaJaMenu
{
    public static function supports(string $url): bool
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST)) === 'app.jotaja.com';
    }

    public function read(string $html): ?array
    {
        if (! preg_match('~<script\\b[^>]*\\bid=["\']__NEXT_DATA__["\'][^>]*>(.*?)</script>~is', $html, $match)) {
            return null;
        }
        $items = json_decode($match[1], true, 64)['props']['pageProps']['produtosAPI'] ?? null;
        if (! is_array($items) || ! $items) {
            return null;
        }

        $products = [];
        foreach ($items as $item) {
            if (! is_array($item) || empty($item['Id']) || empty($item['Nome']) || ! empty($item['Deletado'])) {
                continue;
            }
            $category = trim((string) ($item['Categoria'] ?? '')) ?: 'Geral';
            $price = MenuImportReview::amount($item['Valor'] ?? null);
            if (! ($price > 0)) {
                $price = MenuImportReview::amount($item['ValorProduto'] ?? null);
            }
            if (! ($price > 0) && empty($item['QtdOpcionais']) && empty($item['ApartirDe'])) {
                $price = MenuImportReview::amount($item['ValorExibicao'] ?? null);
            }
            if (! $price && in_array(mb_strtolower($category), ['informação', 'informações', 'avisos'], true)) {
                continue;
            }
            $item['base_price'] = $price;
            $products[(int) $item['Id']] = $item;
        }
        $groups = $this->details($products);
        $categories = [];
        foreach ($products as $id => $item) {
            $category = trim((string) ($item['Categoria'] ?? '')) ?: 'Geral';
            $price = $item['base_price'];
            $shown = MenuImportReview::amount($item['ValorExibicao'] ?? null);
            $image = 'https://imagens.jotaja.com/'.ltrim((string) ($item['Imagem'] ?? ''), '/');
            $options = $groups[$id] ?? [];
            $missing = ! isset($groups[$id]) && ! empty($item['QtdOpcionais']);
            $categories[$category][] = [
                'name' => $item['Nome'], 'description' => $item['Descricao'] ?? '',
                'price' => $price > 0 ? $price : null,
                'promo_price' => empty($item['ApartirDe']) && $shown > 0 && $shown < $price && ! empty($item['UsarValorPromocional']) ? $shown : null,
                'active' => ($item['Ativo'] ?? true) && ($item['StatusProduto']['Status'] ?? 'EM ESTOQUE') === 'EM ESTOQUE',
                'option_groups' => $options, 'missing_groups' => $missing,
                'selected' => ! $missing && $price > 0,
                'photo_url' => ImportMenuPhoto::allowed($image) ? $image : null,
            ];
        }

        $result = [];
        foreach ($categories as $name => $rows) {
            $result[] = ['name' => $name, 'products' => $rows];
        }

        return $result ? ['categories' => $result] : null;
    }

    private function details(array $items): array
    {
        $endpoint = 'https://app-secproxy.jotaja.com/secproxy/Produtos/ById';
        $ids = array_keys(array_filter($items, fn ($item) => ! empty($item['QtdOpcionais'])));
        if (! $ids || app(WebhookUrlGuard::class)->refusal($endpoint)) {
            return [];
        }

        $groups = [];
        $deadline = microtime(true) + 27;
        foreach (array_chunk($ids, 10) as $batch) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $responses = Http::pool(function ($pool) use ($batch, $endpoint) {
                foreach ($batch as $id) {
                    $pool->as((string) $id)->withoutRedirecting()->connectTimeout(2)->timeout(4)
                        ->get($endpoint, ['produtoId' => $id]);
                }
            }, 5);
            foreach ($responses as $id => $response) {
                if (! $response instanceof Response || ! $response->successful()) {
                    continue;
                }
                $detail = $response->json('produto');
                if ((int) ($detail['Id'] ?? 0) !== (int) $id || ! is_array($detail['OpcionaisProdutos'] ?? null)) {
                    continue;
                }
                $groups[$id] = [];
                foreach ($detail['OpcionaisProdutos'] as $group) {
                    if (! empty($group['Deletado']) || ! ($group['Ativo'] ?? true)) {
                        continue;
                    }
                    $options = [];
                    foreach ($group['OpcionaisItensProdutos'] ?? [] as $option) {
                        if (! empty($option['Deletado']) || empty($option['Nome'])) {
                            continue;
                        }
                        $options[] = ['name' => $option['Nome'], 'description' => $option['Descricao'] ?? '',
                            'active' => $option['Ativo'] ?? true, 'price' => $option['Valor'] ?? 0];
                    }
                    // A JotaJá também devolve grupos vazios de observações livres.
                    if (! $options) {
                        continue;
                    }
                    $max = (int) ($group['Maximo'] ?? 0) ?: max(1, (int) ($group['QtdEscolha'] ?? 1));
                    $min = (int) ($group['Minimo'] ?? 0);
                    if (! $min && ! empty($group['Obrigatorio'])) {
                        $min = ! empty($group['EscolherQuantidade']) ? 1 : $max;
                    }
                    $groups[$id][] = ['name' => $group['Nome'] ?? 'Opções', 'min' => $min, 'max' => $max, 'options' => $options];
                }
            }
        }

        return $groups;
    }
}
