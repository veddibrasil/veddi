<?php

namespace App\Contracts;

interface GtinLookupInterface
{
    /**
     * Consulta catálogo público de produtos pelo GTIN/EAN (apenas o código numérico é enviado).
     * Retorna null em caso de 404, timeout ou consulta desativada — nunca trava o cadastro manual.
     *
     * @return array{
     *   gtin: string,
     *   name: string,
     *   brand: ?string,
     *   unit: ?string,
     *   quantity_value: ?float,
     *   purchase_unit_name: ?string,
     *   source: string,
     * }|null
     */
    public function find(string $gtin, ?int $companyId = null): ?array;
}
