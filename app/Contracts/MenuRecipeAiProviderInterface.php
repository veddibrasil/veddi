<?php

namespace App\Contracts;

interface MenuRecipeAiProviderInterface
{
    /**
     * Sugere linhas de ficha técnica (produto base) a partir dos produtos importados.
     *
     * @param  list<array{id: int, name: string, category: string, description: string}>  $products
     * @param  list<array{name: string, kind: string, unit: string}>  $existingItems
     * @return array{
     *   products: list<array{
     *     product_id: int,
     *     lines: list<array{
     *       name: string,
     *       kind: string,
     *       unit: string,
     *       quantity: float,
     *       context: string
     *     }>
     *   }>
     * }
     */
    public function suggest(array $products, array $existingItems = []): array;
}
