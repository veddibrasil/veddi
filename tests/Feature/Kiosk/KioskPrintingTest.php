<?php

use App\Jobs\PrintKioskTicketJob;
use App\Livewire\Admin\Kiosks\Index as KiosksIndex;
use App\Models\CompanyFiscalConfig;
use App\Models\FiscalNote;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Kiosk\KioskPrintDocuments;
use App\Services\Kiosk\KioskTicketText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeCardTerminalGateway;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->gateway = new FakeCardTerminalGateway;
    app()->instance(\App\Contracts\CardTerminalGatewayInterface::class, $this->gateway);
    Event::fake([\App\Events\NewOrderPlaced::class]);
    kioskPlainPrint();
});

/** Totem com a impressora escolhida; devolve a tela já no passo de pagamento. */
function printScreen(array &$ctx, string $mode): \Livewire\Features\SupportTesting\Testable
{
    $ctx['kiosk']->update(['printer_mode' => $mode]);
    $ctx['kiosk'] = $ctx['kiosk']->fresh();

    return kioskScreen($ctx)
        ->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)
        ->call('checkout')->call('toIdentify')->call('skipIdentity');
}

/** Leva a tela do cartão até "pedido confirmado", como a aprovação da maquininha faria. */
function payByCard(\Livewire\Features\SupportTesting\Testable $screen): Order
{
    $screen->call('pay', 'card', 'credit')->assertSet('step', 'card_wait');
    $order = Order::withoutGlobalScopes()->latest('id')->firstOrFail();
    Payment::where('order_id', $order->id)->update(['status' => 'paid', 'terminal_status' => 'approved', 'card_brand' => 'visa', 'card_auth_code' => 'A1B2', 'acquirer_transaction_id' => '99887766']);
    $order->update(['status' => 'paid', 'kiosk_released_at' => now()]);
    $screen->call('poll')->assertSet('step', 'done');

    return $order->fresh();
}

function authorizeNote(Order $order): FiscalNote
{
    return FiscalNote::create([
        'company_id' => $order->company_id, 'branch_id' => $order->branch_id, 'order_id' => $order->id,
        'model' => '65', 'status' => 'authorized', 'environment' => 'homologacao', 'issuer_cnpj' => '52997689000174',
        'access_key' => str_repeat('41', 22), 'number' => 10, 'series' => 1,
        'protocol' => '141260000123456',
        'data' => [
            'issued_at' => '2026-12-03T15:20:00-03:00',
            'raw_response' => ['qrcode_url' => 'https://sefaz.test/qr?p=1', 'url_consulta_nf' => 'https://sefaz.test/consulta'],
            // O que foi enviado à SEFAZ manda no papel (rateio de desconto e acréscimo incluídos).
            'request_payload' => [
                'items' => [['codigo_produto' => '7', 'descricao' => 'Combo Duplo Smash com Batata Rustica Grande', 'quantidade_comercial' => 2, 'unidade_comercial' => 'UN', 'valor_unitario_comercial' => 15, 'valor_bruto' => 30, 'valor_desconto' => 5]],
                'formas_pagamento' => [['forma_pagamento' => '04', 'valor_pagamento' => 25]],
            ],
        ],
    ]);
}

test('impressora do aparelho: a senha sai sozinha, com a senha em fonte grande, sem dados do cliente', function () {
    $ctx = kioskWithCard();
    $screen = printScreen($ctx, 'device')->call('pay', 'counter');

    $screen->assertSet('step', 'counter_done')
        ->assertDispatched('kiosk-print', function (string $event, array $params) {
            $bytes = base64_decode($params['escpos']);

            return $params['document'] === 'ticket'
                && str_contains($bytes, "\x1d!\x55")           // GS ! 6x6
                && str_contains($bytes, 'PAGUE NO CAIXA')
                && str_contains($bytes, 'NAO E DOCUMENTO FISCAL')
                && str_contains($params['html'], '<div class="code">001</div>');
        })
        ->assertSee('Retire o cupom com a senha')
        ->assertSee('Imprimir cupom de novo')
        ->assertDontSee('Imprimir recibo')          // ainda não pagou
        ->assertDontSee('Imprimir nota fiscal');

    $screen->call('printDoc', 'receipt')->assertForbidden();
});

