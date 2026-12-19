<?php

namespace App\DTOs;

/** Preço resolvido de um produto num canal/horário, em centavos (M-Card-2). */
final class ResolvedPrice
{
    public const SOURCE_BASE = 'base';

    public const SOURCE_PROMO = 'promo';

    public const SOURCE_CHANNEL_OVERRIDE = 'channel_override';

    public const SOURCE_CHANNEL_RULE = 'channel_rule';

    public const SOURCE_SCHEDULE = 'schedule';

    public function __construct(
        public readonly int $baseCents,
        public readonly int $finalCents,
        public readonly string $source,
        public readonly ?string $scheduleName = null,
    ) {}

    public function finalFloat(): float
    {
        return \App\Support\Money::toFloat($this->finalCents);
    }

    public function differsFromBase(): bool
    {
        return $this->finalCents !== $this->baseCents;
    }
}
