<?php

namespace App\Services\Catalog;

use Illuminate\Support\Str;

/** Relaciona tabelas de preços a listas de sabores codificados em outras páginas. */
final class MenuFlavorCatalog
{
    private const CODE = '/^([A-Z]{1,5})\s*(\d+(?:\.\d+)?)\s*[).:-]\s*(.+)$/u';

    private const HEADING = '/^[\p{Lu}][\p{Lu}\d\s&:–-]{2,}$/u';

    public function enrich(array $menu, string $text): array
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), 'strlen'));
        $sections = [];
        foreach ($lines as $index => $line) {
            if (! preg_match('/^sabores(?:\s+(\d+\s*(?:g|ml|kg)))?\s*:?$/iu', $line, $match)
                || ! preg_match(self::CODE, $lines[$index + 1] ?? '')) {
                continue;
            }
            for ($start = $index - 1; $start >= max(0, $index - 15); $start--) {
                if (preg_match(self::HEADING, $lines[$start])) {
                    $sections[] = [
                        'start' => $start, 'first' => $index + 1,
                        'title' => $lines[$start],
                        'description' => implode(' ', array_slice($lines, $start + 1, $index - $start - 1)),
                        'size' => $this->size($match[1] ?? ''),
                    ];
                    break;
                }
            }
        }
        if (! $sections) {
            return $menu;
        }

        foreach ($sections as $index => &$section) {
            $end = $sections[$index + 1]['start'] ?? count($lines);
            $section['choices'] = $this->choices(array_slice($lines, $section['first'], $end - $section['first']), $section['size']);
        }
        unset($section);

        $categories = [];
        foreach ($menu['categories'] as $category) {
            $title = (string) ($category['name'] ?? '');
            foreach ((array) ($category['products'] ?? []) as $product) {
                if (! is_array($product)) {
                    continue;
                }
                $name = (string) ($product['name'] ?? '');
                $matches = [];
                foreach ($sections as $section) {
                    $quantity = $this->quantity($name, $section['title']);
                    if ($quantity) {
                        $matches[] = [$section, $quantity];
                    }
                }
                $target = $title;
                if (! $matches && preg_match('/^(?:unidade|porção|individual)\b/iu', $name)) {
                    foreach ($sections as $section) {
                        if (array_intersect($this->words($title), $this->words($section['title']))) {
                            $matches[] = [$section, 1];
                        }
                    }
                    if (count($matches) > 1) {
                        $matches = [];
                    }
                } elseif ($matches && empty($product['option_groups']) && empty($product['options'])) {
                    $target = count($matches) > 1 ? 'Combos' : Str::ucfirst(mb_strtolower(preg_replace('/\s+ULTRACONGELAD[AO]S?$/u', '', $matches[0][0]['title'])));
                }

                if ($target !== $title && count($matches) === 1) {
                    foreach ($menu['categories'] as $existing) {
                        $candidate = (string) ($existing['name'] ?? '');
                        $words = $this->words($candidate);
                        if ($words && ! array_diff($words, $this->words($target)) && ! array_diff($this->words($target), $words)) {
                            $target = $candidate;
                            break;
                        }
                    }
                }

                if (empty($product['option_groups']) && empty($product['options'])) {
                    foreach ($matches as [$section, $quantity]) {
                        $size = $this->size($name) ?: $section['size'];
                        $options = $section['choices'][$size] ?? [];
                        if (! $options) {
                            continue;
                        }
                        $label = Str::ucfirst(mb_strtolower(rtrim($section['title'], ':')));
                        $product['option_groups'][] = [
                            'name' => 'Sabores · '.$label.($size ? ' · '.$size : ''),
                            'min' => $quantity, 'max' => $quantity, 'options' => $options,
                        ];
                        if (count($matches) === 1 && $section['description'] !== '' && ! str_contains((string) ($product['description'] ?? ''), $section['description'])) {
                            $product['description'] = trim(($product['description'] ?? '')."\n".$section['description']);
                        }
                    }
                }
                $categories[$target][] = $product;
            }
        }

        $menu['categories'] = [];
        foreach ($categories as $name => $products) {
            $menu['categories'][] = ['name' => $name, 'products' => $products];
        }

        return $menu;
    }

    private function size(string $label): string
    {
        return preg_match('/\b\d+\s*(?:kg|g|ml)\b/iu', $label, $m) ? mb_strtolower(str_replace(' ', '', $m[0])) : '';
    }

    private function words(string $label): array
    {
        $words = str_word_count(strtolower(Str::ascii($label)), 1);

        return array_map(fn ($word) => rtrim($word, 's'), array_filter($words, fn ($word) => strlen($word) > 2));
    }

    private function quantity(string $name, string $title): int
    {
        preg_match_all('/\b(\d+)\s+(\p{L}+)/u', $name, $parts, PREG_SET_ORDER);
        foreach ($parts as [, $quantity, $word]) {
            if (array_intersect($this->words($word), $this->words($title))) {
                return (int) $quantity;
            }
        }

        return 0;
    }

    private function choices(array $lines, string $defaultSize): array
    {
        $choices = [];
        $sizes = [];
        $size = $defaultSize;
        $surcharge = [];
        $lastPrefix = null;
        foreach ($lines as $i => $line) {
            if (preg_match('/^acr[ée]scimo de R\$\s*(\d+[,\.]\d{2}).*?\bcom\s+(\p{L}+)\.?$/iu', $line, $note)) {
                // Alguns PDFs ordenam o título depois do bloco. Exija que o título,
                // a nota de acréscimo e a inicial dos códigos concordem.
                $word = mb_strtolower($note[2]);
                $heading = mb_strtolower(trim($lines[$i + 1] ?? '', ' :'));
                $prefix = $heading === $word.'s' && mb_strtolower((string) $lastPrefix) === mb_substr($word, 0, 1)
                    ? $lastPrefix : null;
                $surcharge[] = [$word, (float) str_replace(',', '.', $note[1]), $prefix];

                continue;
            }
            if (preg_match(self::HEADING, $line) && preg_match(self::CODE, $lines[$i + 1] ?? '')) {
                $size = $this->size($line) ?: $defaultSize;

                continue;
            }
            if (! preg_match(self::CODE, $line, $m)) {
                continue;
            }
            [, $prefix, $number, $name] = $m;
            $lastPrefix = $prefix;
            $sizes[$prefix] ??= $size;
            $description = '';
            $hasDetails = str_ends_with($name, ':');
            for ($next = $i + 1; isset($lines[$next]); $next++) {
                $part = $lines[$next];
                if (! preg_match('/^\p{Ll}/u', $part) || str_contains($part, 'R$')) {
                    break;
                }
                if ($hasDetails) {
                    $description .= ' '.$part;
                } else {
                    $name .= ' '.$part;
                }
            }
            $choices[$sizes[$prefix]][] = [
                'name' => $prefix.$number.') '.rtrim($name, ':'),
                'description' => trim($description), 'price' => 0,
            ];
        }

        foreach ($choices as &$options) {
            foreach ($options as &$option) {
                foreach ($surcharge as [$word, $price, $prefix]) {
                    if (($prefix && preg_match('/^'.preg_quote($prefix, '/').'\d/', $option['name'])) || preg_match('/\b'.preg_quote($word, '/').'s?\b/iu', $option['name'])) {
                        $option['price'] = $price;
                    }
                }
            }
        }

        return $choices;
    }
}