test('impressora do aparelho: pagou, sai um cupom só com senha e recibo; no máximo 2 vias', function () {
    $ctx = kioskWithCard();
    $screen = printScreen($ctx, 'device');
    payByCard($screen);

    $screen->assertSet('printed', ['ticket' => 1])->assertDontSee('Imprimir recibo')->assertSee('Imprimir cupom de novo')
        ->assertDispatched('kiosk-print', function (string $event, array $params) {
            $bytes = base64_decode($params['escpos']);

            return str_contains($bytes, 'RETIRE NO BALCAO') && str_contains($bytes, 'TOTAL PAGO')
                && str_contains($bytes, 'Cartao de credito') && str_contains($bytes, 'Bandeira: VISA')
                && str_contains($bytes, 'NSU: 99887766') && str_contains($bytes, 'NAO E DOCUMENTO FISCAL');
        });
    $screen->call('printDoc', 'ticket')->call('printDoc', 'ticket')->assertSet('printed.ticket', 2);
    $screen->call('printDoc', 'receipt')->assertForbidden();
});

test('cupom: nome longo quebra em linhas, nada é cortado na bobina', function () {
    $ctx = kioskWithCard();
    $order = app(\App\Services\Kiosk\KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'counter')['order'];
    $order->load(['items', 'company', 'branch', 'payments']);
    $order->company->name = 'Hamburgueria Artesanal do Mister Coxinha e Companhia';
    $order->items[0]->product_name = 'Combo Duplo Smash com Batata Rustica e Refrigerante Lata';
    $order->items[0]->options = [['group_name' => 'Molho', 'selections' => [['qty' => 1, 'name' => 'Maionese defumada da casa com ervas finas']]]];

    foreach ([32, 24] as $width) {
        $text = (new KioskTicketText)->build($order, $width);
        $words = preg_replace('/\s+/', ' ', $text);

        expect(max(array_map('strlen', explode("\n", $text))))->toBeLessThanOrEqual($width)
            ->and($words)->toContain('Hamburgueria')->toContain('Companhia')
            ->toContain('Lata')->toContain('ervas finas');
    }
});

test('ConnectTEF devolve "falhou" com mensagem de sucesso: conta como impresso; erro de verdade segue falha', function () {
    Queue::fake([PrintKioskTicketJob::class]);
    $ctx = kioskWithCard();
    $order = app(\App\Services\Kiosk\KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'counter')['order'];

    $send = function (string $id, array $result) use ($order) {
        $reference = 'kt-'.$order->id.'-'.$id;
        $order->update(['kiosk_ticket_ref' => $reference, 'kiosk_ticket_status' => 'sent']);
        $event = \App\Models\CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => $id, 'type' => 'impressao.falhou',
            'reference' => $reference, 'payload' => ['dados' => ['referencia' => $reference, 'resultadoSmartPOS' => $result]], 'received_at' => now()]);
        (new \App\Jobs\ProcessCardTerminalEvent($event->id))->handle(
            app(\App\Services\Payment\Terminal\CardTerminalLinkService::class),
            app(\App\Services\Payment\Terminal\CardTerminalPaymentResolver::class),
            app(\App\Services\Payment\Terminal\CardTerminalRefundResolver::class),
        );

        return $order->fresh()->kiosk_ticket_status;
    };

    expect($send('ok', ['executado' => true, 'codigoStatus' => null, 'mensagemOperador' => 'Impressão realizada com sucesso']))->toBe('printed')
        ->and($send('erro', ['executado' => true, 'codigoStatus' => '1', 'mensagemOperador' => 'Attempt to invoke virtual method']))->toBe('failed')
        ->and($send('sem-papel', ['executado' => true, 'codigoStatus' => null, 'mensagemOperador' => 'Sem papel']))->toBe('failed');
});

