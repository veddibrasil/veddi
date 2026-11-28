<?php

return [
    // Módulo Maquininha Integrada: base inclui 1 maquininha; cada licença extra soma o valor abaixo.
    // Valores sugeridos (plano, seção 4.2) — pendentes de cotação do ConnectTEF (decisão P1).
    'addon_monthly_price' => (float) env('CARD_TERMINAL_ADDON_PRICE', 59.90),
    'extra_terminal_price' => (float) env('CARD_TERMINAL_EXTRA_PRICE', 29.90),
    'included_terminals' => (int) env('CARD_TERMINAL_INCLUDED', 1),
    // Teto de licenças contratadas por empresa (evita erro de digitação virar cobrança absurda).
    'max_licenses' => (int) env('CARD_TERMINAL_MAX_LICENSES', 20),
];
