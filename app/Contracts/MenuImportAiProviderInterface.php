<?php

namespace App\Contracts;

interface MenuImportAiProviderInterface
{
    /**
     * Extrai categorias e produtos estruturados a partir de imagem, PDF ou URL.
     *
     * @return array{
     *   categories: list<array{
     *     name: string,
     *     products: list<array{
     *       name: string,
     *       description: ?string,
     *       price: float,
     *       options?: list<array{name: string, required?: bool, items: list<array{name: string, price: float}>}>
     *     }>
     *   }>
     * }
     */
    public function extract(string $sourceType, string $sourceRef, ?string $rawContent = null): array;
}
