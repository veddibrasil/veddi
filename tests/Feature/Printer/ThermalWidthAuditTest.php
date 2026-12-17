<?php

use App\Contracts\PrinterServiceInterface;
use App\Models\Branch;
use App\Models\BranchPrinter;
use App\Models\Company;
use App\Models\Customer;
use App\Models\FiscalNote;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\Printer\EscPosPrinterService;
use App\Support\Printing\ThermalReceiptPaper;
use App\Support\Printing\ThermalWriter;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\Frame;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\EscPosDecoder;

uses(RefreshDatabase::class);

/**
 * Auditoria de largura: todo cupom ESC/POS é decodificado como a bobina o imprimiria e nenhuma linha
 * pode passar das colunas da impressora (caractere x multiplicador de largura). Dados agressivos:
 * nomes enormes, palavras sem espaço, acentos, opções, observações, endereço e valores grandes.
 */
function widthAuditOrder(int $paperWidthMm, ?int $columns = null): Order
{
    $company = Company::create([
        'name' => 'Salgaderia Artesanal Muito Comprida e Gostosa Ltda',
        'slug' => 'width-'.uniqid(),
        'order_prefix' => 'WA',
        'active' => true,
    ]);
    app()->instance('current.company', $company);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial Shopping Metropolitano Zona Sul',
        'address' => 'Avenida Presidente Juscelino Kubitschek de Oliveira',
        'city' => 'São José dos Pinhais',
        'active' => true,
    ]);

    foreach (BranchPrinter::STATIONS as $station) {
        BranchPrinter::create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'name' => ucfirst($station),
            'station' => $station,
            'connection_type' => 'usb',
            'printer_name' => 'Elgin i7 '.$station,
            'paper_width' => $paperWidthMm,
            'columns' => $columns,
            'auto_print' => true,
            'active' => true,
        ]);
    }

    $customer = Customer::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Maria das Graças Albuquerque de Nóbrega Figueiredo',
        'phone' => '41999990001',
    ]);

    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'subtotal' => 12345.67,
        'delivery_fee' => 12.50,
        'service_fee' => 1234.57,
        'discount' => 100.00,
        'total' => 13492.74,
        'fee' => 0,
        'net_value' => 13492.74,
        'status' => 'paid',
        'payment_method' => 'cash',
        'cash_received' => 20000.00,
        'cash_change' => 6507.26,
        'order_type' => 'delivery',
        'notes' => 'Entregar na portaria sem tocar a campainha, o bebê está dormindo — obrigado!',
        'scheduled_at' => Carbon::parse('2026-12-20 19:30'),
        'delivery_address' => 'Rua Desembargador Westphalen de Albuquerque Maranhão',
        'delivery_number' => '1234-B',
        'delivery_complement' => 'Bloco 3, apartamento 1204, ao lado da padaria',
        'delivery_neighborhood' => 'Jardim Social e Bairro Alto',
        'delivery_city' => 'Curitiba',
    ]);

    $kitchen = ProductCategory::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Salgados', 'station' => 'cozinha']);
    $bar = ProductCategory::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Bebidas', 'station' => 'bar']);

    $coxinha = Product::withoutGlobalScopes()->create(['company_id' => $company->id, 'product_category_id' => $kitchen->id, 'name' => 'Coxinha', 'price' => 10, 'active' => true]);
    $suco = Product::withoutGlobalScopes()->create(['company_id' => $company->id, 'product_category_id' => $bar->id, 'name' => 'Suco', 'price' => 10, 'active' => true]);

    OrderItem::create([
        'order_id' => $order->id,
        'product_id' => $coxinha->id,
        'product_name' => 'Combo Gigante Especialíssimo de Salgados Sortidos Premium com Catupiry',
        'unit_price' => 1234.57,
        'quantity' => 10,
        'subtotal' => 12345.67,
        'notes' => 'Sem cebola, bem passadinho e cortado ao meio, por favor, obrigada',
        'options' => [
            ['group_name' => 'Escolha o recheio principal do combo', 'selections' => [
                ['qty' => 12, 'name' => 'Frango com Catupiry Original Cremoso', 'additional_price' => 1234.56],
                ['qty' => 1, 'name' => 'Supercalifragilisticexpialidocious_sem_espaco_nenhum_no_nome', 'additional_price' => 0],
            ]],
        ],
    ]);
    OrderItem::create([
        'order_id' => $order->id,
        'product_id' => $suco->id,
        'product_name' => 'Suco Natural de Laranja Pera com Acerola e Gengibre 500ml Gelado',
        'unit_price' => 12.00,
        'quantity' => 2,
        'subtotal' => 24.00,
    ]);

    return $order->load('items.product.category', 'customer', 'branch.printers', 'payment', 'coupon');
}

