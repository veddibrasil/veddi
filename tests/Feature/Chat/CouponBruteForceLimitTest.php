<?php

require_once __DIR__.'/../Audit/Flows/flows_helpers.php';

use App\Livewire\Chat\OrderChat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

beforeEach(fn () => RateLimiter::clear('chat-coupon-fail:'));

function bruteCoupon(array $ctx, array $overrides = []): \App\Models\Coupon
{
    return \App\Models\Coupon::withoutGlobalScopes()->create(array_merge([
        'company_id' => $ctx['company']->id,
        'code' => 'BEMVINDO',
        'name' => 'Boas-vindas',
        'type' => 'fixed',
        'discount_value' => 5,
        'scope' => 'order',
        'max_uses_per_customer' => 1,
        'active' => true,
    ], $overrides));
}

// S14: o chat é público; sem limite, códigos de cupom podem ser adivinhados por tentativa e erro.
function couponChat(array $ctx): OrderChat
{
    $chat = new OrderChat;
    $chat->companyId = $ctx['company']->id;
    $chat->customerId = $ctx['customer']->id;
    verifiedChatFixture($chat, $ctx['customer']);
    $chat->selectedBranchId = $ctx['branch']->id;
    $chat->orderType = 'pickup';
    $chat->cart = [
        (string) $ctx['product']->id => ['product_id' => $ctx['product']->id, 'qty' => 2, 'name' => 'Coxinha', 'price' => 20.0],
    ];

    return $chat;
}

test('tentativas seguidas de cupom inexistente são limitadas, mesmo acertando depois', function () {
    $ctx = flowAuditContext(stock: null);
    bruteCoupon($ctx);
    $chat = couponChat($ctx);

    for ($i = 0; $i < 10; $i++) {
        $chat->couponInput = 'CHUTE'.$i;
        $chat->applyCoupon();
        expect($chat->couponError)->not->toBeNull();
    }

    $chat->couponInput = 'BEMVINDO';
    $chat->applyCoupon();

    expect($chat->appliedCoupon)->toBeNull()
        ->and($chat->couponError)->toContain('Muitas tentativas');
});

test('cupom válido continua sendo aplicado quando não houve tentativas falhas', function () {
    $ctx = flowAuditContext(stock: null);
    bruteCoupon($ctx);
    $chat = couponChat($ctx);

    $chat->couponInput = 'BEMVINDO';
    $chat->applyCoupon();

    expect($chat->couponError)->toBeNull()->and($chat->appliedCoupon['code'])->toBe('BEMVINDO');
});
