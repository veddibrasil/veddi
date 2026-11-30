<?php

namespace App\Services\Kiosk;

use App\Models\Kiosk;
use App\Models\KioskSession;

/** Carrinho e passo do totem no servidor (um cliente por vez): sobrevive a recarga e reinício do app. */
class KioskSessionStore
{
    /** @return array<string, mixed> */
    public function load(Kiosk $kiosk): array
    {
        $session = KioskSession::where('kiosk_id', $kiosk->id)->first();

        if (! $session || $session->expires_at->isPast()) {
            return [];
        }

        return (array) $session->state;
    }

    /** @param  array<string, mixed>  $state */
    public function save(Kiosk $kiosk, array $state): void
    {
        KioskSession::updateOrCreate(
            ['kiosk_id' => $kiosk->id],
            ['state' => $state, 'expires_at' => now()->addSeconds(max(30, (int) $kiosk->idle_reset_seconds) + 120)],
        );
    }

    public function clear(Kiosk $kiosk): void
    {
        KioskSession::where('kiosk_id', $kiosk->id)->delete();
    }
}
