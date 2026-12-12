<?php

return [
    // Enable after the first scheduler tick and configure an external uptime check for /health.
    'enabled' => (bool) env('OPERATIONS_MONITOR_ENABLED', false),
    'max_age_seconds' => (int) env('OPERATIONS_MAX_AGE_SECONDS', 300),
    'queues' => ['critical', 'default', 'low', 'whatsapp', 'marketing'],
];