function widthAuditFiscalNote(Order $order, string $qr): FiscalNote
{
    return FiscalNote::create([
        'company_id' => $order->company_id,
        'order_id' => $order->id,
        'status' => 'authorized',
        'access_key' => 'NFe'.str_repeat('4123', 11),
        'protocol' => '141260000123456',
        'data' => [
            'customer_cpf_cnpj' => '11144477735',
            'raw_response' => [
                'numero' => '12345',
                'serie' => '1',
                'data_autorizacao' => '2026-12-17T10:20:30-03:00',
                'qrcode_url' => $qr,
                'url_consulta_nf' => 'http://www.fazenda.pr.gov.br/nfce/consulta-publica-completa',
            ],
        ],
    ]);
}

$qrCompact = 'http://www.fazenda.pr.gov.br/nfce/qrcode?p=41261211222333000144650010000123451123456789|2|1|1|ABCDEF0123456789ABCDEF0123456789ABCDEF01';

dataset('bobinas', [
    '58mm / 32 colunas' => [58, null, 32],
    '80mm / 48 colunas' => [80, null, 48],
    '80mm / 42 colunas (modelo estreito)' => [80, 42, 42],
    '58mm / 30 colunas (modelo estreito)' => [58, 30, 30],
]);

test('cupom de cada estação não passa das colunas da bobina', function (int $mm, ?int $override, int $expected) {
    $order = widthAuditOrder($mm, $override);
    $service = app(PrinterServiceInterface::class);

    foreach (BranchPrinter::STATIONS as $station) {
        $bytes = $service->buildOrderReceipt($order, $station, $order->company);
        $overflow = EscPosDecoder::overflow($bytes, $expected);

        expect($overflow)->toBe([], "estação {$station} em {$expected} colunas: ".json_encode(array_column($overflow, 'text')));
    }
})->with('bobinas');

test('cupom de estação cabe também com pedido agendado, mesa e atendente', function (int $mm, ?int $override, int $expected) {
    $order = widthAuditOrder($mm, $override);
    $order->update(['table_label' => 'Mesa 12 - Varanda externa dos fundos']);
    $service = app(PrinterServiceInterface::class);

    foreach (['geral', 'cozinha'] as $station) {
        $bytes = $service->buildOrderReceipt($order->fresh(['items', 'branch.printers']), $station, $order->company, null, true);

        expect(EscPosDecoder::overflow($bytes, $expected))->toBe([]);
    }
})->with('bobinas');

test('cupom fiscal NFC-e não passa das colunas e o QR cabe na bobina', function (int $mm, ?int $override, int $expected) use ($qrCompact) {
    $order = widthAuditOrder($mm, $override);
    $note = widthAuditFiscalNote($order, $qrCompact);

    $bytes = app(PrinterServiceInterface::class)->buildFiscalNoteReceipt($note, $order, $order->company, $expected);
    $decoded = EscPosDecoder::decode($bytes);

    expect(EscPosDecoder::overflow($bytes, $expected))->toBe([]);
    expect($decoded['qrs'])->not->toBeEmpty();

    // 58mm = 384 pontos; 80mm = 576. QR maior que a área impressa é cortado e não lê.
    $dots = $expected <= 36 ? 384 : 576;

    foreach ($decoded['qrs'] as $qr) {
        expect(EscPosDecoder::qrDots(strlen($qr['data']), $qr['module']))->toBeLessThanOrEqual($dots);
    }
})->with('bobinas');

test('QR de NFC-e grande encolhe o módulo para caber em 58mm', function () {
    $order = widthAuditOrder(58);
    $longQr = 'https://www.sefaz.rs.gov.br/NFCE/NFCE-COM.aspx?p=41261211222333000144650010000123451123456789|2|1|1|ABCDEF0123456789ABCDEF0123456789ABCDEF01&extra='.str_repeat('x', 150);
    $note = widthAuditFiscalNote($order, $longQr);

    $bytes = app(PrinterServiceInterface::class)->buildFiscalNoteReceipt($note, $order, $order->company, 32);
    $qrs = EscPosDecoder::decode($bytes)['qrs'];

    expect($qrs)->toHaveCount(1)
        ->and(strlen($qrs[0]['data']))->toBeGreaterThan(271)
        // Com módulo 6 esta URL (versão 11, 69 módulos) ocuparia 414 pontos, mais que os 384 da bobina.
        ->and($qrs[0]['module'])->toBeLessThan(6)
        ->and(EscPosDecoder::qrDots(strlen($qrs[0]['data']), $qrs[0]['module']))->toBeLessThanOrEqual(384);
});

test('fechamento de pedidos não passa das colunas', function (int $mm, ?int $override, int $expected) {
    $channel = [
        'count' => 1234, 'cancelled_count' => 12, 'pending_count' => 3, 'discounts' => 12345.00, 'revenue' => 123456.78,
        'payments' => ['cash' => 20000.00, 'pix' => 50000.00, 'card' => 53456.78, 'split' => 10000.00, 'other' => 5.00],
        'staff' => ['count' => 12, 'total' => 1234.56],
    ];
    $report = ['date' => Carbon::parse('2026-12-08'), 'delivery' => $channel, 'pdv' => $channel, 'geral' => $channel];
    $company = new Company(['name' => 'Salgaderia Artesanal Muito Comprida e Gostosa Ltda']);

    $bytes = app(PrinterServiceInterface::class)->buildClosingReceipt($report, $company, $expected);

    expect(EscPosDecoder::overflow($bytes, $expected))->toBe([]);
})->with('bobinas');