test('impressora do aparelho falhou: avisa para anotar, marca o pedido e a falha não gasta a via', function () {
    $ctx = kioskWithCard();
    $screen = printScreen($ctx, 'device');
    $order = payByCard($screen);

    $screen->call('printResult', 'ticket', false)
        ->assertSee('Anote sua senha')
        ->assertSee('Tentar imprimir a senha')
        ->assertSet('printed.ticket', 0);
    expect($order->fresh()->kiosk_ticket_status)->toBe('failed')->and($order->fresh()->status)->toBe('paid');

    $screen->call('printDoc', 'ticket')->call('printResult', 'ticket', true);
    expect($order->fresh()->kiosk_ticket_status)->toBe('sent');
});

test('maquininha: o cupom automático leva senha, itens e dados do cartão', function () {
    Queue::fake([PrintKioskTicketJob::class]);
    $ctx = kioskWithCard();
    $screen = printScreen($ctx, 'smartpos');
    $order = payByCard($screen);

    $screen->assertDontSee('Imprimir recibo')->assertSee('Imprimir cupom de novo')->call('printDoc', 'ticket')->assertSee('Enviado para a maquininha');
    Queue::assertPushed(PrintKioskTicketJob::class, fn ($job) => $job->document === 'ticket' && $job->orderId === $order->id);

    (new PrintKioskTicketJob($order->id))->handle($this->gateway, new KioskTicketText);
    $job = $this->gateway->prints[0];
    $text = base64_decode($job['conteudo']['base64']);

    expect($job['referencia'])->toStartWith('kt-'.$order->id.'-')
        ->and($text)->toContain('SENHA')->toContain('001')->toContain('TOTAL PAGO')->toContain('Autorizacao: A1B2')->toContain('Bandeira: VISA')
        ->and(mb_check_encoding($text, 'ASCII'))->toBeTrue()
        ->and(max(array_map('strlen', explode("\n", $text))))->toBeLessThanOrEqual(32);
});

test('maquininha: sem maquininha identificada a tela não promete papel e a senha fica marcada como falha', function () {
    $ctx = kioskWithCard();
    $order = app(\App\Services\Kiosk\KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'counter')['order'];
    $order->update(['kiosk_ticket_status' => 'queued']);
    $ctx['kiosk']->update(['printer_mode' => 'smartpos']);
    $ctx['terminal']->update(['external_terminal_id' => null]);

    (new PrintKioskTicketJob($order->id))->handle($this->gateway, new KioskTicketText);

    expect($order->fresh()->kiosk_ticket_status)->toBe('failed')->and($this->gateway->prints)->toBe([])
        ->and(app(KioskPrintDocuments::class)->hasPrinter($ctx['kiosk']->fresh()))->toBeFalse();
});

test('nota: aparece "saindo" enquanto emite e vira botão quando autorizada (DANFE no aparelho)', function () {
    Queue::fake([\App\Jobs\AutoIssueFiscalNote::class]);
    $ctx = kioskWithCard('n');
    $ctx['company']->update(['fiscal_notes_enabled' => true]);
    CompanyFiscalConfig::create(['company_id' => $ctx['company']->id, 'branch_id' => $ctx['branch']->id, 'enabled' => true, 'is_default' => true, 'auto_issue_enabled' => true, 'auto_issue_enabled_at' => now()->subDay()]);
    $screen = printScreen($ctx, 'device');
    $order = payByCard($screen);

    $screen->assertSee('Nota fiscal saindo');
    $screen->call('printDoc', 'fiscal')->assertSet('printed', ['ticket' => 1]);

    authorizeNote($order);

    $screen->call('$refresh')->assertSee('Imprimir nota fiscal')->assertDontSee('Ver QR da nota')
        ->call('printDoc', 'fiscal')
        ->assertDispatched('kiosk-print', fn (string $event, array $params) => $params['document'] === 'fiscal'
            && str_contains(base64_decode($params['escpos']), 'DANFE NFC-e')
            && str_contains($params['html'], 'data:image/svg+xml'));
});

