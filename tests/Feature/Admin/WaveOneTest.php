<?php

use App\Jobs\SendWhatsAppOrderNotificationJob;
use App\Livewire\Admin\CommandPalette;
use App\Livewire\Admin\Reports\ChatFunnel;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\Chat\ChatFunnelTracker;
use App\Services\Chat\RepeatOrderService;
use App\Services\Messaging\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('recalcula o último pedido da sessão verificada e respeita pausa e estoque', function () {
    ['company' => $company,'branch' => $branch,'customer' => $customer,'order' => $order] = whatsappOrderContext([], false);
    $category = ProductCategory::create(['company_id' => $company->id, 'name' => 'Pizza']);
    $product = Product::create(['company_id' => $company->id, 'product_category_id' => $category->id, 'name' => 'Calabresa', 'price' => 65, 'active' => true, 'available_in_delivery' => true]);
    $product->branches()->attach($branch->id, ['available' => true, 'track_stock' => true, 'quantity' => 1]);
    OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name, 'unit_price' => 50, 'quantity' => 1, 'subtotal' => 50]);
    $service = app(RepeatOrderService::class);
    expect($service->latest($company->id, $branch->id))->toBeNull();
    session(["chat_identity.{$company->id}" => ['phone' => $customer->phone, 'customer_id' => $customer->id, 'verified_at' => now()->timestamp, 'expires_at' => now()->addHour()->timestamp]]);
    $result = $service->cart($company->id, $branch->id);
    expect($result['cart'][$product->id]['price'])->toBe(65.0)
        ->and($result['warnings'][0])->toContain('50,00', '65,00')
        ->and($service->latest($company->id + 1, $branch->id))->toBeNull()
        ->and($service->latest($company->id, $branch->id + 1))->toBeNull();
    foreach ([['quantity' => 0], ['quantity' => 1, 'system_paused_at' => now()]] as $change) {
        $product->branches()->updateExistingPivot($branch->id, $change);
        expect($service->cart($company->id, $branch->id)['cart'])->toBeEmpty();
    }
});

it('mantém a primeira etapa, reconhece abandono e isola empresas no funil', function () {
    $other = pdvContext();
    ['admin' => $admin,'company' => $company,'branch' => $branch] = pdvContext();
    $tracker = app(ChatFunnelTracker::class);
    $session = bin2hex(random_bytes(32));
    $tracker->record($session, $company->id, $branch->id, null, 1, 4567, false, null);
    $tracker->record(bin2hex(random_bytes(32)), $other['company']->id, $other['branch']->id, null, 1, 12345, false, null);
    $this->travel(31)->minutes();
    $tracker->record($session, $company->id, $branch->id, null, 1, 4567, true, null);
    expect(DB::table('chat_funnel_sessions')->count())->toBe(2);
    Livewire::actingAs($admin)->test(ChatFunnel::class)->assertSee('45,67')->assertDontSee('123,45')
        ->set('branch', (string) $other['branch']->id)->assertDontSee('45,67')->assertDontSee('123,45');
});

it('vincula o pagamento ao funil uma única vez', function () {
    ['company' => $company,'order' => $order,'branch' => $branch] = whatsappOrderContext([], false);
    $tracker = app(ChatFunnelTracker::class);
    $key = bin2hex(random_bytes(32));
    $tracker->record($key, $company->id, $branch->id, null, 1, 5000, true, $order->id);
    $tracker->paid($order->id);
    $paid = DB::table('chat_funnel_sessions')->value('paid_at');
    $this->travel(3)->minutes();
    $tracker->paid($order->id);
    expect($paid)->not->toBeNull()->and(DB::table('chat_funnel_sessions')->value('paid_at'))->toBe($paid);
});

it('limita resultados da busca à empresa atual', function () {
    $other = pdvContext();
    $other['product']->update(['name' => 'Pizza de outra loja']);
    ['admin' => $admin,'product' => $product] = pdvContext();
    $product->update(['name' => 'Pizza da casa']);
    Livewire::actingAs($admin)->test(CommandPalette::class)->set('search', 'Pizza')->assertSee('Pizza da casa')->assertDontSee('Pizza de outra loja')
        ->assertSee(route('admin.products.edit', $product))
        ->set('search', 'Novo produto')->assertSee(route('admin.products.create'));
});

it('só despacha Pix ativo no chat com consentimento e toggle', function ($channel, $type, $optIn, $enabled, $expected) {
    Queue::fake();
    ['order' => $order,'settings' => $settings] = whatsappOrderContext(['status' => 'awaiting_payment', 'channel' => $channel, 'order_type' => $type], true, $optIn);
    $settings->update(['notify_on_awaiting_payment' => $enabled]);
    $payment = Payment::create(['order_id' => $order->id, 'amount' => 50, 'payment_gateway' => 'vindi', 'payment_token' => hash('sha256', uniqid()), 'status' => 'pending', 'expires_at' => now()->addMinutes(30), 'pix_copy_paste' => 'PIX-TESTE']);
    $payment->touch();
    $payment->fresh()->touch();
    $jobs = Queue::pushed(SendWhatsAppOrderNotificationJob::class, fn ($job) => $job->event === 'awaiting_payment');
    expect($jobs)->toHaveCount($expected);
    if ($expected) {
        $service = app(WhatsAppService::class);
        expect($service->resolveTemplate($order->fresh(), 'awaiting_payment')['params'][3])->toBe('PIX-TESTE');
        $this->travel(31)->minutes();
        expect($service->resolveTemplate($order->fresh(), 'awaiting_payment'))->toBeNull();
    }
})->with([['chat', 'delivery', true, true, 1], ['chat', 'delivery', false, true, 0], ['chat', 'delivery', true, false, 0], ['ifood', 'delivery', true, true, 0], ['chat', 'pdv', true, true, 0]]);
