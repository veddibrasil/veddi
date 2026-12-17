<?php

namespace App\Services\Printer;

use App\Contracts\PrinterServiceInterface;
use App\Models\BranchPrinter;
use App\Models\Company;
use App\Models\FiscalNote;
use App\Models\Order;
use App\Models\OrderItem;
use App\Support\Orders\OrderFulfillment;
use App\Support\Printing\ThermalWriter;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Mike42\Escpos\PrintConnectors\MemoryPrintConnector;
use Mike42\Escpos\Printer;

class EscPosPrinterService implements PrinterServiceInterface
{
    private const CONNECT_TIMEOUT_SECONDS = 3;

    private const STATION_LABELS = [
        'geral' => null,
        'cozinha' => 'COZINHA',
        'bar' => 'BAR',
        'entrega' => 'ENTREGA',
    ];

    public function testConnection(BranchPrinter $printer): bool
    {
        // Impressora USB fala com o navegador do caixa via driver do SO, não pela
        // rede — o backend não tem como alcançá-la daqui, então não há o que testar.
        if ($printer->connection_type === 'usb') {
            return true;
        }

        $socket = @fsockopen($printer->ip_address, $printer->port, $errorCode, $errorMessage, self::CONNECT_TIMEOUT_SECONDS);

        if ($socket === false) {
            return false;
        }

        fclose($socket);

        return true;
    }

    public function buildTestPage(BranchPrinter $printer): string
    {
        $connector = new MemoryPrintConnector;
        $escpos = new Printer($connector);
        $columns = $printer->receiptColumns();
        $paper = new ThermalWriter($escpos, $columns);

        $paper->banner('TESTE DE LARGURA');
        $paper->line(($printer->name ?: ucfirst($printer->station)).' - papel '.(int) $printer->paper_width.'mm', center: true);
        $paper->line("Colunas configuradas: {$columns}", bold: true, center: true);
        $paper->divider('=');

        // Régua: a última linha precisa terminar no mesmo número, inteira e sem quebrar.
        $ruler = substr(str_repeat('1234567890', (int) ceil($columns / 10)), 0, $columns);
        $paper->line('Regua de colunas:');
        $paper->line(substr(str_repeat('         |', (int) ceil($columns / 10)), 0, $columns));
        $paper->line($ruler);
        $paper->line('Bordas (os dois colchetes devem aparecer):');
        $paper->line('['.str_repeat('-', max(0, $columns - 2)).']');
        $paper->divider('=');

        $paper->line('Item e valor na mesma linha:');
        $paper->row('2x Coxinha de frango com catupiry', 'R$ 12.345,67');
        $paper->row('Subtotal', 'R$ 1.234,56');
        $paper->total('TOTAL', 'R$ 12.345,67');
        $paper->large('#123', 3);
        $paper->divider();

        $paper->line('Como ler: se a regua quebrar em duas linhas ou o ultimo numero sumir, reduza as colunas desta impressora; se sobrar espaco a direita, aumente.', center: true);

        $qr = 'https://veddi.com.br/teste-de-impressao';
        $escpos->setJustification(Printer::JUSTIFY_CENTER);
        $escpos->feed();
        $escpos->qrCode($qr, Printer::QR_ECLEVEL_L, $paper->qrModuleSize($qr));
        $escpos->setJustification(Printer::JUSTIFY_LEFT);

        $escpos->feed(2);
        $escpos->cut();

        $data = $connector->getData();
        $escpos->close();

        return $data;
    }