test('nota na maquininha: DANFE completo com QR numa segunda impressão; rejeitada manda ao balcão', function () {
    Queue::fake([PrintKioskTicketJob::class]);
    $ctx = kioskWithCard();
    $ctx['company']->update(['fiscal_notes_enabled' => true]);
    $screen = printScreen($ctx, 'smartpos');
    $order = payByCard($screen);

    // Filial sem emissão automática e sem nota.
    $screen->assertSee('peça no balcão');

    $note = authorizeNote($order);
    // Modo "quando o cliente tocar" (padrão): o poll não imprime sozinho.
    $screen->call('refreshDone')->assertSee('Imprimir nota fiscal')->assertSee('Ver QR da nota');
    Queue::assertNotPushed(PrintKioskTicketJob::class, fn ($job) => $job->document === 'fiscal');
    $screen->call('printDoc', 'fiscal')->assertSee('Imprimir nota de novo');
    Queue::assertPushed(PrintKioskTicketJob::class, fn ($job) => $job->document === 'fiscal');

    (new PrintKioskTicketJob($order->id, 'fiscal'))->handle($this->gateway, new KioskTicketText);
    $text = base64_decode($this->gateway->prints[0]['conteudo']['base64']);
    $flat = preg_replace('/\s+/', ' ', $text);

    expect($this->gateway->prints[0]['referencia'])->toStartWith('kn-')
        ->and($flat)->toContain('DANFE NFC-e')->toContain('SEM VALOR FISCAL')->toContain('Batata Rustica Grande')
        ->toContain('Desconto R$ -5,00')->toContain('VALOR A PAGAR R$ 25,00')->toContain('Cartao de debito 25,00')
        ->toContain('CONSUMIDOR NAO IDENTIFICADO')->toContain('Emissao 03/12/2026 15:20:00')->toContain('141260000123456')
        ->toContain('[QR https://sefaz.test/qr?p=1]')
        ->not->toContain('NAO E DOCUMENTO FISCAL')
        ->and(str_replace([' ', "\n"], '', $text))->toContain($note->access_key)
        ->and(max(array_map('strlen', explode("\n", str_replace('[QR https://sefaz.test/qr?p=1]', '', $text)))))->toBeLessThanOrEqual(32);

    $note->update(['status' => 'rejected']);
    $screen->call('$refresh')->assertSee('peça no balcão')->assertDontSee('Imprimir nota');
});

test('nota automática: sai sozinha, uma vez, só depois de autorizada, separada do cupom', function (string $mode) {
    Queue::fake([PrintKioskTicketJob::class, \App\Jobs\AutoIssueFiscalNote::class]);
    $ctx = kioskWithCard();
    $ctx['company']->update(['fiscal_notes_enabled' => true]);
    CompanyFiscalConfig::create(['company_id' => $ctx['company']->id, 'branch_id' => $ctx['branch']->id, 'enabled' => true, 'is_default' => true, 'auto_issue_enabled' => true, 'auto_issue_enabled_at' => now()->subDay()]);
    $ctx['kiosk']->update(['fiscal_print' => 'auto']);
    $screen = printScreen($ctx, $mode);
    $order = payByCard($screen);

    $screen->assertSee('Aguarde a nota fiscal')->call('refreshDone')->assertSet('printed', $mode === 'device' ? ['ticket' => 1] : []);

    authorizeNote($order);
    $screen->call('refreshDone')->call('refreshDone')->assertSet('printed.fiscal', 1);

    if ($mode === 'smartpos') {
        Queue::assertPushed(PrintKioskTicketJob::class, fn ($job) => $job->document === 'fiscal');
        expect(Queue::pushed(PrintKioskTicketJob::class, fn ($job) => $job->document === 'fiscal'))->toHaveCount(1);
    } else {
        $screen->assertSee('Imprimir nota de novo');
    }
})->with(['smartpos', 'device']);

