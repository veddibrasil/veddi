<?php

use App\Enums\OrderChannel;
use PHPUnit\Framework\TestCase;

/**
 * Totem é canal próprio: nunca "marketplace" (isso trocaria estoque, aceite, fiscal e filtros de
 * todos os canais). Percorre todos os casos do enum para o próximo canal novo não passar batido.
 */
class OrderChannelTest extends TestCase
{
    public function test_is_marketplace_por_caso_do_enum(): void
    {
        $expected = [
            'chat' => false,
            'ifood' => true,
            '99food' => true,
            'keeta' => true,
            'totem' => false,
            'whatsapp' => false,
        ];

        foreach (OrderChannel::cases() as $channel) {
            $this->assertArrayHasKey($channel->value, $expected, "Canal {$channel->value} sem expectativa de isMarketplace.");
            $this->assertSame($expected[$channel->value], $channel->isMarketplace(), $channel->value);
        }
    }

    public function test_totem_usa_a_coluna_de_disponibilidade_propria(): void
    {
        $this->assertSame('available_in_totem', OrderChannel::Totem->availabilityColumn());
        $this->assertNull(OrderChannel::Chat->availabilityColumn());
        $this->assertSame('orders', OrderChannel::Totem->logChannel());
    }

    public function test_marketplace_values_nao_inclui_totem_nem_chat(): void
    {
        $this->assertSame(['ifood', '99food', 'keeta'], OrderChannel::marketplaceValues());
        $this->assertFalse(OrderChannel::isMarketplaceValue('totem'));
        $this->assertFalse(OrderChannel::isMarketplaceValue(null));
        $this->assertTrue(OrderChannel::Totem->isKiosk());
    }
}
