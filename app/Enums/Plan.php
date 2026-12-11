<?php

namespace App\Enums;

enum Plan: string
{
    /** Único plano à venda: mensalidade com 1 filial e cada filial a mais cobrada à parte. */
    case Veddi = 'veddi';

    /** Fora de venda: vale só para quem já pagava, até trocar de plano ou adicionar filial. */
    case Essencial = 'essencial';

    case Pro = 'pro';

    /**
     * Human-readable label for this plan.
     */
    public function label(): string
    {
        return match ($this) {
            Plan::Veddi => 'VEDDI',
            Plan::Essencial => 'Essencial',
            Plan::Pro => 'PRO',
        };
    }

    /** Plano antigo, com preço mantido para quem já assinava. */
    public function isLegacy(): bool
    {
        return $this !== self::Veddi;
    }

    /**
     * Planos que ainda podem ser contratados.
     *
     * @return self[]
     */
    public static function sellable(): array
    {
        return [self::Veddi];
    }

    /**
     * Monthly price in BRL (R$). Reads from config so prices can be overridden per environment.
     */
    public function monthlyPrice(): float
    {
        return (float) config("plans.{$this->value}.monthly_price", 0.0);
    }

    /**
     * Per-order fee as a decimal fraction (e.g. 0.01 = 1%).
     * Reads from config so fees can be adjusted without code changes.
     */
    public function feePercentage(): float
    {
        return (float) config("plans.{$this->value}.fee_percentage", 0.0);
    }

    /**
     * One-time setup fee charged on activation (R$).
     */
    public function setupFee(): float
    {
        return (float) config("plans.{$this->value}.setup_fee", 99.00);
    }

    /**
     * Whether this plan has a recurring monthly Asaas subscription.
     */
    public function hasMonthlySubscription(): bool
    {
        return (bool) config("plans.{$this->value}.has_monthly_subscription", false);
    }

    /**
     * Maximum number of branches allowed for this plan. Null means unlimited.
     */
    public function maxBranches(): ?int
    {
        $value = config("plans.{$this->value}.max_branches", 1);

        return $value !== null ? (int) $value : null;
    }

    /** Filiais cobertas pela mensalidade base. */
    public function includedBranches(): int
    {
        return (int) config("plans.{$this->value}.included_branches", 1);
    }

    /** Mensalidade por filial ativa além das inclusas (null = o plano não vende filial extra). */
    public function extraBranchPrice(): ?float
    {
        $value = config("plans.{$this->value}.extra_branch_price");

        return $value !== null ? (float) $value : null;
    }

    /** Limite de filiais em texto de venda. */
    public function branchesLabel(): string
    {
        $max = $this->maxBranches();

        return match (true) {
            $max === null => $this->includedBranches() === 1
                ? '1 filial inclusa, sem limite de filiais'
                : "{$this->includedBranches()} filiais inclusas, sem limite",
            $max === 1 => '1 filial',
            default => "Até {$max} filiais",
        };
    }

    /** "+ R$ 29,00 por filial a partir da 6ª", ou null. */
    public function extraBranchLabel(): ?string
    {
        $price = $this->extraBranchPrice();

        return $price !== null
            ? '+ R$ '.number_format($price, 2, ',', '.').' por filial a partir da '.($this->includedBranches() + 1).'ª'
            : null;
    }

    /**
     * Description used when creating an Asaas charge or subscription.
     */
    public function asaasDescription(): string
    {
        return config("plans.{$this->value}.asaas_description", "Assinatura Plano {$this->label()}");
    }

    /**
     * All valid plan string values. Use in validation rules.
     *
     * @return string[]
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Try to create a Plan from a string value, returning null if invalid.
     */
    public static function tryFromString(string $value): ?self
    {
        return self::tryFrom($value);
    }
}
