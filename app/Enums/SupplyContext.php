<?php

namespace App\Enums;

enum SupplyContext: string
{
    case Always = 'always';
    case ToGo = 'to_go';
    case DineIn = 'dine_in';

    public function label(): string
    {
        return match ($this) {
            self::Always => 'Sempre',
            self::ToGo => 'Para viagem',
            self::DineIn => 'No local',
        };
    }

    /** Verifica se uma linha de receita/regra se aplica a este contexto. */
    public function matches(self $lineContext): bool
    {
        return $lineContext === self::Always || $lineContext === $this;
    }
}