test('DANFE em PNG: QR desenhado com tamanho de leitura (25 mm ou mais) e dentro do papel', function () {
    app()->forgetInstance(\App\Services\Kiosk\KioskTicketImage::class);
    $png = app(\App\Services\Kiosk\KioskTicketImage::class)->render("TOPO\n".KioskTicketText::QR_MARKER."\n", qr: str_repeat('https://sefaz.test/qr?p=41261234', 3));
    $image = imagecreatefromstring($png);
    $dark = ['x' => [], 'y' => []];

    // Só abaixo da linha de texto.
    for ($y = 50; $y < imagesy($image) - 120; $y++) {
        for ($x = 0; $x < imagesx($image); $x++) {
            if (imagecolorsforindex($image, imagecolorat($image, $x, $y))['red'] < 128) {
                $dark['x'][] = $x;
                $dark['y'][] = $y;
            }
        }
    }

    $side = max($dark['x']) - min($dark['x']) + 1;
    expect(imagesx($image))->toBe(384)
        ->and($side)->toBeGreaterThanOrEqual(200)->toBeLessThanOrEqual(384)   // 200 pontos = 25 mm em 203 dpi
        ->and(max($dark['y']) - min($dark['y']) + 1)->toBe($side);
});

test('nota desligada no totem: a tela não fala de nota; sem impressora não há botão de imprimir', function () {
    $ctx = kioskWithCard();
    $ctx['company']->update(['fiscal_notes_enabled' => true]);
    $ctx['kiosk']->update(['issue_fiscal_note' => false]);
    $screen = printScreen($ctx, 'none');
    payByCard($screen);

    $screen->assertSee('Anote sua senha')->assertDontSee('Imprimir')->assertDontSee('Nota fiscal')->assertNotDispatched('kiosk-print');
    $screen->call('printDoc', 'ticket')->assertForbidden();
});

test('menu administrativo: teste de impressão só no aparelho com impressora própria e depois do PIN', function () {
    $ctx = kioskWithCard();
    $ctx['kiosk']->update(['printer_mode' => 'device']);
    $ctx['kiosk']->forceFill(['admin_pin_hash' => \Illuminate\Support\Facades\Hash::make('123456')])->save();
    $ctx['kiosk'] = $ctx['kiosk']->fresh();

    kioskScreen($ctx)->call('adminPrintTest')->assertForbidden();

    kioskScreen($ctx)->call('openAdmin')->set('pin', '123456')->call('verifyPin')
        ->assertSee('Impressora deste aparelho')
        ->call('adminPrintTest')
        ->assertDispatched('kiosk-print', fn (string $event, array $params) => $params['document'] === 'test')
        ->call('printResult', 'test', false)
        ->assertSee('A impressora não respondeu');
});

test('painel: imprimir na maquininha exige maquininha dedicada, mesmo só com pagamento no caixa', function () {
    $ctx = kioskWithCard();
    $admin = User::factory()->create();
    \Illuminate\Support\Facades\DB::table('company_user')->insert(['company_id' => $ctx['company']->id, 'user_id' => $admin->id, 'role' => 'company_admin', 'created_at' => now(), 'updated_at' => now()]);
    app()->instance('current.company', $ctx['company']);
    $ctx['kiosk']->forceFill(['admin_pin_hash' => 'x'])->save();

    \Livewire\Livewire::actingAs($admin)->test(KiosksIndex::class)
        ->call('edit', $ctx['kiosk']->id)
        ->set('methods', ['counter'])->set('terminalId', null)->set('printerMode', 'smartpos')
        ->assertSee('Maquininha deste totem')
        ->call('save')
        ->assertHasErrors('terminalId')
        ->set('terminalId', $ctx['terminal']->id)
        ->set('fiscalPrint', 'auto')
        ->call('save')
        ->assertHasNoErrors();

    expect($ctx['kiosk']->fresh()->fiscal_print)->toBe('auto');

    expect($ctx['kiosk']->fresh()->printer_mode)->toBe('smartpos')
        ->and($ctx['kiosk']->fresh()->payment_terminal_id)->toBe($ctx['terminal']->id);
});

