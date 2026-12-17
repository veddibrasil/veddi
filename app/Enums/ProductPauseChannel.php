<?php

namespace App\Enums;

enum ProductPauseChannel: string
{
    case All = 'all';
    case System = 'system';
    case Ifood = 'ifood';
    case Food99 = 'food99';
    case Keeta = 'keeta';

    public function label(): string
    {
        return match ($this) {
            self::All => 'Todos os canais',
            self::System => 'Sistema',
            self::Ifood => 'iFood',
            self::Food99 => '99Food',
            self::Keeta => 'Keeta',
        };
    }

    public function pauseColumn(): string
    {
        return $this === self::All ? 'paused_at' : $this->value.'_paused_at';
    }

    public function productChannelColumn(): ?string
    {
        return match ($this) {
            self::Ifood => 'available_in_ifood',
            self::Food99 => 'available_in_99food',
            self::Keeta => 'available_in_keeta',
            default => null,
        };
    }
}
