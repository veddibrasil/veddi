<?php

/* Escalas e check-in operacional de equipe (N7, onda 4). */
return [
    'enabled' => (bool) env('TEAM_SCHEDULES_ENABLED', true),
    'company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('TEAM_SCHEDULES_COMPANY_IDS', ''))))),
];
