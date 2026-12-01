<?php

namespace App\Http\Controllers\Kiosk;

use App\Http\Controllers\Controller;
use App\Services\Kiosk\KioskConfigPayload;
use Illuminate\Http\Request;

class HeartbeatController extends Controller
{
    public function __invoke(Request $request, KioskConfigPayload $config)
    {
        $kiosk = app('current.kiosk');

        $data = $request->validate([
            'app_version' => ['nullable', 'string', 'max:30'],
            'device_model' => ['nullable', 'string', 'max:60'],
            'printer_ok' => ['nullable', 'boolean'],
            'paper_ok' => ['nullable', 'boolean'],
            'display_mode' => ['nullable', 'in:fullscreen,standalone,browser'],
            'fullscreen' => ['nullable', 'boolean'],
        ]);

        $kiosk->forceFill([
            'last_seen_at' => now(),
            'last_ip' => $request->ip(),
            'app_version' => $data['app_version'] ?? $kiosk->app_version,
            'device_model' => $data['device_model'] ?? $kiosk->device_model,
            'last_printer_ok' => $data['printer_ok'] ?? $kiosk->last_printer_ok,
            'last_paper_ok' => $data['paper_ok'] ?? $kiosk->last_paper_ok,
            'last_display_mode' => $data['display_mode'] ?? $kiosk->last_display_mode,
            'last_fullscreen' => $data['fullscreen'] ?? $kiosk->last_fullscreen,
        ])->save();

        return response()->json($config->for($kiosk));
    }
}
