<?php

namespace App\Support\Stock;

use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\OrderSupplyRule;
use App\Models\StockItem;

class DefaultStockTemplates
{
    /**
     * Catálogo versionado de kits iniciais por segmento de food service.
     * Instalação idempotente por nome: nunca sobrescreve nem duplica itens já cadastrados.
     *
     * @return array<string, array{
     *   label: string,
     *   description: string,
     *   items: list<array{
     *     key: string,
     *     name: string,
     *     kind: string,
     *     unit: string,
     *     purchase_unit_name: string,
     *     purchase_unit_factor: float,
     *     location: string,
     *     packaging_rule?: array{quantity: float, context: string}
     *   }>
     * }>
     */
    public static function kits(): array
    {
        return [
            'delivery_packaging' => [
                'label' => 'Embalagens e Descartáveis (Delivery)',
                'description' => 'Itens usados na expedição e entrega de pedidos.',
                'items' => [
                    ['key' => 'sacola_delivery', 'name' => 'Sacola kraft / plástica', 'kind' => 'packaging', 'unit' => 'un', 'purchase_unit_name' => 'pacote 50', 'purchase_unit_factor' => 50, 'location' => 'Embalagens', 'packaging_rule' => ['quantity' => 1, 'context' => 'to_go']],
                    ['key' => 'guardanapo', 'name' => 'Guardanapo', 'kind' => 'disposable', 'unit' => 'un', 'purchase_unit_name' => 'pacote 100', 'purchase_unit_factor' => 100, 'location' => 'Embalagens', 'packaging_rule' => ['quantity' => 2, 'context' => 'to_go']],
                    ['key' => 'caixa_delivery', 'name' => 'Caixa delivery', 'kind' => 'packaging', 'unit' => 'un', 'purchase_unit_name' => 'pacote 50', 'purchase_unit_factor' => 50, 'location' => 'Embalagens'],
                    ['key' => 'copo_descartavel', 'name' => 'Copo descartável', 'kind' => 'disposable', 'unit' => 'un', 'purchase_unit_name' => 'cento', 'purchase_unit_factor' => 100, 'location' => 'Embalagens'],
                    ['key' => 'canudo', 'name' => 'Canudo biodegradável', 'kind' => 'disposable', 'unit' => 'un', 'purchase_unit_name' => 'cento', 'purchase_unit_factor' => 100, 'location' => 'Embalagens'],
                    ['key' => 'sache_ketchup', 'name' => 'Sachê ketchup', 'kind' => 'disposable', 'unit' => 'un', 'purchase_unit_name' => 'caixa 150', 'purchase_unit_factor' => 150, 'location' => 'Embalagens'],
                    ['key' => 'sache_maionese', 'name' => 'Sachê maionese', 'kind' => 'disposable', 'unit' => 'un', 'purchase_unit_name' => 'caixa 150', 'purchase_unit_factor' => 150, 'location' => 'Embalagens'],
                    ['key' => 'sache_mostarda', 'name' => 'Sachê mostarda', 'kind' => 'disposable', 'unit' => 'un', 'purchase_unit_name' => 'caixa 150', 'purchase_unit_factor' => 150, 'location' => 'Embalagens'],
                    ['key' => 'lacre_seguranca', 'name' => 'Lacre de segurança', 'kind' => 'packaging', 'unit' => 'un', 'purchase_unit_name' => 'rolo 500', 'purchase_unit_factor' => 500, 'location' => 'Embalagens'],
                    ['key' => 'papel_acoplado', 'name' => 'Papel acoplado', 'kind' => 'packaging', 'unit' => 'un', 'purchase_unit_name' => 'pacote 400', 'purchase_unit_factor' => 400, 'location' => 'Embalagens'],
                ],
            ],
            'cleaning' => [
                'label' => 'Limpeza e Higiene',
                'description' => 'Materiais essenciais para cozinha, salão e manipulação.',
                'items' => [
                    ['key' => 'detergente', 'name' => 'Detergente neutro', 'kind' => 'cleaning', 'unit' => 'ml', 'purchase_unit_name' => 'galão 5L', 'purchase_unit_factor' => 5000, 'location' => 'Limpeza'],
                    ['key' => 'agua_sanitaria', 'name' => 'Água sanitária', 'kind' => 'cleaning', 'unit' => 'ml', 'purchase_unit_name' => 'galão 5L', 'purchase_unit_factor' => 5000, 'location' => 'Limpeza'],
                    ['key' => 'desengordurante', 'name' => 'Desengordurante', 'kind' => 'cleaning', 'unit' => 'ml', 'purchase_unit_name' => 'galão 5L', 'purchase_unit_factor' => 5000, 'location' => 'Limpeza'],
                    ['key' => 'alcool_70', 'name' => 'Álcool 70%', 'kind' => 'cleaning', 'unit' => 'ml', 'purchase_unit_name' => 'L', 'purchase_unit_factor' => 1000, 'location' => 'Limpeza'],
                    ['key' => 'papel_toalha', 'name' => 'Papel toalha interfolha', 'kind' => 'cleaning', 'unit' => 'un', 'purchase_unit_name' => 'fardo 1000', 'purchase_unit_factor' => 1000, 'location' => 'Limpeza'],
                    ['key' => 'saco_lixo', 'name' => 'Saco de lixo 100L', 'kind' => 'cleaning', 'unit' => 'un', 'purchase_unit_name' => 'pacote 50', 'purchase_unit_factor' => 50, 'location' => 'Limpeza'],
                    ['key' => 'esponja', 'name' => 'Esponja dupla face', 'kind' => 'cleaning', 'unit' => 'un', 'purchase_unit_name' => 'pacote 10', 'purchase_unit_factor' => 10, 'location' => 'Limpeza'],
                    ['key' => 'luva_descartavel', 'name' => 'Luva descartável', 'kind' => 'disposable', 'unit' => 'un', 'purchase_unit_name' => 'caixa 100', 'purchase_unit_factor' => 100, 'location' => 'Limpeza'],
                ],
            ],
            'burger' => [
                'label' => 'Hamburgueria / Lanchonete',
                'description' => 'Base de insumos para burgers, lanches e porções.',
                'items' => [
                    ['key' => 'pao_brioche', 'name' => 'Pão brioche', 'kind' => 'ingredient', 'unit' => 'un', 'purchase_unit_name' => 'pacote 12', 'purchase_unit_factor' => 12, 'location' => 'Estoque seco'],
                    ['key' => 'carne_blend', 'name' => 'Carne bovina blend', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'kg', 'purchase_unit_factor' => 1000, 'location' => 'Freezer'],
                    ['key' => 'queijo_cheddar', 'name' => 'Queijo cheddar fatiado', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'kg', 'purchase_unit_factor' => 1000, 'location' => 'Geladeira'],
                    ['key' => 'bacon', 'name' => 'Bacon fatiado', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'kg', 'purchase_unit_factor' => 1000, 'location' => 'Geladeira'],
                    ['key' => 'alface', 'name' => 'Alface americana', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'kg', 'purchase_unit_factor' => 1000, 'location' => 'Geladeira'],
                    ['key' => 'tomate', 'name' => 'Tomate', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'kg', 'purchase_unit_factor' => 1000, 'location' => 'Geladeira'],
                    ['key' => 'cebola', 'name' => 'Cebola', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'kg', 'purchase_unit_factor' => 1000, 'location' => 'Estoque seco'],
                    ['key' => 'batata_palito', 'name' => 'Batata palito congelada', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'pacote 2kg', 'purchase_unit_factor' => 2000, 'location' => 'Freezer'],
                    ['key' => 'oleo_fritura', 'name' => 'Óleo de fritura', 'kind' => 'ingredient', 'unit' => 'ml', 'purchase_unit_name' => 'galão 5L', 'purchase_unit_factor' => 5000, 'location' => 'Estoque seco'],
                    ['key' => 'maionese_base', 'name' => 'Maionese base', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'balde 3kg', 'purchase_unit_factor' => 3000, 'location' => 'Geladeira'],
                ],
            ],
            'pizzeria' => [
                'label' => 'Pizzaria / Esfiharia',
                'description' => 'Insumos de massa, recheios clássicos e caixas de pizza.',
                'items' => [
                    ['key' => 'farinha_trigo', 'name' => 'Farinha de trigo', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'saco 25kg', 'purchase_unit_factor' => 25000, 'location' => 'Estoque seco'],
                    ['key' => 'fermento_biologico', 'name' => 'Fermento biológico', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'pacote 500g', 'purchase_unit_factor' => 500, 'location' => 'Geladeira'],
                    ['key' => 'molho_tomate', 'name' => 'Molho de tomate', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'lata 2,5kg', 'purchase_unit_factor' => 2500, 'location' => 'Estoque seco'],
                    ['key' => 'mucarela', 'name' => 'Queijo muçarela', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'kg', 'purchase_unit_factor' => 1000, 'location' => 'Geladeira'],
                    ['key' => 'calabresa', 'name' => 'Linguiça calabresa', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'kg', 'purchase_unit_factor' => 1000, 'location' => 'Geladeira'],
                    ['key' => 'presunto', 'name' => 'Presunto', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'kg', 'purchase_unit_factor' => 1000, 'location' => 'Geladeira'],
                    ['key' => 'requeijao', 'name' => 'Requeijão cremoso', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'bisnaga 1,5kg', 'purchase_unit_factor' => 1500, 'location' => 'Geladeira'],
                    ['key' => 'oregano', 'name' => 'Orégano', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'pacote 500g', 'purchase_unit_factor' => 500, 'location' => 'Estoque seco'],
                    ['key' => 'azeite', 'name' => 'Azeite de oliva', 'kind' => 'ingredient', 'unit' => 'ml', 'purchase_unit_name' => 'L', 'purchase_unit_factor' => 1000, 'location' => 'Estoque seco'],
                    ['key' => 'caixa_pizza_g', 'name' => 'Caixa de pizza G', 'kind' => 'packaging', 'unit' => 'un', 'purchase_unit_name' => 'pacote 25', 'purchase_unit_factor' => 25, 'location' => 'Embalagens'],
                ],
            ],
            'snacks_cafe' => [
                'label' => 'Salgaderia / Cafeteria / Açaí',
                'description' => 'Itens de base para salgados, bebidas quentes e açaí.',
                'items' => [
                    ['key' => 'frango_desfiado', 'name' => 'Peito de frango', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'kg', 'purchase_unit_factor' => 1000, 'location' => 'Freezer'],
                    ['key' => 'cafe_grao', 'name' => 'Café em pó / grão', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'kg', 'purchase_unit_factor' => 1000, 'location' => 'Bar'],
                    ['key' => 'leite_integral', 'name' => 'Leite integral', 'kind' => 'ingredient', 'unit' => 'ml', 'purchase_unit_name' => 'L', 'purchase_unit_factor' => 1000, 'location' => 'Geladeira'],
                    ['key' => 'leite_condensado', 'name' => 'Leite condensado', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'caixa 395g', 'purchase_unit_factor' => 395, 'location' => 'Estoque seco'],
                    ['key' => 'acai_base', 'name' => 'Açaí base', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'caixa 10kg', 'purchase_unit_factor' => 10000, 'location' => 'Freezer'],
                    ['key' => 'granola', 'name' => 'Granola', 'kind' => 'ingredient', 'unit' => 'g', 'purchase_unit_name' => 'kg', 'purchase_unit_factor' => 1000, 'location' => 'Estoque seco'],
                    ['key' => 'copo_300ml', 'name' => 'Copo 300ml com tampa', 'kind' => 'packaging', 'unit' => 'un', 'purchase_unit_name' => 'pacote 50', 'purchase_unit_factor' => 50, 'location' => 'Embalagens'],
                    ['key' => 'copo_500ml', 'name' => 'Copo 500ml com tampa', 'kind' => 'packaging', 'unit' => 'un', 'purchase_unit_name' => 'pacote 50', 'purchase_unit_factor' => 50, 'location' => 'Embalagens'],
                ],
            ],
        ];
    }

