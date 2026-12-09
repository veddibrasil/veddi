<?php

use App\Livewire\Kiosk\KioskApp;
use App\Models\Branch;
use App\Models\CardTerminalCustomer;
use App\Models\Company;
use App\Models\Kiosk;
use App\Models\PaymentTerminal;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\Kiosk\KioskPairingService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

function kioskFixture(string $suffix = 'a', array $companyOverrides = []): array
{
    $company = Company::create(array_merge([
        'name' => "Empresa {$suffix}",
        'slug' => "empresa-{$suffix}-".uniqid(),
        'order_prefix' => 'TTM',
        'active' => true,
        'status' => 'ACTIVE',
        'kiosk_module_enabled' => true,
    ], $companyOverrides));
    app()->instance('current.company', $company);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => "Filial {$suffix}",
        'address' => 'Rua A, 1',
        'city' => 'SP',
        'active' => true,
        'opens_at' => '00:00:00',
        'closes_at' => '23:59:59',
    ]);

    $category = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Lanches', 'active' => true, 'sort_order' => 1,
    ]);

    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => "Burger {$suffix}",
        'price' => 25.0,
        'active' => true,
        'available_in_totem' => true,
        'sort_order' => 1,
    ]);
    DB::table('branch_product')->insert(['branch_id' => $branch->id, 'product_id' => $product->id, 'available' => 1]);

    $kiosk = Kiosk::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'name' => "Totem {$suffix}",
    ]);

    return ['company' => $company, 'branch' => $branch, 'product' => $product, 'kiosk' => $kiosk->fresh()];
}

function kioskPair(Kiosk $kiosk): string
{
    $pairing = app(KioskPairingService::class);

    return $pairing->redeem($pairing->issueCode($kiosk))['token'];
}

function kioskWithCard(string $suffix = 'x'): array
{
    $ctx = kioskFixture($suffix, ['pdv_module_enabled' => true]);

    $document = str_pad((string) crc32($suffix), 14, '0', STR_PAD_LEFT);
    $customer = CardTerminalCustomer::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'provider' => 'connecttef', 'document' => $document,
        'request_identifier' => 'veddi-'.$suffix, 'active' => true,
    ]);
    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'branch_id' => $ctx['branch']->id, 'card_terminal_customer_id' => $customer->id,
        'name' => 'POS totem', 'mode' => 'connecttef', 'status' => 'active', 'external_terminal_id' => 'SP-'.$suffix,
    ]);
    $ctx['kiosk']->update(['payment_terminal_id' => $terminal->id, 'payment_methods' => ['card', 'pix', 'counter']]);
    $ctx['branch']->update(['phone' => '(11) 94000-1234', 'payment_methods' => ['chat' => ['pickup' => ['pix_online', 'cash']]]]);

    return $ctx + ['terminal' => $terminal, 'kiosk' => $ctx['kiosk']->fresh(), 'document' => $document];
}

/** Totem sem maquininha: o Pix sai com QR na tela. */
function kioskWithoutTerminal(array $ctx): array
{
    $ctx['kiosk']->update(['payment_terminal_id' => null]);

    return ['kiosk' => $ctx['kiosk']->fresh()] + $ctx;
}

function kioskCart(array $ctx, int $qty = 1): array
{
    return ['k' => ['product_id' => $ctx['product']->id, 'qty' => $qty]];
}

function kioskScreen(array $ctx): \Livewire\Features\SupportTesting\Testable
{
    app()->instance('current.company', $ctx['company']);
    app()->instance('current.kiosk', $ctx['kiosk']);

    return Livewire::test(KioskApp::class);
}

/** Troca o desenho do cupom por um que devolve o próprio texto (a senha no lugar do marcador), para conferir o conteúdo. */
function kioskPlainPrint(): void
{
    app()->instance(\App\Services\Kiosk\KioskTicketImage::class, new class extends \App\Services\Kiosk\KioskTicketImage
    {
        public function render(string $text, ?string $code = null, ?string $marker = null, ?string $qr = null): string
        {
            $text = $qr === null ? $text : str_replace(\App\Services\Kiosk\KioskTicketText::QR_MARKER, '[QR '.$qr.']', $text);

            return $code === null ? $text : str_replace((string) $marker, $code, $text);
        }
    });
}
