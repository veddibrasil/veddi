<?php

namespace App\Services\Kiosk;

use App\Enums\OrderChannel;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Order;
use Illuminate\Support\Str;

/**
 * Painel de senhas (TV do salão): quais senhas do totem estão sendo preparadas e quais já estão prontas.
 * O link é um token por filial (`branches.queue_display_token`); o tenant vem do token, nunca da URL.
 * Só expõe a senha: nome, valor, itens e telefone do cliente nunca saem daqui.
 */
class QueueBoard
{
    /** Pedidos pagos e liberados que ainda não ficaram prontos. */
    private const PREPARING = ['paid', 'preparing'];

    public static function newToken(): string
    {
        return Str::random(40);
    }

    public static function url(Branch $branch): ?string
    {
        return $branch->queue_display_token
            ? route('kiosk.board', ['token' => $branch->queue_display_token])
            : null;
    }

    /** Filial do token, só se a empresa ainda pode usar o módulo e a filial está ativa. */
    public function resolve(string $token): ?Branch
    {
        if (! preg_match('/^[A-Za-z0-9]{40}$/', $token)) {
            return null;
        }

        // Fora de request de empresa: sem escopo global, a empresa vem da própria filial.
        $branch = Branch::withoutGlobalScopes()->where('queue_display_token', $token)->where('active', true)->first();
        $company = $branch ? Company::query()->find($branch->company_id) : null;

        if (! $branch || ! $company || ! $company->canUseKiosk() || ! $branch->hasModule('kiosk') || (! $company->isActive() && ! $company->isOverdue())) {
            return null;
        }

        return $branch->setRelation('company', $company);
    }

    /** @return array{preparing: array<int, string>, ready: array<int, string>, preparing_total: int, ready_total: int, updated_at: string} */
    public function snapshot(Branch $branch): array
    {
        $config = config('kiosk.queue_board');
        $max = (int) $config['max_per_column'];

        // company_id explícito: a consulta roda fora do escopo do tenant (TV sem login).
        $base = Order::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->where('channel', OrderChannel::Totem->value)
            ->whereNotNull('kiosk_released_at')
            ->whereNotNull('pickup_code');

        $preparing = (clone $base)
            ->whereIn('status', self::PREPARING)
            ->where('created_at', '>=', now()->subHours((int) $config['preparing_hours']))
            ->orderBy('created_at')
            ->pluck('pickup_code');

        // "Pronto" fica na tela por poucos minutos: o cliente vê, retira, e a lista não enche.
        $ready = (clone $base)
            ->where('status', 'ready')
            ->where('updated_at', '>=', now()->subMinutes((int) $config['ready_minutes']))
            ->orderByDesc('updated_at')
            ->pluck('pickup_code');

        $format = fn ($codes) => $codes->take($max)->map(fn ($code) => PickupCodeGenerator::format((int) $code))->values()->all();

        return [
            'preparing' => $format($preparing),
            'ready' => $format($ready),
            'preparing_total' => $preparing->count(),
            'ready_total' => $ready->count(),
            'updated_at' => now()->toIso8601String(),
        ];
    }
}
