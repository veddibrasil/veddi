<?php

namespace App\Enums;

enum OrderChannel: string
{
    case Chat = 'chat';
    case Ifood = 'ifood';
    case Food99 = '99food';
    case Keeta = 'keeta';
    case Totem = 'totem';

    public function label(): string
    {
        return match ($this) {
            self::Chat => 'Chat',
            self::Ifood => 'iFood',
            self::Food99 => '99Food',
            self::Keeta => 'Keeta',
            self::Totem => 'Totem',
        };
    }

    /**
     * Marketplace: o pedido nasce e é cobrado fora do VEDDI (iFood, 99Food, Keeta). Itens, valores e
     * endereço vêm da plataforma, o pedido não é editável aqui e cada etapa passa pela API dela.
     */
    public function isMarketplace(): bool
    {
        return in_array($this, [self::Ifood, self::Food99, self::Keeta], true);
    }

    /** Coluna de products que liga/desliga a venda do produto no marketplace. */
    public function availabilityColumn(): ?string
    {
        return match ($this) {
            self::Ifood => 'available_in_ifood',
            self::Food99 => 'available_in_99food',
            self::Keeta => 'available_in_keeta',
            self::Totem => 'available_in_totem',
            default => null,
        };
    }

    /** Canal de log do módulo da plataforma. */
    public function logChannel(): string
    {
        return match ($this) {
            self::Ifood => 'ifood',
            self::Food99 => 'food99',
            self::Keeta => 'keeta',
            default => 'orders',
        };
    }

    /** Autoatendimento: pedido do cliente no totem (não é marketplace nem chat). */
    public function isKiosk(): bool
    {
        return $this === self::Totem;
    }

    public static function isMarketplaceValue(?string $channel): bool
    {
        return (bool) self::tryFrom((string) $channel)?->isMarketplace();
    }

    /** @return array<int, string> */
    public static function marketplaceValues(): array
    {
        return array_values(array_map(
            fn (self $channel) => $channel->value,
            array_filter(self::cases(), fn (self $channel) => $channel->isMarketplace()),
        ));
    }
}