    public function buildOrderReceipt(Order $order, string $station, ?Company $company = null, ?Collection $itemsOverride = null, ?bool $newItemsOnly = null): string
    {
        $newItemsOnly ??= $itemsOverride !== null;
        $connector = new MemoryPrintConnector;
        $printer = new Printer($connector);
        $paper = new ThermalWriter($printer, $order->branch->receiptColumns($station));

        $isGeneralReceipt = $station === 'geral';
        // Cozinha/bar não levam cabeçalho da loja: a primeira coisa do papel é o tipo e o número do pedido.
        $isProductionTicket = in_array($station, ['cozinha', 'bar'], true);
        $marketplace = $order->marketplaceDetails();
        $ticket = $order->totemTicket();

        if (! $isProductionTicket) {
            $this->printHeader($paper, $order, $company, $isGeneralReceipt);
        }

        $isPreBill = $isGeneralReceipt && (bool) $order->is_open_tab;

        if ($isPreBill) {
            $paper->banner('CONFERENCIA DE CONTA');
            $paper->line('Sem valor fiscal - mesa ainda aberta', center: true);
        } else {
            $fulfillment = OrderFulfillment::for($order);
            $paper->banner($fulfillment->isHandoff() ? '*** '.$fulfillment->banner().' ***' : $fulfillment->banner());
        }

        $label = self::STATION_LABELS[$station] ?? null;

        if ($label !== null) {
            $paper->line($newItemsOnly ? "== {$label} - ITEM NOVO ==" : "== {$label} ==", bold: true, center: true);
        }

        if ($order->scheduled_at && ! $marketplace) {
            $scheduled = 'AGENDADO: '.$order->scheduled_at->setTimezone(config('app.timezone'))->format('d/m/Y H:i');
            // Os asteriscos só entram quando cabem: em 32 colunas "***" sobrava sozinho na linha de baixo.
            $paper->line(strlen($scheduled) + 8 <= $paper->columns() ? "*** {$scheduled} ***" : $scheduled, bold: true, center: true, tall: true);
        }

        if (! $isGeneralReceipt) {
            $paper->large($this->shortNumber($order), 3);
        }

        $paper->line($marketplace ? "Pedido: {$marketplace->channelLabel()} #{$marketplace->displayId()} ({$order->order_number})" : "Pedido: {$order->order_number}");

        if ($ticket) {
            $paper->line("Senha: {$ticket}", bold: true, tall: true);
        }

        if ($order->table_label) {
            $paper->line("Mesa/Comanda: {$order->table_label}", bold: true);
        }

        $paper->line('Data: '.$order->created_at->format('d/m/Y H:i'));

        if ($isGeneralReceipt && $order->attendant) {
            $paper->line("Atendente: {$order->attendant->name}");
        }

        if ($marketplace) {
            $paper->divider();
            foreach ($marketplace->receiptLines($station) as $line) {
                $paper->line($line['text'], bold: $line['bold']);
            }
        }

        $paper->divider('=');

        $items = match (true) {
            $itemsOverride !== null => $itemsOverride,
            // geral/entrega sempre levam o pedido inteiro (cupom de cliente/balcão e
            // guia de entrega). cozinha/bar sempre filtram por categoria, pra cozinha
            // nunca imprimir item de bar (e vice-versa).
            in_array($station, ['geral', 'entrega'], true) => $order->items,
            default => $order->items->filter(fn ($item) => $item->matchesStation($station))->values(),
        };

        if ($items->isEmpty()) {
            $paper->line('Nenhum item desta estacao neste pedido.', center: true);
        }

        if ($isGeneralReceipt) {
            foreach ($items as $item) {
                $this->printPricedItem($paper, $item);
            }
        } else {
            $this->printProductionItems($paper, $items->values());
        }

        if ($isGeneralReceipt) {
            $paper->divider();
            $this->printTotals($paper, $order);

            if ((float) $order->delivery_fee <= 0 && $order->isDeliveryOrder()) {
                $paper->row('Frete', 'Gratis');
            }

            $paper->total('TOTAL', $this->money($order->total));
            if ($isPreBill && $order->tabPaidAmount() > 0) {
                $paper->row('Ja pago', $this->money($order->tabPaidAmount()));
                $paper->total('SALDO', $this->money($order->tabBalance()));
            }
            $paper->divider();

            // Pedido de marketplace: forma de pagamento e troco já saíram no bloco da plataforma.
            if ($isPreBill) {
                $paper->line('Status: CONTA ABERTA (CONFERENCIA)', bold: true, center: true);
            } elseif ($marketplace) {
                $paper->banner($marketplace->pendingAmount() > 0
                    ? 'COBRAR '.$this->money($marketplace->pendingAmount())
                    : 'PAGO NO '.mb_strtoupper($marketplace->channelLabel()));
            } else {
                $this->printPayment($paper, $order, highlightUnpaid: true);
            }

            $paper->divider();
            $this->printCustomerAndAddress($paper, $order);
        }

        if ($order->notes) {
            $paper->divider();
            $paper->line("Obs. do pedido: {$order->notes}", bold: true, tall: ! $isGeneralReceipt);
        }

        $handoffFooter = self::handoffFooterLines($order, $station);
        if ($handoffFooter !== []) {
            $paper->divider();
            $this->printFooterLines($paper, $handoffFooter);
        }

        if ($isGeneralReceipt) {
            if ($company?->canUseFiscalNotes() && $order->activeFiscalNote) {
                $paper->divider();
                $paper->line($order->activeFiscalNote->status === 'authorized' ? 'NFC-e autorizada' : 'NFC-e em processamento', center: true);
            }

            $paper->divider();
            $paper->line('Obrigado pela preferencia!', center: true);
        }

        $printer->feed(2);
        $printer->cut();

        $data = $connector->getData();
        $printer->close();

        return $data;
    }

