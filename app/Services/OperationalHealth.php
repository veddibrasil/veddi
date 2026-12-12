<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class OperationalHealth
{
    /** @return array<string, string> */
    public function checks(): array
    {
        if (! config('operations.enabled')) {
            return [];
        }

        $components = ['scheduler' => 'operations:scheduler'];
        foreach (config('operations.queues', []) as $queue) {
            $components['worker_'.$queue] = 'operations:worker:'.$queue;
        }

        $checks = [];
        foreach ($components as $component => $key) {
            try {
                $timestamp = Cache::get($key);
                $age = is_numeric($timestamp) ? now()->timestamp - (int) $timestamp : null;
                $checks[$component] = $age !== null && $age >= 0 && $age <= max(60, (int) config('operations.max_age_seconds', 300)) ? 'ok' : 'stale';
                $alertKey = 'operations:alert:'.$component;
                if ($checks[$component] === 'ok') {
                    Cache::forget($alertKey);
                } elseif (Cache::add($alertKey, true, now()->addHour())) {
                    Log::critical('Operational heartbeat is stale', ['component' => $component, 'age_seconds' => $age]);
                }
            } catch (\Throwable $exception) {
                report($exception);
                $checks[$component] = 'fail';
            }
        }

        return $checks;
    }
}
