<?php

namespace App\Enums;

enum OrderChannel: string
{
    case Chat = 'chat';
    case Ifood = 'ifood';
    case Food99 = '99food';
    case Keeta = 'keeta';
    case Totem = 'totem';
    case WhatsApp = 'whatsapp';

    public function label(): string
    {
        return match ($this) {
            self::Chat => 'Chat',
            self::Ifood => 'iFood',
            self::Food99 => '99Food',
            self::Keeta => 'Keeta',
            self::Totem => 'Totem',
            self::WhatsApp => 'WhatsApp (API)',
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

    /**
     * Pedido direto com a loja: chat público e sistema externo de WhatsApp pela API. Preço e
     * cobrança do VEDDI, formas de pagamento do chat da filial e aceite manual no painel.
     */
    public function isDirect(): bool
    {
        return in_array($this, [self::Chat, self::WhatsApp], true);
    }

    /** Valor gravado em orders.channel é de pedido direto (nulo conta como chat, o padrão antigo). */
    public static function isDirectValue(?string $channel): bool
    {
        return (bool) self::tryFrom($channel ?? self::Chat->value)?->isDirect();
    }

    /** @return array<int, string> */
    public static function directValues(): array
    {
        return [self::Chat->value, self::WhatsApp->value];
    }

    public static function isMarketplaceValue(?string $channel): bool
    {
        return (bool) self::tryFrom((string) $channel)?->isMarketplace();
    }

    /**
     * Canais com valor próprio em orders.channel, fora do chat/PDV (que gravam 'chat'): filtros
     * "Chat" e "PDV" excluem estes.
     *
     * @return array<int, string>
     */
    public static function separateValues(): array
    {
        return [...self::marketplaceValues(), self::Totem->value, self::WhatsApp->value];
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
