<?php

namespace App\Enums\Finance;

/**
 * Grupos do DRE gerencial de restaurante (docs/plano-modulo-financeiro.md §9.1). A ordem dos
 * cases é a ordem das linhas no relatório.
 */
enum DreGroup: string
{
    case GrossRevenue = 'gross_revenue';
    case Deductions = 'deductions';
    case Cogs = 'cogs';
    case VariableExpenses = 'variable_expenses';
    case Personnel = 'personnel';
    case Occupancy = 'occupancy';
    case Administrative = 'administrative';
    case Marketing = 'marketing';
    case Financial = 'financial';
    case IncomeTax = 'income_tax';
    case OffStatement = 'off_statement';

    public function label(): string
    {
        return match ($this) {
            self::GrossRevenue => 'Receita bruta',
            self::Deductions => '(−) Deduções',
            self::Cogs => '(−) CMV',
            self::VariableExpenses => '(−) Despesas variáveis de venda',
            self::Personnel => '(−) Pessoal',
            self::Occupancy => '(−) Ocupação',
            self::Administrative => '(−) Administrativas',
            self::Marketing => '(−) Marketing',
            self::Financial => '(±) Financeiras',
            self::IncomeTax => '(−) Impostos sobre lucro',
            self::OffStatement => 'Fora do DRE',
        };
    }

    /** Linhas que somam como receita (positivo) no resultado. */
    public function isRevenue(): bool
    {
        return $this === self::GrossRevenue;
    }

    public function inStatement(): bool
    {
        return $this !== self::OffStatement;
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $g) => [$g->value => $g->label()])->all();
    }
}