    public function buildFiscalNoteReceipt(FiscalNote $note, Order $order, ?Company $company = null, ?int $columns = null): string
    {
        $connector = new MemoryPrintConnector;
        $printer = new Printer($connector);
        $paper = new ThermalWriter($printer, $columns ?? $order->branch->receiptColumns('geral'));
        $issuer = $note->issuerDetails();
        $raw = $note->raw_response;

        $paper->line($issuer['name'], bold: true, center: true);

        if ($issuer['cnpj']) {
            $paper->line('CNPJ: '.$issuer['cnpj'], center: true);
        }

        if ($issuer['street']) {
            $paper->line($issuer['street'].($issuer['number'] ? ', '.$issuer['number'] : ''), center: true);
            $paper->line($issuer['neighborhood'].($issuer['city'] ? ' - '.$issuer['city'] : '').($issuer['state'] ? '/'.$issuer['state'] : ''), center: true);
        }

        $printer->feed();
        $paper->line('DANFE NFC-e', bold: true, center: true);
        $paper->line("Documento Auxiliar da Nota Fiscal\nde Consumidor Eletronica", center: true);
        if ($note->environment === 'homologacao') {
            $paper->line("EMITIDA EM AMBIENTE DE HOMOLOGACAO\nSEM VALOR FISCAL", bold: true, center: true);
        }

        $paper->divider();
        $paper->line("Pedido: {$order->order_number}");
        $paper->line('Data: '.$order->created_at->format('d/m/Y H:i'));
        $paper->divider();

        foreach ($order->items as $item) {
            $paper->row("{$item->quantity}x {$item->product_name}", $this->money($item->subtotal));

            if ($item->quantity > 1) {
                $paper->line('   '.$this->money($item->unit_price).' / un.');
            }
        }

        $paper->divider();
        $this->printTotals($paper, $order);
        $paper->total('TOTAL', $this->money($order->total));
        $paper->divider();
        $this->printPayment($paper, $order);
        $paper->divider();

        $customerDocument = $note->data['customer_cpf_cnpj'] ?? null;

        if ($customerDocument) {
            $paper->line("CPF/CNPJ do consumidor:\n{$customerDocument}");
        } else {
            $paper->line('CONSUMIDOR NAO IDENTIFICADO');
        }

        $paper->divider();

        if (! empty($raw['numero'])) {
            $paper->line('NFC-e no '.$raw['numero'].' Serie '.($raw['serie'] ?? ''));
        }

        $protocol = $note->protocol ?? ($raw['protocolo'] ?? ($raw['protocolo_autorizacao'] ?? null));

        if (filled($protocol)) {
            $paper->line("Protocolo de autorizacao:\n{$protocol}");
        }

        if (! empty($raw['data_autorizacao'])) {
            $paper->line('Autorizada em: '.$raw['data_autorizacao']);
        }

        if ($note->access_key) {
            // Focus devolve a chave com prefixo "NFe"; o QR oficial (qrcode_url) e o portal
            // de consulta (url_consulta_nf) são da SEFAZ da UF — só a chave não abre a nota.
            $accessKey = \App\Support\Fiscal\AccessKey::normalize($note->access_key);

            $printer->feed();
            $paper->line('Chave de acesso', center: true);
            // Blocos de 4 dígitos, quantos couberem inteiros em cada linha.
            foreach (array_chunk(str_split($accessKey, 4), intdiv($paper->columns() + 1, 5)) as $groups) {
                $paper->line(implode(' ', $groups), center: true);
            }
            $qrData = (string) ($raw['qrcode_url'] ?? $accessKey);
            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->feed();
            // Módulo do QR pela bobina: URL longa em 58 mm com módulo 6 passa dos 384 pontos e não lê.
            $printer->qrCode($qrData, Printer::QR_ECLEVEL_L, $paper->qrModuleSize($qrData));
            $printer->feed();
            // Endereço sem quebra por palavra (partido no meio ele fica ilegível para quem digita):
            // só vira duas linhas, em pedaços da largura da bobina, quando não cabe numa.
            $paper->line('Consulte pela Chave de Acesso em', center: true);
            $paper->unbroken((string) ($raw['url_consulta_nf'] ?? 'www.nfce.fazenda.gov.br'));
            $printer->setJustification(Printer::JUSTIFY_LEFT);
        }

        $printer->feed(2);
        $printer->cut();

        $data = $connector->getData();
        $printer->close();

        return $data;
    }

