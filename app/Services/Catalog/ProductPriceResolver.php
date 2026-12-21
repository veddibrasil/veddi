<?php

namespace App\Services\Catalog;

use App\DTOs\ResolvedPrice;
use App\Models\ChannelPriceRule;
use App\Models\Company;
use App\Models\PriceSchedule;
use App\Models\Product;
use App\Models\ProductChannelPrice;
use App\Support\Catalog\PriceContext;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Fonte única do preço de venda por canal e horário (M-Card-2). Tudo em centavos inteiros.
 *
 * Precedência (a primeira que existir define o preço do canal):
 *   1. preço do produto no canal (product_channel_prices: fixo, +% ou +R$ sobre o preço base);
 *   2. regra padrão do canal (channel_price_rules: +% sobre o preço base, com arredondamento);
 *   3. promoção do próprio produto (promo_price_*), como sempre foi;
 *   4. preço base (products.price).
 * Em cada nível, a linha da filial vence a linha da empresa (branch_id nulo).
 * O Happy Hour (price_schedules) entra por cima do preço do canal e só quando deixa o item mais
 * barato; vale para canais de venda direta (chat, whatsapp, pdv, totem), nunca para marketplace,
 * cujo preço é sincronizado no cardápio de lá.
 *
 * Desligado para a empresa (CHANNEL_PRICES_ENABLED/CHANNEL_PRICES_COMPANY_IDS), resolve() devolve
 * o preço de sempre e Product::effective_price não muda em nada.
 */
class ProductPriceResolver
{
    public const CHANNELS = ['chat', 'whatsapp', 'pdv', 'totem', 'ifood', '99food', 'keeta'];

    public const DIRECT_CHANNELS = ['chat', 'whatsapp', 'pdv', 'totem'];

    public const MARKETPLACE_CHANNELS = ['ifood', '99food', 'keeta'];

    public const ROUNDINGS = ['none', '0.10', '0.50', '0.90', '1.00'];

    /** @var array<int, bool> */
    private array $enabled = [];

    /** @var array<int, array{overrides: array, rules: array, schedules: Collection}> */
    private array $data = [];

    public static function channelLabel(string $channel): string
    {
        return match ($channel) {
            'chat' => 'Chat',
            'whatsapp' => 'WhatsApp (API)',
            'pdv' => 'PDV / Mesas',
            'totem' => 'Totem',
            'ifood' => 'iFood',
            '99food' => '99Food',
            'keeta' => 'Keeta',
            default => $channel,
        };
    }

    /** Regra mudou: esquece a memória e os cardápios em cache (chat, PDV, totem, API). */
    public static function changed(mixed $companyId): void
    {
        self::flushAll();

        if ($companyId) {
            app(\App\Services\Order\MenuCache::class)->forgetCompany((int) $companyId);
        }
    }

    public static function flushAll(): void
    {
        if (app()->resolved(self::class)) {
            app(self::class)->flush();
        }
    }

    public function flush(): void
    {
        $this->enabled = [];
        $this->data = [];
    }

    public function enabledFor(int $companyId): bool
    {
        if (! array_key_exists($companyId, $this->enabled)) {
            $allowed = (array) config('catalog.channel_prices.company_ids', []);
            $this->enabled[$companyId] = (bool) config('catalog.channel_prices.enabled')
                && ($allowed === [] || in_array($companyId, array_map('intval', $allowed), true));
        }

        return $this->enabled[$companyId];
    }

    public static function enabledForCompany(?Company $company): bool
    {
        return $company !== null && app(self::class)->enabledFor((int) $company->id);
    }

    /**
     * Preço do produto no contexto atual (PriceContext). Nulo = sem contexto ou recurso desligado:
     * quem chama usa o preço de sempre.
     */
    public function contextualPrice(Product $product): ?float
    {
        if (! $product->company_id || ! $this->enabledFor((int) $product->company_id)) {
            return null;
        }

        $context = PriceContext::current();

        if ($context === null) {
            return null;
        }

        return $this->resolve($product, $context['branch_id'], $context['channel'])->finalFloat();
    }

    public function resolve(Product $product, ?int $branchId, string $channel, ?CarbonInterface $at = null): ResolvedPrice
    {
        $baseCents = Money::toCents($product->price);
        $standardCents = Money::toCents($product->standardPrice());

        if (! $product->company_id || ! $this->enabledFor((int) $product->company_id)) {
            return new ResolvedPrice($baseCents, $standardCents, $standardCents === $baseCents ? ResolvedPrice::SOURCE_BASE : ResolvedPrice::SOURCE_PROMO);
        }

        $data = $this->dataFor((int) $product->company_id);
        [$cents, $source] = $this->channelPrice($data, $product, $baseCents, $standardCents, $branchId, $channel);
        $scheduleName = null;

        if (in_array($channel, self::DIRECT_CHANNELS, true)) {
            $at ??= now();
            $channelCents = $cents;

            foreach ($data['schedules'] as $schedule) {
                if ($schedule->branch_id !== null && (int) $schedule->branch_id !== (int) $branchId) {
                    continue;
                }

                if (! $schedule->appliesToChannel($channel) || ! $schedule->isActiveAt($at)) {
                    continue;
                }

                $item = $schedule->items->firstWhere('product_id', $product->id);

                if (! $item) {
                    continue;
                }

                $scheduled = $item->promo_type === 'fixed'
                    ? Money::toCents($item->promo_value)
                    : $channelCents - Money::percent($channelCents, min(100, max(0, (float) $item->promo_value)));

                if ($scheduled >= 0 && $scheduled < $cents) {
                    $cents = $scheduled;
                    $source = ResolvedPrice::SOURCE_SCHEDULE;
                    $scheduleName = $schedule->name;
                }
            }
        }

        return new ResolvedPrice($baseCents, max(0, $cents), $source, $scheduleName);
    }