test('columnsFor respeita o ajuste da impressora e cai no padrão da bobina', function () {
    expect(ThermalWriter::columnsFor(58))->toBe(32)
        ->and(ThermalWriter::columnsFor(80))->toBe(48)
        ->and(ThermalWriter::columnsFor(80, 42))->toBe(42)
        ->and(ThermalWriter::columnsFor(58, null))->toBe(32)
        ->and(ThermalWriter::columnsFor(80, 99))->toBe(48)
        ->and(ThermalWriter::columnsFor(58, 8))->toBe(32);
});

/** Borda direita mais distante (pt) de qualquer elemento do HTML renderizado na largura da bobina. */
function widthAuditPdfRightEdge(string $view, array $data, int $mm, ?int $columns = null): array
{
    $html = view($view, ['paperWidth' => $mm, 'printableMm' => ThermalReceiptPaper::printableWidthMm($mm, $columns)] + $data)->render();
    $pageWidth = $mm * 72 / 25.4;
    $right = 0.0;
    $left = PHP_FLOAT_MAX;
    $pages = 0;

    $pdf = Pdf::loadHTML($html)->setPaper(ThermalReceiptPaper::forWidthMm($mm));
    $pdf->getDomPDF()->setCallbacks([[
        'event' => 'end_frame',
        'f' => function (Frame $frame) use (&$right, &$left) {
            // Só texto e imagem: html/body/tabelas sempre ocupam a página inteira.
            if (! $frame->is_text_node() && $frame->get_node()->nodeName !== 'img') {
                return;
            }

            $box = $frame->get_border_box();
            $right = max($right, $box['x'] + $box['w']);
            $left = min($left, $box['x']);
        },
    ]]);
    $pdf->render();
    $pages = $pdf->getDomPDF()->getCanvas()->get_page_count();

    return ['right' => $right, 'left' => $left, 'page' => $pageWidth, 'pages' => $pages];
}

test('cupons em PDF ficam dentro da área que a cabeça térmica imprime', function (int $mm, ?int $columns) {
    $order = widthAuditOrder($mm, $columns)->load('branch.printers', 'items.product.category', 'activeFiscalNote');
    $company = $order->company;
    $effectiveColumns = $order->branch->receiptColumns('geral');

    $views = [
        'cupom geral' => ['livewire.admin.orders.receipt', compact('order', 'company')],
    ];

    foreach (['cozinha', 'bar', 'entrega'] as $station) {
        $items = $station === 'entrega' ? $order->items : $order->items->filter(fn ($item) => $item->matchesStation($station))->values();
        $handoffFooter = EscPosPrinterService::handoffFooterLines($order, $station);
        $views["cupom {$station}"] = ['livewire.admin.orders.receipt-station', compact('order', 'company', 'station', 'items', 'handoffFooter')];
    }

    $note = widthAuditFiscalNote($order, 'http://www.fazenda.pr.gov.br/nfce/qrcode?p=4444|2|2|1|ABC');
    $views['nota fiscal'] = ['livewire.admin.orders.receipt-fiscal-note', ['order' => $order, 'note' => $note, 'company' => $company, 'qrCode' => $note->qrCodeDataUri()]];

    $printablePt = ThermalReceiptPaper::printableWidthMm($mm, $effectiveColumns) * 72 / 25.4;

    foreach ($views as $label => [$view, $data]) {
        $measure = widthAuditPdfRightEdge($view, $data, $mm, $effectiveColumns);
        $margin = ($measure['page'] - $printablePt) / 2;

        expect($measure['right'])->toBeGreaterThan($measure['page'] * 0.3, "{$label}: medição vazia");
        expect($measure['left'])->toBeGreaterThanOrEqual($margin - 0.5, "{$label} em {$mm}mm/{$effectiveColumns}col começa antes da área imprimível");
        expect($measure['right'])->toBeLessThanOrEqual($measure['page'] - $margin + 0.5, "{$label} em {$mm}mm/{$effectiveColumns}col passa da área imprimível (".round($measure['right'], 1).'pt, limite '.round($measure['page'] - $margin, 1).'pt)');
        expect($measure['pages'])->toBe(1, "{$label} em {$mm}mm virou mais de uma página");
    }
})->with([
    '58mm padrão' => [58, null],
    '80mm padrão' => [80, null],
    '80mm / 42 colunas' => [80, 42],
]);

test('linha de pedido agendado não deixa os asteriscos sozinhos em 32 colunas', function () {
    $order = widthAuditOrder(58);

    $lines = array_column(EscPosDecoder::decode(app(PrinterServiceInterface::class)->buildOrderReceipt($order, 'geral', $order->company))['lines'], 'text');

    expect($lines)->toContain('AGENDADO: 20/12/2026 19:30')
        ->and(array_filter($lines, fn (string $line) => trim($line) === '***'))->toBe([]);
});