    public function buildClosingReceipt(array $report, ?Company $company = null, ?int $columns = null): string
    {
        $connector = new MemoryPrintConnector;
        $printer = new Printer($connector);
        $paper = new ThermalWriter($printer, $columns ?? ThermalWriter::columnsFor(80));

        $paper->line($company?->name ?? config('app.name'), bold: true, center: true);
        $printer->feed();
        $paper->line('== FECHAMENTO DE PEDIDOS ==', bold: true, center: true);

        $paper->divider();
        $paper->row('Data', $report['date']->format('d/m/Y'));
        $paper->row('Emitido em', now()->format('d/m/Y H:i:s'));

        foreach (['delivery' => 'DELIVERY', 'pdv' => 'PDV', 'geral' => 'GERAL'] as $key => $label) {
            $channel = $report[$key];

            $paper->divider('=');
            $paper->line($label, bold: true);

            $paper->row('Pedidos', (string) $channel['count']);
            $paper->row('Cancelados/reembolsados', (string) $channel['cancelled_count']);
            if (($channel['pending_count'] ?? 0) > 0) {
                $paper->row('Aguardando pagamento', (string) $channel['pending_count']);
            }
            $paper->row('Descontos', $this->money($channel['discounts']));
            $paper->row('Dinheiro', $this->money($channel['payments']['cash']));
            $paper->row('PIX', $this->money($channel['payments']['pix']));
            $paper->row('Cartao', $this->money($channel['payments']['card']));
            if (($channel['payments']['split'] ?? 0) > 0) {
                $paper->row('Dividido', $this->money($channel['payments']['split']));
            }
            if (($channel['payments']['other'] ?? 0) > 0) {
                $paper->row('Outros', $this->money($channel['payments']['other']));
            }

            $paper->row("TOTAL {$label}", $this->money($channel['revenue']), bold: true, tall: true);

            if (($channel['staff']['count'] ?? 0) > 0) {
                $paper->row("Consumo funcionarios ({$channel['staff']['count']}), fora do total", $this->money($channel['staff']['total']));
            }
        }

        $paper->divider();
        $paper->line('Fim do fechamento de pedidos - '.$report['date']->format('d/m/Y'), center: true);

        $printer->feed(2);
        $printer->cut();

        $data = $connector->getData();
        $printer->close();

        return $data;
    }

