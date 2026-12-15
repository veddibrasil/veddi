<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Colunas por largura de bobina (mm)
    |--------------------------------------------------------------------------
    |
    | Caracteres por linha da fonte padrão (ESC/POS "Font A"). A maioria das
    | térmicas de 80 mm usa 48; alguns modelos usam 42 e precisam do ajuste.
    |
    */

    'columns' => [
        58 => (int) env('PRINTING_COLUMNS_58', 32),
        80 => (int) env('PRINTING_COLUMNS_80', 48),
    ],

    /*
    |--------------------------------------------------------------------------
    | Fila de impressão automática (print_jobs)
    |--------------------------------------------------------------------------
    |
    | Cada via automática (venda do PDV, pedido aceito, comanda enviada à
    | produção) vira uma linha na fila. As telas abertas da filial (PDV e
    | fila da cozinha/bar) disputam a via; só uma consegue pegá-la, e só pega
    | quem tem a impressora da estação neste computador.
    |
    | max_age_minutes: via mais velha que isso não sai mais sozinha (um PC que
    | liga no dia seguinte não imprime a comanda de ontem); fica como
    | "não impressa" na tela de impressoras, com botão de imprimir de novo.
    | claim_timeout_seconds: via pega e sem confirmação volta pra fila.
    | max_attempts: falhas seguidas antes de a via ficar como "falhou".
    | poll_seconds: intervalo da consulta das telas (o aviso em tempo real
    | só antecipa; a consulta garante que nada fica parado).
    |
    */

    'queue' => [
        'max_age_minutes' => (int) env('PRINT_QUEUE_MAX_AGE_MINUTES', 30),
        'claim_timeout_seconds' => (int) env('PRINT_QUEUE_CLAIM_TIMEOUT_SECONDS', 120),
        'max_attempts' => (int) env('PRINT_QUEUE_MAX_ATTEMPTS', 3),
        'retry_delay_seconds' => (int) env('PRINT_QUEUE_RETRY_DELAY_SECONDS', 10),
        'poll_seconds' => (int) env('PRINT_QUEUE_POLL_SECONDS', 15),
    ],

];