    /**
     * Instala os itens selecionados de um ou mais kits de forma idempotente (por nome).
     *
     * @param  array<int, string>  $selectedKeys
     * @return array{created: int, skipped: int, rules_created: int}
     */
    public static function install(
        Company $company,
        array $selectedKeys,
        bool $createPackagingRules = true,
        ?int $branchId = null
    ): array {
        $selectedSet = array_flip($selectedKeys);
        $catalog = [];

        foreach (self::kits() as $kit) {
            foreach ($kit['items'] as $item) {
                if (isset($selectedSet[$item['key']])) {
                    $catalog[$item['key']] = $item;
                }
            }
        }

        if ($catalog === []) {
            return ['created' => 0, 'skipped' => 0, 'rules_created' => 0];
        }

        $branchIds = $branchId !== null
            ? Branch::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereKey($branchId)
                ->pluck('id')
                ->all()
            : Branch::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('active', true)
                ->pluck('id')
                ->all();

        $created = 0;
        $skipped = 0;
        $rulesCreated = 0;

        foreach ($catalog as $def) {
            $existing = StockItem::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->where('name', $def['name'])
                ->first();

            if ($existing) {
                $item = $existing;
                $skipped++;
            } else {
                $item = StockItem::create([
                    'company_id' => $company->id,
                    'name' => $def['name'],
                    'kind' => $def['kind'],
                    'unit' => $def['unit'],
                    'purchase_unit_name' => $def['purchase_unit_name'],
                    'purchase_unit_factor' => $def['purchase_unit_factor'],
                    'active' => true,
                ]);
                $created++;

                // Registra o local físico sugerido nas filiais ativas.
                if (! empty($def['location'])) {
                    foreach ($branchIds as $bId) {
                        BranchStockItem::withoutGlobalScopes()->firstOrCreate(
                            ['branch_id' => $bId, 'stock_item_id' => $item->id],
                            [
                                'company_id' => $company->id,
                                'quantity' => 0,
                                'location' => $def['location'],
                            ]
                        );
                    }
                }
            }

            // Regras iniciais de embalagem por pedido (idempotentes).
            if ($createPackagingRules && isset($def['packaging_rule'])) {
                $rule = $def['packaging_rule'];
                $ruleExists = OrderSupplyRule::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('stock_item_id', $item->id)
                    ->where('context', $rule['context'])
                    ->whereNull('branch_id')
                    ->exists();

                if (! $ruleExists) {
                    OrderSupplyRule::create([
                        'company_id' => $company->id,
                        'branch_id' => null,
                        'stock_item_id' => $item->id,
                        'quantity' => $rule['quantity'],
                        'context' => $rule['context'],
                    ]);
                    $rulesCreated++;
                }
            }
        }

        return [
            'created' => $created,
            'skipped' => $skipped,
            'rules_created' => $rulesCreated,
        ];
    }
}