    private function printHeader(ThermalWriter $paper, Order $order, ?Company $company, bool $withAddress): void
    {
        $companyName = (string) ($company?->name ?? config('app.name'));
        $paper->line($companyName, bold: true, center: true);

        // Filial com o mesmo nome da empresa sairia como linha repetida.
        if (mb_strtolower(trim($order->branch->name)) !== mb_strtolower(trim($companyName))) {
            $paper->line($order->branch->name, center: true);
        }

        if ($withAddress && $order->branch->address) {
            $paper->line(str_replace(' — ', ' - ', $order->branch->displayAddress()), center: true);
        }
    }

    /** Número que a cozinha chama: senha do totem, número do marketplace ou o final do pedido. */
    private function shortNumber(Order $order): string
    {
        if ($ticket = $order->totemTicket()) {
            return $ticket;
        }

        if ($marketplace = $order->marketplaceDetails()) {
            return '#'.$marketplace->displayId();
        }

        return preg_match('/(\d+)\s*$/', (string) $order->order_number, $match) ? '#'.$match[1] : (string) $order->order_number;
    }

    private function printProductionItems(ThermalWriter $paper, Collection $items): void
    {
        foreach ($items as $index => $item) {
            if ($index > 0) {
                $paper->divider();
            }

            $paper->line("{$item->quantity}x {$item->product_name}", bold: true, tall: true);
            $this->printOptions($paper, $item, priced: false);

            if ($item->notes) {
                $paper->line("  Obs: {$item->notes}", bold: true, tall: true);
            }
        }

        if ($items->isNotEmpty()) {
            $count = (int) $items->sum('quantity');

            $paper->divider('=');
            $paper->line($count === 1 ? '1 ITEM' : "{$count} ITENS", bold: true, center: true);
        }
    }

    private function printPricedItem(ThermalWriter $paper, OrderItem $item): void
    {
        $paper->row("{$item->quantity}x {$item->product_name}", $this->money($item->subtotal), bold: true);

        if ($item->quantity > 1) {
            $paper->line('   '.$this->money($item->unit_price).' / un.');
        }

        $this->printOptions($paper, $item, priced: true);

        if ($item->notes) {
            $paper->line("   Obs: {$item->notes}", bold: true);
        }
    }

    private function printOptions(ThermalWriter $paper, OrderItem $item, bool $priced): void
    {
        foreach ($item->options ?? [] as $group) {
            if (empty($group['selections'])) {
                continue;
            }

            $title = (string) ($group['group_name'] ?? 'Opcoes');

            // Grupo cadastrado só com ponto ou símbolo não vira linha no papel.
            if (preg_match('/[\p{L}\p{N}]/u', $title)) {
                $paper->line("  {$title}:");
            }

            foreach ($group['selections'] as $selection) {
                $additional = (float) ($selection['additional_price'] ?? 0);
                $price = $priced && $additional > 0 ? ' (+'.$this->money($additional).')' : '';

                $paper->line("   > {$selection['qty']}x {$selection['name']}{$price}", bold: ! $priced, tall: ! $priced);
            }
        }
    }

    private function money(mixed $value): string
    {
        return OrderFulfillment::money((float) $value);
    }

    /** Linhas até o total, sem ele: cada cupom põe o que precisa antes de fechar a conta. */
    private function printTotals(ThermalWriter $paper, Order $order): void
    {
        $paper->row('Subtotal', $this->money($order->subtotal));

        if ((float) $order->delivery_fee > 0) {
            $paper->row('Frete', $this->money($order->delivery_fee));
        }

        if ((float) $order->service_fee > 0) {
            $paper->row(\Illuminate\Support\Str::ascii($order->serviceFeeLabel()), $this->money($order->service_fee));
        }

        if ((float) $order->couvert_fee > 0) {
            $paper->row('Couvert artistico', $this->money($order->couvert_fee));
        }

        if ((float) $order->discount > 0) {
            $couponLabel = $order->coupon ? ' ('.$order->coupon->code.')' : '';
            $paper->row("Desconto{$couponLabel}", '- '.$this->money($order->discount));
        }

        if ((float) ($order->manual_discount ?? 0) > 0) {
            $paper->row($order->marketplaceDetails() ? 'Cupom '.$order->marketplaceDetails()->channelLabel() : 'Desconto operador', '- '.$this->money($order->manual_discount));
        }
    }

