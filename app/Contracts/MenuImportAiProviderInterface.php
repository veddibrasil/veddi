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
     *       price: ?float,
     *       promo_price?: ?float,
     *       promo_type?: 'fixed'|'percentage',
     *       active?: bool,
     *       is_variant?: bool,
     *       barcode?: ?string,
     *       prep_time_minutes?: ?int,
     *       channel_prices?: array<string,float>,
     *       option_groups?: list<array{name:string,min:int,max:int,options:list<array{name:string,price:float,description?:string,active?:bool}>}>,
     *       options?: list<array{name: string, required?: bool, items: list<array{name: string, price: float}>}>
     *     }>
     *   }>
     * }
     */
    public function extract(string $sourceType, string $sourceRef, ?string $rawContent = null): array;
}
