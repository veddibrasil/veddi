<?php

/*
 * Veddi IA (N4, onda 3). Desligada por padrão: custo por pergunta e piloto controlado.
 * Sem VEDDI_AI_KEY/MODEL/ENDPOINT a resposta sai só dos números (sem resumo do modelo).
 */
return [
    'enabled' => (bool) env('AI_ENABLED', false),
    'company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('AI_COMPANY_IDS', ''))))),
    'included_questions_per_month' => (int) env('AI_INCLUDED_QUESTIONS', 100),
    // {"empresa": {"usuario": "5544999990000"}}: telefone do dono para o resumo diário por WhatsApp.
    'digest_whatsapp' => json_decode((string) env('AI_DIGEST_WHATSAPP', '{}'), true) ?: [],
    'model' => env('VEDDI_AI_MODEL'),
    'endpoint' => env('VEDDI_AI_ENDPOINT'),
    'key' => env('VEDDI_AI_KEY'),
    'input_micros' => env('VEDDI_AI_INPUT_MICROS', 0),
    'output_micros' => env('VEDDI_AI_OUTPUT_MICROS', 0),
];
