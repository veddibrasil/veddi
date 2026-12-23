<?php

/*
 * Documentos legais da Veddi. O texto completo mora no site institucional
 * (repositório veddi-landing); o app aponta para a mesma versão e registra qual versão
 * cada empresa aceitou. Ao publicar uma nova versão no site, suba o `version` aqui no
 * mesmo deploy (ou via env), para que os aceites novos registrem a versão certa.
 *
 * kind:
 *   contract  aceite contratual (checkbox obrigatório)
 *   notice    ciência (o titular é informado; não é condição do contrato)
 */
$site = rtrim((string) env('LEGAL_SITE_URL', 'https://veddi.com.br'), '/');

return [
    'documents' => [
        'terms' => [
            'title' => 'Termos de Uso',
            'kind' => 'contract',
            'version' => env('LEGAL_TERMS_VERSION', '2026-12-23'),
            'url' => $site.'/termos-de-uso.html',
        ],
        'cancellation' => [
            'title' => 'Política de Cancelamento e Reembolso',
            'kind' => 'contract',
            'version' => env('LEGAL_CANCELLATION_VERSION', '2026-12-23'),
            'url' => $site.'/politica-cancelamento.html',
        ],
        'delivery' => [
            'title' => 'Ativação do sistema e entregas de pedidos',
            'kind' => 'contract',
            'version' => env('LEGAL_DELIVERY_VERSION', '2026-12-23'),
            'url' => $site.'/politica-entrega.html',
        ],
        'privacy' => [
            'title' => 'Política de Privacidade',
            'kind' => 'notice',
            'version' => env('LEGAL_PRIVACY_VERSION', '2026-12-23'),
            'url' => $site.'/politica-privacidade.html',
        ],
    ],

    // Identificador do conjunto, gravado em companies.terms_version (coluna de 20 caracteres).
    'bundle_version' => env('LEGAL_BUNDLE_VERSION', '2026-12-23'),
];
