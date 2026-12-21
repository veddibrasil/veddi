<?php

/* Plataforma (Onda 4): saúde/churn (M-Plat-1), trial 14d (M-Plat-2), novidades (M-Plat-3). */
return [
    'health_enabled' => (bool) env('PLATFORM_HEALTH_ENABLED', true),
    'announcements_enabled' => (bool) env('PLATFORM_ANNOUNCEMENTS_ENABLED', true),
];
