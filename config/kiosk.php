<?php

return [

    // Mensalidade do módulo Totem (por filial, não por aparelho), cobrada na fatura do plano.
    'addon_monthly_price' => (float) env('KIOSK_ADDON_MONTHLY_PRICE', 199.00),

    // Quantos totens cada filial pode ter (sobrescrita por empresa: companies.kiosk_max_units).
    'max_per_branch' => (int) env('KIOSK_MAX_PER_BRANCH', env('KIOSK_MAX_PER_COMPANY', 3)),

    'pairing' => [
        // Alfabeto sem 0/O/1/I/L: o código é digitado à mão no aparelho.
        'alphabet' => 'ABCDEFGHJKMNPQRSTUVWXYZ23456789',
        'length' => 8,
        'ttl_minutes' => 15,
        'max_attempts' => 5,
        'decay_minutes' => 10,
    ],

    // Token do aparelho: 256 bits, só o sha256 vai ao banco.
    'token' => [
        'cookie' => 'veddi_kiosk',
        'ttl_days' => 365,
    ],

    // Totem só funciona no app instalado (PWA): no navegador a tela fica coberta pedindo a instalação e a saída
    // do app exige o PIN do totem. Desligar (KIOSK_REQUIRE_INSTALL=false) volta a aceitar tela cheia no navegador,
    // para aparelho que não instala (ex.: endereço sem HTTPS).
    'require_install' => (bool) env('KIOSK_REQUIRE_INSTALL', true),

    'pin' => [
        'length' => 6,
        'max_attempts' => 5,
        'lock_minutes' => 15,
    ],

    // Pedido do totem que não foi pago é cancelado (estoque volta) depois destes prazos.
    'expiration' => [
        'counter_minutes' => 20,
        'card_minutes' => 10,
        'pix_extra_minutes' => 5,
        'order_view_minutes' => 30,
    ],

    // Heartbeat: sem sinal por este tempo o totem aparece offline no painel.
    'offline_after_minutes' => 3,

    'card' => [
        'max_attempts' => 3,
        // Teto de segurança por pedido, contando também cancelamentos e "terminal ocupado".
        'max_charges' => 10,
    ],

    // Impressão pedida na tela do totem. A senha sai sozinha; recibo e nota só se o cliente tocar.
    'print' => [
        // Vias de cada documento por pedido (a primeira e uma repetição, se o papel saiu mal).
        'max_copies' => 2,
        // Colunas da impressora do aparelho: 48 em bobina de 80 mm, 32 em 58 mm. A maquininha usa connecttef.print_width.
        'device_columns' => (int) env('KIOSK_PRINT_COLUMNS', 48),
    ],

    // Painel de senhas (TV): quanto tempo uma senha continua na tela e quantas cabem por coluna.
    'queue_board' => [
        'preparing_hours' => 3,
        'ready_minutes' => 20,
        'max_per_column' => 24,
        'poll_seconds' => 3,
    ],
];