    private function printPayment(ThermalWriter $paper, Order $order, bool $highlightUnpaid = false): void
    {
        if ($order->payment_method === 'split') {
            $paper->row('Pagamento', 'Dividido');

            foreach ($order->payments as $partPayment) {
                $partLabel = match ($partPayment->payment_gateway) {
                    'cash' => 'Dinheiro',
                    'card_machine', 'connecttef' => $partPayment->card_type === 'pix' ? 'PIX' : 'Cartao',
                    'pix_manual' => 'PIX',
                    default => $partPayment->payment_gateway,
                };

                $paper->row("  {$partLabel}", $this->money($partPayment->amount));
            }
        } else {
            $method = match (true) {
                $order->payment_method === 'pix' => 'PIX',
                in_array($order->payment_method, ['card', 'credit_card'], true) => 'Cartao',
                $order->payment_method === 'cash' => 'Dinheiro',
                $order->payment_method === 'staff' => 'Consumo de funcionario'.($order->staffUser ? ': '.$order->staffUser->name : ''),
                default => (string) $order->payment_method,
            };

            $paper->row('Pagamento', $method);
        }

        if (in_array($order->payment_method, ['cash', 'split'], true) && (float) $order->cash_received > 0) {
            $paper->row('Recebido', $this->money($order->cash_received));
            $paper->row('Troco', $this->money($order->cash_change ?? 0), bold: true);
        }

        if ($order->payment?->status === 'paid') {
            $paper->line('Status: PAGO', bold: true);
        } elseif ($highlightUnpaid && $order->payment_method !== 'staff') {
            $paper->banner('NAO PAGO');
        } else {
            $paper->line('Status: NAO PAGO', bold: true);
        }
    }

