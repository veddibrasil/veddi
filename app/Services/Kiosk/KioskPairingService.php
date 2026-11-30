<?php

namespace App\Services\Kiosk;

use App\Models\Kiosk;
use App\Models\KioskDeviceToken;
use App\Models\KioskPairingCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pareamento do aparelho: o admin gera um código curto (uso único, hash no banco) e o totem
 * troca por um token de 256 bits. Nunca logar código, token nem hash: só ids.
 */
class KioskPairingService
{
    /** @return string o código em claro — aparece uma única vez, para o admin digitar no aparelho. */
    public function issueCode(Kiosk $kiosk, ?User $by = null): string
    {
        $config = config('kiosk.pairing');

        return DB::transaction(function () use ($kiosk, $by, $config) {
            // Um código vivo por totem: gerar outro invalida o anterior.
            KioskPairingCode::where('kiosk_id', $kiosk->id)->whereNull('used_at')->delete();

            $code = $this->randomCode((int) $config['length'], (string) $config['alphabet']);

            KioskPairingCode::create([
                'company_id' => $kiosk->company_id,
                'kiosk_id' => $kiosk->id,
                'code_hash' => self::hash($code),
                'expires_at' => now()->addMinutes((int) $config['ttl_minutes']),
                'created_by' => $by?->id,
            ]);

            Log::channel('orders')->info('Totem: código de pareamento gerado', ['kiosk_id' => $kiosk->id]);

            return $code;
        });
    }

    /**
     * Troca o código pelo token do aparelho. Devolve o token em claro (vai para o cookie) ou null se
     * o código for inválido, vencido ou já usado. Parear de novo revoga o token anterior.
     */
    public function redeem(string $code): ?array
    {
        $code = $this->normalize($code);

        if ($code === '') {
            return null;
        }

        return DB::transaction(function () use ($code) {
            $pairing = KioskPairingCode::where('code_hash', self::hash($code))
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if (! $pairing) {
                return null;
            }

            $kiosk = Kiosk::withoutGlobalScopes()->find($pairing->kiosk_id);

            if (! $kiosk || ! $kiosk->isActive()) {
                return null;
            }

            $pairing->update(['used_at' => now()]);

            KioskDeviceToken::where('kiosk_id', $kiosk->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);

            $plain = bin2hex(random_bytes(32));

            KioskDeviceToken::create([
                'company_id' => $kiosk->company_id,
                'kiosk_id' => $kiosk->id,
                'token_hash' => self::hash($plain),
                'expires_at' => now()->addDays((int) config('kiosk.token.ttl_days', 365)),
            ]);

            Log::channel('orders')->info('Totem: aparelho pareado', ['kiosk_id' => $kiosk->id]);

            return ['token' => $plain, 'kiosk' => $kiosk];
        });
    }

    public function revoke(Kiosk $kiosk): int
    {
        $revoked = KioskDeviceToken::where('kiosk_id', $kiosk->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);

        Log::channel('orders')->info('Totem: aparelho revogado', ['kiosk_id' => $kiosk->id, 'tokens' => $revoked]);

        return $revoked;
    }

    public function findUsableToken(string $plain): ?KioskDeviceToken
    {
        if (! preg_match('/^[0-9a-f]{64}$/', $plain)) {
            return null;
        }

        $token = KioskDeviceToken::where('token_hash', self::hash($plain))->first();

        return $token?->isUsable() ? $token : null;
    }

    public static function hash(string $value): string
    {
        return hash('sha256', $value);
    }

    public function normalize(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }

    private function randomCode(int $length, string $alphabet): string
    {
        $max = strlen($alphabet) - 1;
        $code = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= $alphabet[random_int(0, $max)];
        }

        return $code;
    }
}
