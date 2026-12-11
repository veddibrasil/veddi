<?php

namespace App\Observers;

use App\Models\Branch;
use App\Models\BranchPause;
use App\Models\Coupon;
use App\Models\DeliverySetting;
use App\Services\ExternalApi\WebhookDispatcher;
use Illuminate\Database\Eloquent\Model;

/**
 * Mudanças de loja que o sistema externo precisa saber (cupom, pausa, horário, entrega, formas
 * de pagamento). Agrupadas pelo WebhookDispatcher numa janela; o cardápio vem de MenuCache.
 * Pausa agendada que começa/termina sozinha não gera evento: o parceiro confere /status.
 */
class StoreApiWebhookObserver
{
    /** Colunas da filial que mudam o que o bot oferece. */
    private const BRANCH_FIELDS = [
        'name', 'phone', 'active', 'opens_at', 'closes_at', 'available_days', 'business_hours',
        'scheduling_slots', 'payment_methods', 'offers_delivery', 'requires_delivery_config',
    ];

    public function created(Model $model): void
    {
        $this->changed($model, 'created');
    }

    public function updated(Model $model): void
    {
        $this->changed($model, 'updated');
    }

    public function deleted(Model $model): void
    {
        $this->changed($model, 'deleted');
    }

    private function changed(Model $model, string $action): void
    {
        if (! config('external_api.enabled')) {
            return;
        }

        $dispatcher = app(WebhookDispatcher::class);

        match (true) {
            $model instanceof Coupon => $dispatcher->couponChanged((int) $model->company_id, (string) $model->code),
            $model instanceof BranchPause => $dispatcher->branchChanged((int) $model->company_id, (int) $model->branch_id, $this->pauseEvent($model, $action)),
            $model instanceof DeliverySetting => $dispatcher->branchChanged((int) $model->company_id, (int) $model->branch_id),
            $model instanceof Branch => $action === 'updated' && ! $model->wasChanged(self::BRANCH_FIELDS)
                ? null
                : $dispatcher->branchChanged((int) $model->company_id, (int) $model->id),
            default => null,
        };
    }

    private function pauseEvent(BranchPause $pause, string $action): string
    {
        $coversNow = $pause->starts_at && $pause->ends_at && $pause->coversAt(now(config('app.timezone')));

        return match (true) {
            $action === 'created' && $coversNow => 'branch.paused',
            $action === 'deleted' && $coversNow => 'branch.resumed',
            $action === 'updated' && $pause->wasChanged('ends_at') && ! $coversNow => 'branch.resumed',
            default => 'branch.updated',
        };
    }
}