    /**
     * Rodapé de quem solta o pedido: tipo, horário combinado, horas, cliente, endereço e
     * pagamento. Sai no cupom da cozinha quando o pedido é de entrega/retirada (a cozinha
     * despacha) e sempre no cupom de entrega. As mesmas linhas alimentam o térmico e o PDF
     * (receipt-station), pra papel nenhum discordar do outro.
     *
     * Marketplace: contato, código de coleta, pagamento e troco vêm do bloco da plataforma
     * (`receiptLines('entrega')`) sem as linhas que o cupom já imprimiu no topo; o resumo
     * genérico de pagamento fica de fora pra não repetir.
     *
     * @return array<int, array{text: string, bold: bool, center: bool, size: string, divider: bool}>
     */
    public static function handoffFooterLines(Order $order, string $station): array
    {
        $fulfillment = OrderFulfillment::for($order);

        $applies = match ($station) {
            'cozinha' => $fulfillment->isHandoff(),
            'entrega' => true,
            default => false,
        };

        if (! $applies) {
            return [];
        }

        $line = fn (string $text, bool $bold = false, bool $center = false, string $size = 'normal') => [
            'text' => $text, 'bold' => $bold, 'center' => $center, 'size' => $size, 'divider' => false,
        ];
        $divider = ['text' => '', 'bold' => false, 'center' => false, 'size' => 'normal', 'divider' => true];
        $money = fn (float $value) => OrderFulfillment::money($value);

        $timezone = config('app.timezone');
        $now = now()->setTimezone($timezone);
        $clock = fn (CarbonInterface $at) => $at->isSameDay($now) ? $at->format('H:i') : $at->format('d/m H:i');

        $lines = [];

        if ($dueAt = $fulfillment->dueAt()) {
            $lines[] = $line('AGENDADO PARA '.$dueAt->format('d/m H:i'), true, true, 'tall');
        }

        $createdAt = $order->created_at?->copy()->setTimezone($timezone);
        $acceptedAt = $order->chat_accepted_at?->copy()->setTimezone($timezone);
        $times = array_filter([
            $createdAt ? 'Pedido '.$clock($createdAt) : null,
            $acceptedAt ? 'Aceito '.$clock($acceptedAt) : null,
        ]);
        if ($times !== []) {
            $lines[] = $line(implode(' | ', $times));
        }
        $lines[] = $line('Impresso '.$clock($now));

        $marketplace = $order->marketplaceDetails();
        $customer = $order->customer;
        $contact = [];

        if ($customer && $customer->phone !== 'pdv-guest') {
            $contact[] = $line((string) $customer->name, true);

            // Marketplace guarda um marcador no telefone; o contato sai no bloco da plataforma.
            if (! $marketplace && $customer->phone) {
                $contact[] = $line('Tel: '.$customer->phone);
            }
        }

        if ($fulfillment->kind() === OrderFulfillment::DELIVERY && $order->delivery_address_id) {
            $contact[] = $line(trim($order->delivery_address.($order->delivery_number ? ', '.$order->delivery_number : '')), true);

            if ($order->delivery_complement) {
                $contact[] = $line((string) $order->delivery_complement);
            }

            $district = trim(($order->delivery_neighborhood ?? '').($order->delivery_city ? ' - '.$order->delivery_city : ''), ' -');
            if ($district !== '') {
                $contact[] = $line($district);
            }
        }

        if ($contact !== []) {
            $lines = [...$lines, $divider, ...$contact];
        }

        if ($marketplace) {
            $alreadyPrinted = array_column($marketplace->receiptLines($station), 'text');
            $platformLines = array_values(array_filter(
                $marketplace->receiptLines('entrega'),
                fn (array $platformLine) => ! in_array($platformLine['text'], $alreadyPrinted, true),
            ));

            if ($platformLines !== []) {
                $lines[] = $divider;
                foreach ($platformLines as $platformLine) {
                    $lines[] = $line($platformLine['text'], $platformLine['bold']);
                }
            }
        }

        $lines[] = $divider;

        if (! $marketplace) {
            $size = $fulfillment->payment()['state'] === OrderFulfillment::PAYMENT_COLLECT ? 'tall' : 'normal';
            $lines[] = $line(mb_strtoupper(str_replace(' · ', ' - ', $fulfillment->paymentHeadline())), true, false, $size);

            if ($changeLine = $fulfillment->changeLine()) {
                $lines[] = $line(mb_strtoupper($changeLine), true, false, 'tall');
            }
        }

        if ((float) $order->delivery_fee > 0) {
            $lines[] = $line('Taxa de entrega: '.$money((float) $order->delivery_fee));
        }

        $lines[] = $line('TOTAL: '.$money((float) $order->total), true);

        return $lines;
    }

    /** @param  array<int, array{text: string, bold: bool, center: bool, size: string, divider: bool}>  $lines */
    private function printFooterLines(ThermalWriter $paper, array $lines): void
    {
        foreach ($lines as $line) {
            if ($line['divider']) {
                $paper->divider();

                continue;
            }

            $paper->line($line['text'], bold: $line['bold'], center: $line['center'], tall: $line['size'] === 'tall');
        }
    }

    private function printCustomerAndAddress(ThermalWriter $paper, Order $order): void
    {
        $isGuestCustomer = $order->customer?->phone === 'pdv-guest';

        if (! $isGuestCustomer && $order->customer) {
            $paper->line($order->customer->name, bold: true);

            // Cadastro de marketplace guarda um marcador interno no telefone; o contato
            // (0800/virtual + localizador) já saiu no bloco da plataforma.
            if (! $order->isMarketplaceOrder()) {
                $paper->line((string) $order->customer->phone);
            }
        }

        if ($order->delivery_address_id) {
            $paper->line('ENDERECO DE ENTREGA', bold: true);
            $paper->line($order->delivery_address.($order->delivery_number ? ', '.$order->delivery_number : ''), bold: true);

            if ($order->delivery_complement) {
                $paper->line($order->delivery_complement);
            }

            $paper->line($order->delivery_neighborhood.($order->delivery_city ? ' - '.$order->delivery_city : ''));
        }
    }
}
