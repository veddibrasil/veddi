<?php

/**
 * Plan definitions.
 *
 * Each key is a Plan enum value (App\Enums\Plan).
 * To add a new plan:
 *   1. Add a new case to App\Enums\Plan.
 *   2. Add its entry here with the required keys.
 *   3. No migration needed — plan columns are VARCHAR.
 */
return [

    // Dias de teste grátis (sem cartão) no cadastro. Chave de topo: não é um plano.
    'trial_days' => (int) env('PLAN_TRIAL_DAYS', 7),

    // Carência em dias após informar o cartão na ativação para a 1ª cobrança (taxa + 1º mês).
    // 0 = cobra na hora da ativação; > 0 = valida o cartão agora e cobra no D+N (cancela sem custo antes).
    'activation_billing_delay_days' => (int) env('PLAN_ACTIVATION_BILLING_DELAY_DAYS', 7),

    // Teste grátis por módulo na filial (M-Plat-2, onda 4; decisão D5: expira sem cobrar).
    'module_trial_enabled' => (bool) env('MODULE_TRIAL_ENABLED', true),
    'module_trial_days' => (int) env('MODULE_TRIAL_DAYS', 14),
    'module_trial_auto_convert' => (bool) env('MODULE_TRIAL_AUTO_CONVERT', false),

    // Único plano à venda: 1 filial na mensalidade, cada filial ativa a mais soma extra_branch_price.
    'veddi' => [
        'monthly_price' => (float) env('PLAN_VEDDI_PRICE', 99.00),
        'fee_percentage' => 0.00,
        'setup_fee' => (float) env('PLAN_SETUP_FEE', 99.00),
        'has_monthly_subscription' => true,
        // null = sem limite de filiais.
        'max_branches' => null,
        'included_branches' => 1,
        'extra_branch_price' => (float) env('PLAN_EXTRA_BRANCH_PRICE', 79.00),
        'asaas_description' => 'Assinatura Plano VEDDI',
    ],

    // Fora de venda (Plan::isLegacy): preço mantido para quem já assinava.
    'essencial' => [
        'monthly_price' => (float) env('PLAN_ESSENCIAL_PRICE', 59.00),
        'fee_percentage' => 0.00,
        'setup_fee' => (float) env('PLAN_SETUP_FEE', 99.00),
        'has_monthly_subscription' => true,
        'max_branches' => 1,
        'included_branches' => 1,
        'asaas_description' => 'Assinatura Plano VEDDI ESSENCIAL',
    ],

    'pro' => [
        'monthly_price' => (float) env('PLAN_PRO_PRICE', 119.00),
        'fee_percentage' => 0.00,
        'setup_fee' => (float) env('PLAN_SETUP_FEE', 99.00),
        'has_monthly_subscription' => true,
        'max_branches' => 3,
        'included_branches' => 3,
        'asaas_description' => 'Assinatura Plano VEDDI PRO',
    ],

];
