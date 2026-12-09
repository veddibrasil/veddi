<?php

namespace App\Services\Kiosk;

use App\Exceptions\CouponException;
use App\Models\Coupon;
use App\Models\Kiosk;
use App\Models\Product;
use App\Services\Order\CouponService;

/**
 * Regras do cupom no totem. O pedido é sempre para retirar e o cliente é anônimo: frete grátis não vale,
 * cupom com limite por cliente pede o telefone e cupom preso a uma forma de pagamento limita as formas.
 * O desconto calculado aqui é só o que a tela mostra; quem vale é o recalculado no OrderService.
 */
class KioskCoupon
{
    /** Como cada forma do totem chega ao OrderService (e é o que o cupom restringe). */
    public const PAYMENT_CODES = [
        Kiosk::METHOD_CARD => 'CARD',
        Kiosk::METHOD_PIX => 'PIX',
        Kiosk::METHOD_COUNTER => 'CASH',
    ];

    public const ZEROES_ORDER = 'Este cupom zera o pedido. Peça no caixa.';

    public function __construct(private readonly CouponService $coupons) {}

    /** O totem mostra "Tem cupom?" só se a opção está ligada e existe cupom que poderia ser usado agora. */
    public function offeredBy(Kiosk $kiosk): bool
    {
        return $kiosk->show_coupon && Coupon::withoutGlobalScopes()
            ->where('company_id', $kiosk->company_id)
            ->where('active', true)
            ->where('type', '!=', 'free_delivery')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
            ->exists();
    }

    /**
     * Valida o código para o carrinho atual. Sem telefone, o limite por cliente fica para a identificação
     * (needs_phone); com telefone, é conferido já.
     *
     * @param  array<int|string, array<string, mixed>>  $cart  linhas já precificadas pelo servidor
     * @param  array<int, string>  $methods  formas aptas do totem
     * @return array{id: int, code: string, discount: float, payment_method: ?string, payment_label: ?string, needs_phone: bool, gift: ?string}
     *
     * @throws CouponException
     */
    public function quote(Kiosk $kiosk, string $code, array $cart, array $methods, #[\SensitiveParameter] ?string $phone = null): array
    {
        if (! $kiosk->show_coupon) {
            throw new CouponException('Cupom não disponível neste totem.');
        }

        $subtotal = round((float) array_sum(array_column($cart, 'subtotal')), 2);
        $coupon = $this->coupons->validate($code, null, $cart, $subtotal, $phone, deferBuyerCheck: $phone === null, fresh: true);

        $this->assertNotDeliveryOnly($coupon);

        if ($this->methodsFor($coupon->payment_method, $methods) === []) {
            throw new CouponException('Este cupom não vale para as formas de pagamento deste totem.');
        }

        $discount = 0.0;
        $gift = null;

        if ($coupon->type === 'free_product') {
            $gift = Product::withoutGlobalScopes()
                ->where('company_id', $kiosk->company_id)
                ->where('active', true)
                ->whereKey($coupon->free_product_id)
                ->value('name');

            if ($gift === null) {
                throw new CouponException('O brinde deste cupom não está disponível.');
            }
        } else {
            $discount = round($this->coupons->calculateDiscount($coupon, $cart, $subtotal, 0.0), 2);

            if ($discount <= 0) {
                throw new CouponException('Este cupom não vale para os itens do seu pedido.');
            }

            if ($discount >= $subtotal) {
                throw new CouponException(self::ZEROES_ORDER);
            }
        }

        return [
            'id' => $coupon->id,
            'code' => $coupon->code,
            'discount' => $discount,
            'payment_method' => $coupon->payment_method,
            'payment_label' => $coupon->paymentMethodLabel(),
            'needs_phone' => $coupon->max_uses_per_customer !== null,
            'gift' => $gift,
        ];
    }

    /**
     * Formas do totem que o cupom aceita.
     *
     * @param  array<int, string>  $methods
     * @return array<int, string>
     */
    public function methodsFor(?string $restriction, array $methods): array
    {
        if ($restriction === null) {
            return $methods;
        }

        return array_values(array_filter($methods, fn (string $method) => (self::PAYMENT_CODES[$method] ?? null) === $restriction));
    }

    /** Cupom que entra no pedido: sempre da empresa do totem. @throws CouponException */
    public function forOrder(Kiosk $kiosk, int $couponId): Coupon
    {
        $coupon = $kiosk->show_coupon
            ? Coupon::withoutGlobalScopes()->where('company_id', $kiosk->company_id)->find($couponId)
            : null;

        if (! $coupon) {
            throw new CouponException('Cupom inválido ou inativo.');
        }

        $this->assertNotDeliveryOnly($coupon);

        return $coupon;
    }

    private function assertNotDeliveryOnly(Coupon $coupon): void
    {
        if ($coupon->type === 'free_delivery') {
            throw new CouponException('Este cupom vale só para entrega.');
        }
    }
}
