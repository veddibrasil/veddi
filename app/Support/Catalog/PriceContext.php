<?php

namespace App\Support\Catalog;

use Closure;

/**
 * Canal e filial em que os preços estão sendo lidos neste request/job (M-Card-2).
 *
 * Product::effective_price consulta este contexto: sem ele (ou com o recurso desligado para a
 * empresa) o preço é o de sempre (preço base + promoção do produto). Quem vende define o contexto:
 * OrderService (ao gravar), o chat, o PDV, o totem e a API de pedidos (ao exibir). O binding é
 * `scoped`, então nada vaza entre requests nem entre jobs da fila.
 *
 * O contexto pode ser um valor fixo ou um closure (componente Livewire: lê a filial atual a cada
 * acesso, inclusive depois de o cliente trocar de filial na mesma ação).
 */
final class PriceContext
{
    /** @var (Closure(): ?array{0: string, 1: ?int})|array{0: string, 1: ?int}|null */
    private Closure|array|null $source = null;

    public static function instance(): self
    {
        return app(self::class);
    }

    public static function set(string $channel, ?int $branchId): void
    {
        self::instance()->source = [$channel, $branchId];
    }

    /** @param  Closure(): ?array{0: string, 1: ?int}  $resolver */
    public static function bind(Closure $resolver): void
    {
        self::instance()->source = $resolver;
    }

    public static function clear(): void
    {
        self::instance()->source = null;
    }

    /**
     * Executa com um contexto e devolve o anterior ao terminar (mesmo com exceção).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function using(?string $channel, ?int $branchId, Closure $callback): mixed
    {
        $instance = self::instance();
        $previous = $instance->source;
        $instance->source = $channel === null ? null : [$channel, $branchId];

        try {
            return $callback();
        } finally {
            $instance->source = $previous;
        }
    }

    /** @return array{channel: string, branch_id: ?int}|null */
    public static function current(): ?array
    {
        $source = self::instance()->source;
        $value = $source instanceof Closure ? $source() : $source;

        if (! is_array($value) || ! is_string($value[0] ?? null) || $value[0] === '') {
            return null;
        }

        return ['channel' => $value[0], 'branch_id' => isset($value[1]) ? (int) $value[1] : null];
    }

    /** Canal de preço de um pedido: PDV (balcão e mesa) usa 'pdv'; marketplace não reprecifica. */
    public static function channelForOrder(string $channel, string $orderType): ?string
    {
        if (\App\Enums\OrderChannel::isMarketplaceValue($channel)) {
            return null;
        }

        if ($orderType === 'pdv') {
            return 'pdv';
        }

        return in_array($channel, ['totem', 'whatsapp'], true) ? $channel : 'chat';
    }
}
