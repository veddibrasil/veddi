<?php

use App\Contracts\PrinterServiceInterface;
use App\Models\Branch;
use App\Models\BranchPrinter;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Kiosk;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PdvCashSession;
use App\Models\User;
use App\Services\Kiosk\KioskPrintDocuments;
use App\Services\Kiosk\KioskTicketText;
use App\Support\Printing\ThermalWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mike42\Escpos\PrintConnectors\MemoryPrintConnector;
use Mike42\Escpos\Printer;

uses(RefreshDatabase::class);

function extractPdfWidthMm(string $pdfBytes): float
{
    preg_match('#/MediaBox\s*\[\s*[\d.]+\s+[\d.]+\s+([\d.]+)\s+([\d.]+)\s*\]#', $pdfBytes, $box);

    return (float) $box[1] * 25.4 / 72;
}

function stripEscPosCommands(string $raw): string
{
    // Remove ESC/POS control sequences (ESC *, GS *, etc.) leaving printable lines.
    $clean = preg_replace('/\x1B[@E!aG-]|(\x1D[V!B].)|\x1B[aE!].|\x1D[k\(].*/s', '', $raw) ?? $raw;
    $clean = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', $clean) ?? $clean;

    return $clean;
}

test('ThermalWriter não estoura a largura de 32 colunas em row() e total() com textos longos', function () {
    $connector = new MemoryPrintConnector;
    $printer = new Printer($connector);
    $writer = new ThermalWriter($printer, 32);

    $writer->row('Pagamento', 'Consumo de funcionario: Mariana Aparecida Fernandes');
    $writer->row('Desconto (SUPERPROMOCAO2026)', '- R$ 1.234,56');
    $writer->total('TOTAL DELIVERY', 'R$ 123.456,78');
    $writer->total('VALOR TOTAL A PAGAR NO BALCAO', 'R$ 12.345,67');

    $text = stripEscPosCommands($connector->getData());
    $printer->close();

    foreach (explode("\n", trim($text)) as $line) {
        expect(strlen($line))->toBeLessThanOrEqual(32);
    }

    expect($text)->toContain('Mariana')
        ->toContain('Aparecida Fernandes')
        ->toContain('R$ 123.456,78')
        ->toContain('R$ 12.345,67');
});

test('KioskTicketText não estoura a largura configurada na bobina de 32 colunas', function () {
    $company = Company::create([
        'name' => 'Salgaderia Artesanal Muito Comprida Ltda',
        'slug' => 'kiosk-width-'.uniqid(),
        'order_prefix' => 'KW',
        'active' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial Shopping Metropolitano',
        'address' => 'Av Principal, 100',
        'city' => 'SP',
        'active' => true,
    ]);
    $customer = Customer::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Totem',
        'phone' => 'pdv-guest',
    ]);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'subtotal' => 12345.67,
        'discount' => 100.00,
        'total' => 12245.67,
        'net_value' => 12245.67,
        'status' => 'paid',
        'payment_method' => 'pix',
        'order_type' => 'pickup',
        'pickup_code' => 42,
    ]);
    OrderItem::create([
        'order_id' => $order->id,
        'product_name' => 'Combo Gigante Especialissimo de Salgados Sortidos',
        'quantity' => 10,
        'unit_price' => 1234.57,
        'subtotal' => 12345.67,
    ]);

    $text = app(KioskTicketText::class)->build($order->load(['items', 'company', 'branch', 'payments']), 32);

    foreach (explode("\n", trim($text)) as $line) {
        expect(strlen($line))->toBeLessThanOrEqual(32);
    }
});

test('fechamento de pedidos em PDF respeita bobina de 58 mm configurada na filial', function () {
    $company = Company::create([
        'name' => 'Loja 58mm',
        'slug' => 'loja-58mm-'.uniqid(),
        'order_prefix' => 'L58',
        'active' => true,
    ]);
    app()->instance('current.company', $company);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Unidade 58',
        'address' => 'Rua A, 10',
        'city' => 'SP',
        'active' => true,
    ]);

    BranchPrinter::create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'name' => 'Termica 58',
        'station' => 'geral',
        'connection_type' => 'usb',
        'printer_name' => 'POS-58',
        'paper_width' => 58,
        'active' => true,
    ]);

    $admin = User::factory()->create(['is_super_admin' => true]);

    $response = $this->actingAs($admin)->get(route('admin.orders.closing.pdf', ['company_id' => $company->id]));

    $response->assertOk();
    expect(extractPdfWidthMm($response->getContent()))->toEqualWithDelta(58.0, 0.5);
});