test('QZ Tray no totem: certificado e assinatura só para aparelho pareado que imprime nele', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($key, $pem);
    config(['services.qz.private_key' => base64_encode($pem), 'services.qz.certificate' => base64_encode('-----BEGIN CERTIFICATE-----')]);
    $ctx = kioskWithCard();
    $ctx['kiosk']->update(['printer_mode' => 'device']);

    $this->getJson(route('kiosk.qz-certificate'))->assertUnauthorized();
    $this->postJson(route('kiosk.qz-sign'), ['request' => 'abc'])->assertUnauthorized();

    $this->withCredentials()->withCookie(config('kiosk.token.cookie'), kioskPair($ctx['kiosk']));
    $this->getJson(route('kiosk.qz-certificate'))->assertOk()->assertSee('BEGIN CERTIFICATE');
    $signature = $this->postJson(route('kiosk.qz-sign'), ['request' => 'abc'])->assertOk()->getContent();
    expect(openssl_verify('abc', base64_decode($signature), openssl_pkey_get_details($key)['key'], OPENSSL_ALGO_SHA512))->toBe(1);

    $ctx['kiosk']->update(['printer_mode' => 'smartpos']);
    $this->postJson(route('kiosk.qz-sign'), ['request' => 'abc'])->assertForbidden();
});

test('NFC-e do totem sai da fila lenta, a tela espera por ela e não diz "peça no balcão" no meio da emissão', function () {
    Queue::fake([\App\Jobs\AutoIssueFiscalNote::class]);
    $ctx = kioskWithCard();
    $ctx['company']->update(['fiscal_notes_enabled' => true]);
    CompanyFiscalConfig::create(['company_id' => $ctx['company']->id, 'branch_id' => $ctx['branch']->id, 'enabled' => true, 'is_default' => true, 'auto_issue_enabled' => true, 'auto_issue_enabled_at' => now()->subDay()]);
    $ctx['kiosk']->update(['fiscal_print' => 'auto']);
    $screen = printScreen($ctx, 'device');
    $order = payByCard($screen);

    Queue::assertPushedOn('default', \App\Jobs\AutoIssueFiscalNote::class);
    $screen->assertSeeHtml('data-hold="1"');

    // Job reservou o pedido e ainda não gravou a nota.
    Order::withoutGlobalScopes()->whereKey($order->id)->update(['fiscal_auto_attempted_at' => now()]);
    $screen->call('$refresh')->assertSee('Aguarde a nota fiscal')->assertDontSee('peça no balcão');

    authorizeNote($order);
    $screen->call('refreshDone')->assertSet('printed.fiscal', 1)->assertSeeHtml('data-hold="0"');
});

test('impressora do aparelho leva a impressora da filial, como no PDV, e a nota vai para a marcada', function () {
    $ctx = kioskWithCard();
    \App\Models\BranchPrinter::create(['company_id' => $ctx['company']->id, 'branch_id' => $ctx['branch']->id, 'station' => 'geral', 'connection_type' => 'usb', 'printer_name' => 'BALCAO', 'paper_width' => 58, 'active' => true]);
    $documents = app(KioskPrintDocuments::class);

    printScreen($ctx, 'device')->call('pay', 'counter')
        ->assertDispatched('kiosk-print', fn (string $event, array $params) => $params['printer'] === ['connection_type' => 'usb', 'name' => 'BALCAO', 'ip' => null, 'port' => $params['printer']['port']]);

    \App\Models\BranchPrinter::create(['company_id' => $ctx['company']->id, 'branch_id' => $ctx['branch']->id, 'station' => 'cozinha', 'connection_type' => 'network', 'ip_address' => '10.0.0.9', 'port' => 9100, 'paper_width' => 80, 'active' => true, 'print_fiscal_note' => true]);

    expect($documents->branchPrinter($ctx['kiosk'], KioskPrintDocuments::FISCAL)->ip_address)->toBe('10.0.0.9')
        ->and($documents->branchPrinter($ctx['kiosk'], KioskPrintDocuments::TICKET)->printer_name)->toBe('BALCAO');
});
