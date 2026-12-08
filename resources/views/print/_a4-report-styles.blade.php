@php
    $orientation = $orientation ?? 'landscape';
@endphp
<style>
    * { box-sizing: border-box; }
    body, h1, h2, h3, p, div, table, thead, tbody, tr, th, td { margin: 0; padding: 0; }
    @page {
        size: A4 {{ $orientation }};
        margin: 14mm 12mm 16mm 12mm;
    }
    body {
        font-family: 'DejaVu Sans', sans-serif;
        font-size: 10px;
        line-height: 1.35;
        color: #111827;
        background: #fff;
    }

    /* Cabeçalho do relatório */
    .report-header {
        border-bottom: 2px solid #7A00A3;
        padding-bottom: 8px;
        margin-bottom: 14px;
    }
    .report-header-table {
        width: 100%;
        border-collapse: collapse;
    }
    .report-header-table td {
        vertical-align: bottom;
    }
    .report-title {
        font-size: 17px;
        font-weight: bold;
        color: #111827;
        margin-bottom: 2px;
    }
    .report-subtitle {
        font-size: 9.5px;
        color: #4b5563;
    }
    .report-meta {
        text-align: right;
        font-size: 9px;
        color: #4b5563;
        white-space: nowrap;
    }
    .report-filters {
        margin-top: 6px;
        font-size: 8.5px;
        color: #374151;
    }
    .filter-pill {
        display: inline-block;
        background: #f5f0fa;
        border: 1px solid #dca8f5;
        color: #430059;
        padding: 1px 6px;
        border-radius: 3px;
        margin-right: 4px;
    }

    /* Cartões KPI */
    .summary {
        width: 100%;
        border-collapse: collapse;
        table-layout: fixed;
        margin-bottom: 14px;
        page-break-inside: avoid;
    }
    .summary td {
        width: 25%;
        vertical-align: top;
        padding: 0 8px 0 0;
    }
    .summary td:last-child {
        padding-right: 0;
    }
    .summary-card {
        border: 1px solid #d1d5db;
        border-radius: 6px;
        padding: 10px 12px;
        background: #fafafa;
    }
    .card-label {
        font-size: 8px;
        font-weight: bold;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        color: #4b5563;
        margin-bottom: 4px;
    }
    .card-value {
        font-size: 15px;
        font-weight: bold;
        color: #111827;
        white-space: nowrap;
    }
    .card-value.brand  { color: #7A00A3; }
    .card-value.green  { color: #047857; }
    .card-value.blue   { color: #1d4ed8; }
    .card-value.dark   { color: #111827; font-size: 13px; white-space: normal; }

    /* Tabela de dados (somente normal/bold: DomPDF cai para Serif em font-weight 600) */
    table.report-table {
        width: 100%;
        border-collapse: collapse;
        table-layout: fixed;
    }
    table.report-table thead {
        display: table-header-group;
    }
    table.report-table tr {
        page-break-inside: avoid;
    }
    table.report-table thead tr {
        background: #f3f4f6;
        border-top: 1px solid #d1d5db;
        border-bottom: 2px solid #9ca3af;
    }
    table.report-table th {
        padding: 7px 6px;
        text-align: left;
        font-size: 8px;
        font-weight: bold;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        color: #374151;
    }
    table.report-table th.right {
        text-align: right;
    }
    table.report-table td {
        padding: 6px 6px;
        border-bottom: 1px solid #e5e7eb;
        font-size: 9px;
        color: #1f2937;
        vertical-align: middle;
        overflow-wrap: break-word;
        word-wrap: break-word;
    }
    table.report-table tbody tr:nth-child(even) td {
        background: #f9fafb;
    }
    table.report-table td.right {
        text-align: right;
        font-weight: bold;
        white-space: nowrap;
    }
    table.report-table td.mono {
        font-family: 'DejaVu Sans Mono', monospace;
        font-size: 8.5px;
        font-weight: bold;
        color: #111827;
        white-space: nowrap;
    }
    table.report-table td.nowrap {
        white-space: nowrap;
    }
    table.report-table td.empty-state {
        text-align: center;
        padding: 20px;
        color: #6b7280;
    }

    /* Badges de status */
    .badge {
        display: inline-block;
        padding: 2px 6px;
        border-radius: 10px;
        font-size: 8px;
        font-weight: bold;
        white-space: nowrap;
    }
    .badge-green  { background: #d1fae5; color: #065f46; }
    .badge-blue   { background: #dbeafe; color: #1e40af; }
    .badge-red    { background: #fee2e2; color: #991b1b; }
    .badge-yellow { background: #fef3c7; color: #92400e; }
    .badge-gray   { background: #f3f4f6; color: #374151; }

    /* Resumo final e rodapé paginado */
    .report-summary-footer {
        margin-top: 12px;
        padding-top: 8px;
        border-top: 1px solid #d1d5db;
        font-size: 9px;
        color: #374151;
        text-align: right;
        page-break-inside: avoid;
    }
    .page-footer {
        position: fixed;
        bottom: -11mm;
        left: 0;
        right: 0;
        height: 8mm;
        border-top: 1px solid #e5e7eb;
        padding-top: 3px;
        font-size: 8px;
        color: #6b7280;
    }
    .page-footer-table {
        width: 100%;
        border-collapse: collapse;
    }
    .page-number::after {
        content: "Página " counter(page);
    }
</style>