test('fechamento de caixa em PDF usa largura da impressora ativa mesmo quando não é estação geral', function () {
    $this->seed(\Database\Seeders\PermissionSeeder::class);

    $company = Company::create([
        'name' => 'PDV 58mm',
        'slug' => 'pdv-58mm-'.uniqid(),
        'order_prefix' => 'P58',
        'active' => true,
        'pdv_module_enabled' => true,
    ]);
    app()->instance('current.company', $company);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial 58',
        'address' => 'Rua B, 20',
        'city' => 'SP',
        'active' => true,
    ]);

    BranchPrinter::create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'name' => 'Cozinha 58',
        'station' => 'cozinha',
        'connection_type' => 'usb',
        'printer_name' => 'POS-58',
        'paper_width' => 58,
        'active' => true,
    ]);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    $session = PdvCashSession::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'user_id' => $admin->id,
        'terminal_name' => 'Caixa 1',
        'opening_amount' => 100.00,
        'closing_amount' => 100.00,
        'expected_amount' => 100.00,
        'closed_at' => now(),
    ]);

    $response = $this->actingAs($admin)->get(route('admin.pdv.cash-session.print', $session));

    $response->assertOk();
    expect(extractPdfWidthMm($response->getContent()))->toEqualWithDelta(58.0, 0.5);
});

test('relatório de pedidos em PDF renderiza padronizado sem font-weight 600 e com período', function () {
    $company = Company::create([
        'name' => 'Empresa Padrao PDF',
        'slug' => 'empresa-padrao-pdf-'.uniqid(),
        'order_prefix' => 'PP',
        'active' => true,
    ]);

    $html = view('livewire.admin.orders.report-pdf', [
        'orders' => collect(),
        'company' => $company,
        'filters' => [
            'period' => '01/12/2026 a 08/12/2026',
            'badges' => ['Pagamento: PIX'],
        ],
    ])->render();

    expect($html)
        ->toContain('01/12/2026 a 08/12/2026')
        ->toContain('Pagamento: PIX')
        ->toContain('table-layout: fixed')
        ->toContain('page-number')
        ->not->toContain('font-weight: 600');
});

test('KioskPrintDocuments adapta largura HTML do navegador à área imprimível da bobina de 58 mm', function () {
    $company = Company::create([
        'name' => 'Totem 58mm',
        'slug' => 'totem-58mm-'.uniqid(),
        'order_prefix' => 'T58',
        'active' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial Totem',
        'address' => 'Rua C, 30',
        'city' => 'SP',
        'active' => true,
    ]);
    BranchPrinter::create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'name' => 'Balcao 58',
        'station' => 'geral',
        'connection_type' => 'usb',
        'printer_name' => 'POS-58',
        'paper_width' => 58,
        'active' => true,
    ]);
    $kiosk = Kiosk::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'name' => 'Totem 1',
        'printer_mode' => 'device',
        'active' => true,
    ]);

    $doc = app(KioskPrintDocuments::class)->test($kiosk);

    expect($doc['html'])
        ->toContain('size:58mm auto')
        // 58 mm de papel imprimem 48 mm (32 colunas x 1,5 mm); passar disso o driver corta nas bordas.
        ->toContain('width:48mm');
});

test('EscPosPrinterService::buildClosingReceipt inclui aguardando pagamento e cabe em 32 colunas', function () {
    $company = new Company(['name' => 'Loja Fechamento']);
    $channel = [
        'count' => 10,
        'cancelled_count' => 1,
        'pending_count' => 3,
        'discounts' => 25.00,
        'revenue' => 1234.56,
        'payments' => ['cash' => 200.00, 'pix' => 500.00, 'card' => 534.56, 'split' => 0, 'other' => 0],
        'staff' => ['count' => 0, 'total' => 0],
    ];
    $report = [
        'date' => Carbon::parse('2026-12-08'),
        'delivery' => $channel,
        'pdv' => $channel,
        'geral' => $channel,
    ];

    $bytes = app(PrinterServiceInterface::class)->buildClosingReceipt($report, $company, 32);
    $text = stripEscPosCommands($bytes);

    expect($text)->toContain('Aguardando pagamento');

    foreach (explode("\n", trim($text)) as $line) {
        expect(strlen($line))->toBeLessThanOrEqual(32);
    }
});
