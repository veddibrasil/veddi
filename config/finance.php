<?php

return [
    /*
     * Liga o módulo financeiro para a plataforma. Mesmo ligado, cada empresa precisa contratar
     * em Assinatura. FINANCE_COMPANY_IDS limita a quais empresas o menu aparece (vazio = todas).
     */
    'enabled' => (bool) env('FINANCE_ENABLED', false),

    'company_ids' => array_filter(
        array_map('intval', explode(',', (string) env('FINANCE_COMPANY_IDS', '')))
    ),

    // Preço por filial, como os outros módulos (docs/plano-modulo-financeiro.md §15, opção 2).
    'addon_monthly_price' => (float) env('FINANCE_ADDON_MONTHLY_PRICE', 49.00),

    // Enquanto true, WalletService continua gravando CompanyWalletEntry (legado, §7.2 R2).
    'legacy_wallet_entries' => (bool) env('FINANCE_LEGACY_WALLET_ENTRIES', true),

    // Texto do extrato que identifica o saque da subconta Vindi/Yapay (R4: sugere transferência Vindi → banco).
    'vindi_statement_keywords' => array_filter(array_map('trim', explode(',', (string) env('FINANCE_VINDI_STATEMENT_KEYWORDS', 'vindi,yapay')))),

    // Texto do extrato que identifica guia de imposto (casa com o DAS/imposto provisionado pela estimativa, F5).
    // Palavra inteira, sem acento e sem diferenciar maiúscula.
    'tax_statement_keywords' => array_filter(array_map('trim', explode(',', (string) env('FINANCE_TAX_STATEMENT_KEYWORDS', 'das,simples nacional,pgdas,darf,receita federal,rfb,das mei,dae,gnre,sefaz')))),

    // Quantos dias à frente a recorrência gera títulos abertos.
    'recurrence_horizon_days' => (int) env('FINANCE_RECURRENCE_HORIZON_DAYS', 60),

    // Prazos padrão da maquininha sem regra cadastrada (§6.3) [A CONFIRMAR].
    'default_acquirer_days' => [
        'debit' => 1,
        'credit' => 30,
        'voucher' => 30,
        'pix' => 0,
    ],

    // Ciclo padrão do repasse de marketplace sem configuração (dias após a venda).
    'default_marketplace_days' => 7,

    // Tamanho máximo do OFX/CSV (KB).
    'statement_max_kb' => 5120,

    // Janela do casamento automático (§8.3).
    'match_days_1to1' => 3,
    'match_days_1toN' => 2,
    'match_max_items' => 40,

    // Diferença entre DAS estimado e pago que dispara aviso (§10.7), em %.
    'tax_paid_diff_warning' => 5,

    // Open Finance (M-Fin-2, onda 4): ligado por padrão.
    'open_finance_enabled' => (bool) env('FINANCE_OPEN_FINANCE_ENABLED', false),
    'open_finance_company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('FINANCE_OPEN_FINANCE_COMPANY_IDS', ''))))),
    'open_finance_provider' => (string) env('OPEN_FINANCE_PROVIDER', 'pluggy'),
    'open_finance_webhook_secret' => (string) env('OPEN_FINANCE_WEBHOOK_SECRET', ''),
    'open_finance_base_url' => (string) env('OPEN_FINANCE_BASE_URL', ''),
    'open_finance_client_id' => (string) env('OPEN_FINANCE_CLIENT_ID', ''),
    'open_finance_client_secret' => (string) env('OPEN_FINANCE_CLIENT_SECRET', ''),
];
