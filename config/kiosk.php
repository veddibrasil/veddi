<?php

return [

    // Mensalidade do módulo Totem (por empresa, não por aparelho), cobrada na fatura do plano.
    'addon_monthly_price' => (float) env('KIOSK_ADDON_MONTHLY_PRICE', 199.00),

    // Quantos totens uma empresa pode ter (sobrescrita por empresa: companies.kiosk_max_units).
    'max_per_company' => (int) env('KIOSK_MAX_PER_COMPANY', 3),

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
    ],

    // Painel de senhas (TV): quanto tempo uma senha continua na tela e quantas cabem por coluna.
    'queue_board' => [
        'preparing_hours' => 3,
        'ready_minutes' => 20,
        'max_per_column' => 24,
        'poll_seconds' => 3,
    ],
];
