<?php

namespace App\Observers;

use App\Models\Branch;
use App\Models\Company;
use App\Services\PublicStore\PublicStoreViewModel;
use Illuminate\Database\Eloquent\Model;

/**
 * Descarta o cache da vitrine pública (PublicStoreViewModel) quando cardápio, filial, bairros atendidos,
 * avaliações ou dados da empresa mudam. Sem isso a página fica até 5 min com preço e horário antigos.
 */
class PublicStoreCacheObserver
{
    public function saved(Model $model): void
    {
        $this->forget($model);
    }

    public function deleted(Model $model): void
    {
        $this->forget($model);
    }

    private function forget(Model $model): void
    {
        $companyId = match (true) {
            $model instanceof Company => (int) $model->getKey(),
            $model->getAttribute('company_id') !== null => (int) $model->getAttribute('company_id'),
            // Bairro atendido só aponta para a filial.
            $model->getAttribute('branch_id') !== null => (int) Branch::withoutGlobalScopes()->whereKey($model->getAttribute('branch_id'))->value('company_id'),
            default => 0,
        };

        if ($companyId > 0) {
            PublicStoreViewModel::forget($companyId);
        }
    }
}
