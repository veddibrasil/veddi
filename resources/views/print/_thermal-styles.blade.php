@php
    $paperWidth = (int) ($paperWidth ?? 80);
    $isNarrow = $paperWidth <= 58;
    // Largura que a cabeça térmica imprime (ThermalReceiptPaper::printableWidthMm): o conteúdo fica
    // centralizado nela e as bordas do papel ficam em branco, em vez de o driver cortar a ponta das linhas.
    $printableMm = isset($printableMm) ? (float) $printableMm : null;
@endphp
<style>
    @page { margin: 0; }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body {
        font-family: 'DejaVu Sans Mono', monospace;
        font-size: {{ $isNarrow ? '8.5px' : '10px' }};
        line-height: 1.3;
        color: #000;
        background: #fff;
        @if ($printableMm)
        width: {{ $printableMm }}mm;
        margin: 0 auto;
        padding: {{ $isNarrow ? '7px 0' : '9px 0' }};
        @else
        padding: {{ $isNarrow ? '7px 5px' : '9px 8px' }};
        @endif
        overflow-wrap: break-word;
        word-wrap: break-word;
    }

    /* Alinhamento e tipografia */
    .center { text-align: center; }
    .right { text-align: right; }
    .bold { font-weight: bold; }
    .sm { font-size: {{ $isNarrow ? '7.5px' : '8.5px' }}; }
    .muted, .brand, .order-number, .troco, .option-price, .negative { color: #000; }
    .brand { font-size: {{ $isNarrow ? '10.5px' : '12.5px' }}; font-weight: bold; line-height: 1.25; }
    .order-number, .troco { font-weight: bold; }
    .nowrap { white-space: nowrap; }
    .option-price { white-space: nowrap; }
    .key, .break-all { overflow-wrap: break-word; word-wrap: break-word; word-break: break-all; }

    /* Separadores */
    .divider { border-top: 1px dashed #000; margin: {{ $isNarrow ? '4px 0' : '5px 0' }}; }
    .divider-light { border-top: 1px dashed #000; margin: 3px 0; }
    .divider-strong { border-top: 2px solid #000; margin: {{ $isNarrow ? '5px 0' : '6px 0' }}; }

    /* Faixas e títulos de seção */
    .type-banner {
        text-align: center;
        font-weight: bold;
        font-size: {{ $isNarrow ? '9.5px' : '11px' }};
        letter-spacing: {{ $isNarrow ? '0.6px' : '1.2px' }};
        padding: {{ $isNarrow ? '4px 3px' : '5px 4px' }};
        margin-bottom: {{ $isNarrow ? '4px' : '5px' }};
        background-color: #000;
        color: #fff;
    }
    .type-banner-sub {
        font-size: {{ $isNarrow ? '8.5px' : '10px' }};
        letter-spacing: {{ $isNarrow ? '0.3px' : '0.8px' }};
    }
    .station-banner {
        text-align: center;
        font-weight: bold;
        font-size: {{ $isNarrow ? '11px' : '13px' }};
        letter-spacing: {{ $isNarrow ? '0.5px' : '1px' }};
        padding: {{ $isNarrow ? '4px 3px' : '5px 4px' }};
        margin-bottom: 4px;
        background-color: #000;
        color: #fff;
    }
    .channel-banner {
        font-weight: bold;
        font-size: {{ $isNarrow ? '9px' : '10px' }};
        letter-spacing: {{ $isNarrow ? '0.5px' : '1px' }};
        padding: 3px 2px 2px;
        margin: {{ $isNarrow ? '5px 0 2px' : '6px 0 2px' }};
        border-top: 2px solid #000;
        color: #000;
    }
    .section-title {
        font-weight: bold;
        font-size: {{ $isNarrow ? '8.5px' : '10px' }};
        letter-spacing: {{ $isNarrow ? '0.4px' : '0.8px' }};
        color: #000;
        margin-top: 2px;
        margin-bottom: 2px;
    }
    .warning {
        text-align: center;
        font-weight: bold;
        font-size: {{ $isNarrow ? '8px' : '9px' }};
        border: 1px solid #000;
        padding: 3px 4px;
        margin: 4px 0;
    }

    /* Tabelas chave-valor: valor à direita nunca quebra R$ e número; coluna esquerda quebra limpo com respiro */
    .row {
        width: 100%;
        border-collapse: collapse;
        margin: 1px 0;
    }
    .row td {
        padding: 1px 0;
        vertical-align: top;
        overflow-wrap: break-word;
        word-wrap: break-word;
    }
    .row td:first-child {
        padding-right: {{ $isNarrow ? '4px' : '6px' }};
    }
    .row td.val {
        text-align: right;
        white-space: nowrap;
        width: 1%;
        padding-left: {{ $isNarrow ? '4px' : '6px' }};
    }
    .row td.val-wrap {
        text-align: right;
        padding-left: {{ $isNarrow ? '4px' : '6px' }};
        overflow-wrap: break-word;
        word-wrap: break-word;
    }
    .row tr.total-row td {
        border-top: 1px solid #000;
        padding-top: 3px;
    }

    /* Itens e totais */
    .item-title {
        font-weight: bold;
        font-size: {{ $isNarrow ? '9px' : '10.5px' }};
    }
    .item-price {
        font-weight: bold;
        font-size: {{ $isNarrow ? '9px' : '10.5px' }};
        text-align: right;
        white-space: nowrap;
        width: 1%;
        padding-left: {{ $isNarrow ? '4px' : '6px' }};
    }
    .item-qty {
        font-size: {{ $isNarrow ? '7.5px' : '8.5px' }};
        color: #000;
        padding-left: {{ $isNarrow ? '6px' : '8px' }};
        padding-bottom: 2px;
    }
    .item-options {
        padding-left: {{ $isNarrow ? '6px' : '8px' }};
        padding-top: 1px;
        font-size: {{ $isNarrow ? '8px' : '9.5px' }};
        color: #000;
    }
    .item-obs {
        padding-left: {{ $isNarrow ? '6px' : '8px' }};
        font-size: {{ $isNarrow ? '8px' : '9px' }};
        font-weight: bold;
    }
    .total-label {
        font-weight: bold;
        font-size: {{ $isNarrow ? '9.5px' : '12px' }};
        color: #000;
    }
    .total-value {
        font-weight: bold;
        font-size: {{ $isNarrow ? '9.5px' : '12px' }};
        text-align: right;
        white-space: nowrap;
        width: 1%;
        padding-left: {{ $isNarrow ? '4px' : '6px' }};
        color: #000;
    }

    /* Estações (cozinha / bar / entrega) */
    .short-number {
        text-align: center;
        font-weight: bold;
        font-size: {{ $isNarrow ? '20px' : '24px' }};
        line-height: 1.1;
        margin: 2px 0;
    }
    .item-name {
        font-weight: bold;
        font-size: {{ $isNarrow ? '10.5px' : '12.5px' }};
    }
    .option {
        font-weight: bold;
        font-size: {{ $isNarrow ? '9.5px' : '11.5px' }};
        padding-left: {{ $isNarrow ? '8px' : '10px' }};
    }
    .group {
        padding-left: {{ $isNarrow ? '4px' : '6px' }};
    }
    .handoff { margin-top: 4px; }
    .handoff-tall {
        font-size: {{ $isNarrow ? '10.5px' : '12.5px' }};
        padding: 2px 0;
    }

    /* Endereço, QR e rodapé */
    .address-bar {
        margin-top: 4px;
        border-left: 3px solid #000;
        padding-left: 5px;
    }
    .qr-wrap {
        text-align: center;
        margin-top: 6px;
        padding-bottom: 6px;
    }
    .qr-img {
        width: {{ $isNarrow ? '104px' : '120px' }};
        height: {{ $isNarrow ? '104px' : '120px' }};
        max-width: 100%;
    }
    .footer {
        text-align: center;
        font-size: {{ $isNarrow ? '7.5px' : '8.5px' }};
        color: #000;
    }
</style>
