<?php

use App\Http\Controllers\Api\V1\AddressController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\CouponController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\MetaController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\StoreController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API de pedidos para sistema externo (WhatsApp) — /api/v1
|--------------------------------------------------------------------------
| Sem sessão nem CSRF. O tenant vem da chave Bearer (AuthenticateApiCredential); filial, produto
| e pedido são sempre buscados dentro da empresa da chave. Guia: docs/api-pedidos-whatsapp.md.
| Especificação: docs/openapi/api-v1.yaml (toda rota nova entra lá; o teste confere).
*/

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('openapi.yaml', [MetaController::class, 'openapi'])->middleware('throttle:60,1')->name('openapi');

    Route::middleware(['api.credential', 'throttle:external-api'])->group(function () {
        Route::get('meta', [MetaController::class, 'meta'])->name('meta');

        // Loja
        Route::get('company', [StoreController::class, 'company'])->name('company');
        Route::get('branches', [StoreController::class, 'branches'])->name('branches.index');
        Route::get('branches/{branch}', [StoreController::class, 'branch'])->name('branches.show');
        Route::get('branches/{branch}/status', [StoreController::class, 'status'])->name('branches.status');
        Route::get('branches/{branch}/hours', [StoreController::class, 'hours'])->name('branches.hours');
        Route::get('branches/{branch}/pauses', [StoreController::class, 'pauses'])->name('branches.pauses');
        Route::get('branches/{branch}/schedule-slots', [StoreController::class, 'scheduleSlots'])->name('branches.schedule-slots');
        Route::get('branches/{branch}/delivery', [StoreController::class, 'delivery'])->name('branches.delivery');
        Route::post('branches/{branch}/delivery/fee', [StoreController::class, 'deliveryFee'])->name('branches.delivery-fee');
        Route::get('branches/{branch}/payment-methods', [StoreController::class, 'paymentMethods'])->name('branches.payment-methods');

        // Cardápio
        Route::get('branches/{branch}/catalog', [CatalogController::class, 'menu'])->name('branches.catalog');
        Route::get('categories', [CatalogController::class, 'categories'])->name('categories.index');
        Route::get('categories/{category}', [CatalogController::class, 'category'])->name('categories.show');
        Route::get('products', [CatalogController::class, 'products'])->name('products.index');
        Route::get('products/{product}', [CatalogController::class, 'product'])->name('products.show');
        Route::get('products/{product}/availability', [CatalogController::class, 'availability'])->name('products.availability');
        Route::get('products/{product}/option-groups', [CatalogController::class, 'optionGroups'])->name('products.option-groups');

        // Cupons
        Route::get('coupons', [CouponController::class, 'index'])->name('coupons.index');
        Route::post('coupons/validate', [CouponController::class, 'validateCoupon'])->name('coupons.validate');
        Route::get('coupons/{code}', [CouponController::class, 'show'])->name('coupons.show');

        // Cliente
        Route::get('customers', [CustomerController::class, 'show'])->name('customers.show');
        Route::get('customers/{phone}/orders', [CustomerController::class, 'orders'])->name('customers.orders');

        // Busca de CEP
        Route::get('address/lookup', [AddressController::class, 'lookup'])->name('address.lookup');

        // Cotação e pedidos
        Route::post('branches/{branch}/quote', [OrderController::class, 'quote'])->name('branches.quote');
        Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
        Route::get('orders/{order}', [OrderController::class, 'show'])->name('orders.show');
        Route::middleware('throttle:external-api-orders')->group(function () {
            Route::post('orders', [OrderController::class, 'store'])->name('orders.store');
            Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');
            Route::post('orders/{order}/pix', [OrderController::class, 'pix'])->name('orders.pix');
        });
    });
});
