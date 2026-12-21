<?php

namespace App\Services\Finance;

/**
 * Plano de contas padrão de restaurante (docs/plano-modulo-financeiro.md §9.1). As categorias
 * com `system_key` são as que os lançamentos automáticos procuram; o lojista pode renomear ou
 * arquivar, mas não apagar.
 */
final class DefaultChartOfAccounts
{
    /**
     * @return list<array{key: string, name: string, direction: string, group: string, children?: list<array{key: string, name: string}>}>
     */
    public static function tree(): array
    {
        return [
            ['key' => 'sales', 'name' => 'Vendas', 'direction' => 'in', 'group' => 'gross_revenue', 'children' => [
                ['key' => 'sales.chat', 'name' => 'Vendas chat/cardápio'],
                ['key' => 'sales.pdv', 'name' => 'Vendas PDV/balcão'],
                ['key' => 'sales.table', 'name' => 'Vendas mesa/comanda'],
                ['key' => 'sales.totem', 'name' => 'Vendas totem'],
                ['key' => 'sales.whatsapp', 'name' => 'Vendas WhatsApp (API)'],
                ['key' => 'sales.ifood', 'name' => 'Vendas iFood'],
                ['key' => 'sales.99food', 'name' => 'Vendas 99Food'],
                ['key' => 'sales.keeta', 'name' => 'Vendas Keeta'],
                ['key' => 'sales.delivery_fee', 'name' => 'Taxa de entrega cobrada'],
                ['key' => 'sales.service_fee', 'name' => 'Taxa de serviço'],
                ['key' => 'sales.other', 'name' => 'Outras receitas de venda'],
            ]],
            ['key' => 'deductions', 'name' => 'Deduções', 'direction' => 'out', 'group' => 'deductions', 'children' => [
                ['key' => 'deductions.taxes', 'name' => 'Impostos sobre vendas (DAS)'],
                ['key' => 'deductions.refunds', 'name' => 'Cancelamentos e estornos'],
                ['key' => 'deductions.discounts', 'name' => 'Descontos concedidos'],
            ]],
            ['key' => 'cogs', 'name' => 'CMV', 'direction' => 'out', 'group' => 'cogs', 'children' => [
                ['key' => 'cogs.purchases', 'name' => 'Insumos e mercadorias'],
                ['key' => 'cogs.packaging', 'name' => 'Embalagens'],
                ['key' => 'cogs.consumption', 'name' => 'Consumo de estoque (Estoque Geral)'],
            ]],
            ['key' => 'fees', 'name' => 'Despesas variáveis de venda', 'direction' => 'out', 'group' => 'variable_expenses', 'children' => [
                ['key' => 'fees.card', 'name' => 'Taxas de cartão (maquininha)'],
                ['key' => 'fees.gateway', 'name' => 'Taxas de Pix/cartão online'],
                ['key' => 'fees.marketplace', 'name' => 'Comissões de marketplace'],
                ['key' => 'fees.delivery', 'name' => 'Entregadores terceirizados'],
                ['key' => 'fees.external_delivery', 'name' => 'Entrega sob demanda (parceiros)'],
                ['key' => 'fees.service_passthrough', 'name' => 'Taxa de serviço repassada'],
            ]],
            ['key' => 'personnel', 'name' => 'Pessoal', 'direction' => 'out', 'group' => 'personnel', 'children' => [
                ['key' => 'personnel.salaries', 'name' => 'Salários'],
                ['key' => 'personnel.charges', 'name' => 'Encargos'],
                ['key' => 'personnel.benefits', 'name' => 'Benefícios'],
                ['key' => 'personnel.prolabore', 'name' => 'Pró-labore'],
                ['key' => 'personnel.extras', 'name' => 'Extras/freelancers'],
                ['key' => 'personnel.tips', 'name' => 'Rateio de gorjetas e taxa de serviço'],
            ]],
            ['key' => 'occupancy', 'name' => 'Ocupação', 'direction' => 'out', 'group' => 'occupancy', 'children' => [
                ['key' => 'occupancy.rent', 'name' => 'Aluguel'],
                ['key' => 'occupancy.condo', 'name' => 'Condomínio'],
                ['key' => 'occupancy.iptu', 'name' => 'IPTU'],
                ['key' => 'occupancy.energy', 'name' => 'Energia'],
                ['key' => 'occupancy.water', 'name' => 'Água'],
                ['key' => 'occupancy.gas', 'name' => 'Gás'],
            ]],
            ['key' => 'admin', 'name' => 'Administrativas', 'direction' => 'out', 'group' => 'administrative', 'children' => [
                ['key' => 'admin.accountant', 'name' => 'Contador'],
                ['key' => 'admin.software', 'name' => 'Software (inclui Veddi)'],
                ['key' => 'admin.bank_fees', 'name' => 'Tarifas bancárias'],
                ['key' => 'admin.maintenance', 'name' => 'Manutenção'],
                ['key' => 'admin.cleaning', 'name' => 'Limpeza'],
                ['key' => 'admin.cash_shortage', 'name' => 'Quebra de caixa'],
                ['key' => 'admin.other', 'name' => 'Outras despesas administrativas'],
            ]],
            ['key' => 'marketing', 'name' => 'Marketing', 'direction' => 'out', 'group' => 'marketing', 'children' => [
                ['key' => 'marketing.ads', 'name' => 'Anúncios'],
                ['key' => 'marketing.promotions', 'name' => 'Promoções e cupons custeados'],
            ]],
            ['key' => 'financial_out', 'name' => 'Despesas financeiras', 'direction' => 'out', 'group' => 'financial', 'children' => [
                ['key' => 'financial.interest', 'name' => 'Juros e multas pagos'],
                ['key' => 'financial.anticipation', 'name' => 'Antecipação de recebíveis'],
                ['key' => 'financial.iof', 'name' => 'IOF'],
            ]],
            ['key' => 'financial_in', 'name' => 'Receitas financeiras', 'direction' => 'in', 'group' => 'financial', 'children' => [
                ['key' => 'financial.yield', 'name' => 'Rendimentos'],
                ['key' => 'financial.interest_received', 'name' => 'Juros recebidos'],
                ['key' => 'financial.cash_overage', 'name' => 'Sobra de caixa'],
            ]],
            ['key' => 'income_tax', 'name' => 'Impostos sobre lucro', 'direction' => 'out', 'group' => 'income_tax', 'children' => [
                ['key' => 'income_tax.irpj', 'name' => 'IRPJ'],
                ['key' => 'income_tax.csll', 'name' => 'CSLL'],
            ]],
            ['key' => 'off_out', 'name' => 'Fora do DRE (saídas)', 'direction' => 'out', 'group' => 'off_statement', 'children' => [
                ['key' => 'off.investments', 'name' => 'Investimentos (equipamentos)'],
                ['key' => 'off.loan_payment', 'name' => 'Empréstimos (principal pago)'],
                ['key' => 'off.withdrawals', 'name' => 'Retiradas de sócios'],
                ['key' => 'off.stock_purchases', 'name' => 'Compras para estoque'],
                ['key' => 'off.refund_out', 'name' => 'Estornos a devolver'],
            ]],
            ['key' => 'off_in', 'name' => 'Fora do DRE (entradas)', 'direction' => 'in', 'group' => 'off_statement', 'children' => [
                ['key' => 'off.loan_received', 'name' => 'Empréstimos recebidos'],
                ['key' => 'off.capital', 'name' => 'Aporte de sócios'],
                ['key' => 'off.other_in', 'name' => 'Outras entradas fora do DRE'],
            ]],
        ];
    }

    /** system_key de vendas por canal do pedido (OrderChannel / order_type). */
    public static function salesKeyFor(?string $channel, ?string $orderType = null): string
    {
        return match (true) {
            $channel === 'ifood' => 'sales.ifood',
            $channel === '99food' || $channel === 'food99' => 'sales.99food',
            $channel === 'keeta' => 'sales.keeta',
            $channel === 'totem' => 'sales.totem',
            $channel === 'whatsapp' => 'sales.whatsapp',
            in_array($orderType, ['table', 'tab', 'dine_in'], true) => 'sales.table',
            $orderType === 'pdv' || $channel === 'pdv' => 'sales.pdv',
            default => 'sales.chat',
        };
    }
}
