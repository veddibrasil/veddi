<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>QR Code das mesas — {{ $branch->name }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: system-ui, -apple-system, 'Segoe UI', sans-serif; color: #111; background: #f5f5f5; }
        .toolbar { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between; padding: 16px 24px; background: #fff; border-bottom: 1px solid #e5e5e5; }
        .toolbar p { margin: 0; font-size: 14px; color: #555; }
        .toolbar button { padding: 10px 18px; min-height: 44px; border-radius: 8px; border: 0; background: #111; color: #fff; font-weight: 600; cursor: pointer; }
        .toolbar button:focus-visible { outline: 2px solid #7A00A3; outline-offset: 2px; }
        .warn { margin: 16px 24px 0; padding: 10px 14px; border-radius: 8px; background: #fff7ed; border: 1px solid #fed7aa; color: #9a3412; font-size: 14px; }
        .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 8cm), 1fr)); gap: 16px; padding: 24px; }
        .card { background: #fff; border: 1px dashed #bbb; border-radius: 12px; padding: 20px; text-align: center; break-inside: avoid; page-break-inside: avoid; }
        .card .company { font-size: 13px; text-transform: uppercase; letter-spacing: .06em; color: #555; margin: 0; }
        .card .table { font-size: 28px; font-weight: 800; margin: 4px 0 12px; }
        .card img { width: 6cm; height: 6cm; }
        .card .hint { font-size: 14px; margin: 12px 0 0; }
        .card .sub { font-size: 12px; color: #666; margin: 4px 0 0; }
        @media print {
            body { background: #fff; }
            .toolbar, .warn { display: none; }
            .grid { padding: 0; gap: 8mm; grid-template-columns: repeat(2, 1fr); }
            @page { margin: 10mm; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <p><strong>{{ $branch->name }}</strong> · {{ $cards->count() }} {{ $cards->count() === 1 ? 'mesa' : 'mesas' }}. Recorte e cole cada cartão na mesa.</p>
        <button type="button" onclick="window.print()">Imprimir</button>
    </div>

    @unless ($enabled)
        <p class="warn" role="alert">O pedido pelo QR está desligado nesta filial: quem ler o QR vê o aviso para chamar o garçom. Ligue em Mesas e comandas.</p>
    @endunless

    @if ($cards->isEmpty())
        <p class="warn" role="alert">Nenhuma mesa ativa nesta filial.</p>
    @endif

    @php
        $subText = match ($branch->table_qr_approval) {
            'none' => 'O pedido vai direto para a cozinha e entra na conta da mesa.',
            'always' => 'O garçom confirma seu pedido e ele entra na conta da mesa.',
            default => 'O pedido entra na conta da mesa após a confirmação inicial do garçom.',
        };
    @endphp
    <div class="grid">
        @foreach ($cards as $card)
            <div class="card">
                <p class="company">{{ $company->name }}</p>
                <p class="table">Mesa {{ $card['number'] }}</p>
                <img src="{{ $card['svg'] }}" alt="QR Code da mesa {{ $card['number'] }}">
                <p class="hint">Aponte a câmera e peça pelo celular</p>
                <p class="sub">{{ $subText }}</p>
            </div>
        @endforeach
    </div>
</body>
</html>