    /**
     * Preço de um produto em cada canal (prévia no cadastro e na tela de preços).
     *
     * @return array<string, ResolvedPrice>
     */
    public function previewAllChannels(Product $product, ?int $branchId = null, ?CarbonInterface $at = null): array
    {
        $result = [];

        foreach (self::CHANNELS as $channel) {
            $result[$channel] = $this->resolve($product, $branchId, $channel, $at);
        }

        return $result;
    }

    /**
     * Preço para o cardápio de um marketplace: `list` é o "de" e `sale` o valor cobrado. Com preço
     * do canal (override ou regra), os dois são o preço do canal (promoção do produto não entra);
     * sem ele, preço base e promoção do produto, como antes.
     *
     * @return array{list: float, sale: float}
     */
    public function marketplacePrices(Product $product, ?int $branchId, string $channel): array
    {
        $resolved = $this->resolve($product, $branchId, $channel);

        if (in_array($resolved->source, [ResolvedPrice::SOURCE_CHANNEL_OVERRIDE, ResolvedPrice::SOURCE_CHANNEL_RULE], true)) {
            return ['list' => $resolved->finalFloat(), 'sale' => $resolved->finalFloat()];
        }

        return ['list' => Money::toFloat($resolved->baseCents), 'sale' => $resolved->finalFloat()];
    }

    /** Arredonda para cima até o próximo degrau (,10 / ,50 / ,90 / inteiro). Sem float. */
    public static function roundUp(int $cents, string $mode): int
    {
        if ($cents <= 0) {
            return max(0, $cents);
        }

        return match ($mode) {
            '0.10' => intdiv($cents + 9, 10) * 10,
            '0.50' => intdiv($cents + 49, 50) * 50,
            '1.00' => intdiv($cents + 99, 100) * 100,
            '0.90' => (function (int $cents): int {
                $candidate = intdiv($cents, 100) * 100 + 90;

                return $candidate >= $cents ? $candidate : $candidate + 100;
            })($cents),
            default => $cents,
        };
    }

    /** @return array{0: int, 1: string} */
    private function channelPrice(array $data, Product $product, int $baseCents, int $standardCents, ?int $branchId, string $channel): array
    {
        $override = $this->pick($data['overrides'][$product->id][$channel] ?? [], $branchId);

        if ($override) {
            $value = Money::toCents($override['value']);
            $cents = match ($override['mode']) {
                'markup_pct' => self::roundUp($baseCents + Money::percent($baseCents, (float) $override['value']), $override['round_to']),
                'markup_fixed' => self::roundUp($baseCents + $value, $override['round_to']),
                default => $value,
            };

            return [max(0, $cents), ResolvedPrice::SOURCE_CHANNEL_OVERRIDE];
        }

        $rule = $this->pick($data['rules'][$channel] ?? [], $branchId);

        if ($rule && (float) $rule['markup_pct'] != 0.0) {
            $cents = self::roundUp($baseCents + Money::percent($baseCents, (float) $rule['markup_pct']), $rule['round_to']);

            return [max(0, $cents), ResolvedPrice::SOURCE_CHANNEL_RULE];
        }

        return [$standardCents, $standardCents === $baseCents ? ResolvedPrice::SOURCE_BASE : ResolvedPrice::SOURCE_PROMO];
    }

    /** Linha da filial vence a da empresa (chave 0 = todas as filiais). */
    private function pick(array $byBranch, ?int $branchId): ?array
    {
        if ($branchId !== null && isset($byBranch[$branchId])) {
            return $byBranch[$branchId];
        }

        return $byBranch[0] ?? null;
    }

    /** @return array{overrides: array, rules: array, schedules: Collection} */
    private function dataFor(int $companyId): array
    {
        if (isset($this->data[$companyId])) {
            return $this->data[$companyId];
        }

        // Fora de request (fila, comando) não há tenant: company_id sempre explícito.
        $overrides = [];
        ProductChannelPrice::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->get(['product_id', 'branch_id', 'channel', 'mode', 'value', 'round_to'])
            ->each(function (ProductChannelPrice $row) use (&$overrides) {
                $overrides[$row->product_id][$row->channel][(int) $row->branch_id] = [
                    'mode' => $row->mode,
                    'value' => (string) $row->value,
                    'round_to' => $row->round_to,
                ];
            });

        $rules = [];
        ChannelPriceRule::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->get(['branch_id', 'channel', 'markup_pct', 'round_to'])
            ->each(function (ChannelPriceRule $row) use (&$rules) {
                $rules[$row->channel][(int) $row->branch_id] = [
                    'markup_pct' => (string) $row->markup_pct,
                    'round_to' => $row->round_to,
                ];
            });

        $schedules = PriceSchedule::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->with('items')
            ->get();

        return $this->data[$companyId] = compact('overrides', 'rules', 'schedules');
    }
}
