<?php

namespace App\Services\ExternalApi;

use App\Exceptions\ExternalApiException;
use App\Models\Coupon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Cupons vigentes da empresa da chave. Não há cupom "público": a lista traz todos os vigentes e o
 * guia orienta o bot a só aplicar código que o cliente citou.
 */
class ApiCouponQuery
{
    public function __construct(private ApiContext $context) {}

    /** @return array<int, array<string, mixed>> */
    public function list(): array
    {
        return $this->vigentQuery()
            ->with('freeProduct')
            ->orderBy('code')
            ->get()
            ->reject(fn (Coupon $coupon) => $coupon->hasReachedMaxUses())
            ->map(fn (Coupon $coupon) => $this->payload($coupon))
            ->values()->all();
    }

    /** @return array<string, mixed> */
    public function find(string $code): array
    {
        $coupon = $this->vigentQuery()->with('freeProduct')->where('code', strtoupper(trim($code)))->first();

        if (! $coupon || $coupon->hasReachedMaxUses()) {
            throw new ExternalApiException('coupon_invalid', 'Cupom inválido, vencido ou esgotado.', 404);
        }

        return $this->payload($coupon);
    }

    /** @return array<string, mixed> */
    public function payload(Coupon $coupon): array
    {
        return [
            'code' => $coupon->code,
            'name' => $coupon->name,
            'description' => $coupon->description,
            'type' => $coupon->type,
            'value' => in_array($coupon->type, ['percentage', 'fixed'], true) ? round((float) $coupon->discount_value, 2) : null,
            'free_product' => $coupon->type === 'free_product' && $coupon->freeProduct
                ? ['id' => $coupon->freeProduct->id, 'name' => $coupon->freeProduct->name] : null,
            'minimum_order_value' => $coupon->minimum_order_value !== null ? round((float) $coupon->minimum_order_value, 2) : null,
            'payment_methods' => match ($coupon->payment_method) {
                'CASH' => ['cash'],
                'PIX' => ['pix_on_receipt', 'pix_online'],
                'CARD' => ['card_on_receipt'],
                default => null,
            },
            'scope' => [
                'type' => $coupon->scope ?: 'order',
                'product_ids' => $coupon->scope === 'product' ? array_map('intval', (array) $coupon->scope_ids) : [],
                'category_ids' => $coupon->scope === 'category' ? array_map('intval', (array) $coupon->scope_ids) : [],
            ],
            'max_uses_per_customer' => $coupon->max_uses_per_customer !== null ? (int) $coupon->max_uses_per_customer : null,
            'starts_at' => $coupon->starts_at?->toIso8601String(),
            'expires_at' => $coupon->expires_at?->toIso8601String(),
        ];
    }

    private function vigentQuery(): Builder
    {
        $now = now();

        return Coupon::withoutGlobalScopes()
            ->where('company_id', $this->context->company()->id)
            ->where('active', true)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', $now));
    }
}
