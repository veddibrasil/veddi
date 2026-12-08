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

];
