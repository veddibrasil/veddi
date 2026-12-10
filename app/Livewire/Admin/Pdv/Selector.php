<?php

namespace App\Livewire\Admin\Pdv;

use App\Enums\OrderChannel;
use App\Models\Order;
use App\Support\Modules\ModuleAccess;
use Livewire\Attributes\Computed;
use Livewire\Component;

/** Landing do PDV: escolhe entre venda direta (Terminal) e mesa/comanda (TabTerminal). */
class Selector extends Component
{
    public function mount(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $user = auth()->user();

        abort_unless($company, 403);
        abort_unless($company->pdv_module_enabled, 403, 'Módulo PDV não está habilitado para esta empresa.');

        $canFullyOperate = (bool) $user?->hasPermission('pdv.operate', $company);
        $canWaiterOperate = (bool) $user?->hasPermission('pdv.waiter_operate', $company)
            && $company->waiter_module_enabled;

        $canSell = (bool) $user?->hasPermission('pdv.sell', $company);

        abort_unless($canFullyOperate || $canWaiterOperate || $canSell, 403, 'Módulo Garçom não está habilitado para esta empresa.');

        $lockedBranchId = $user->lockedBranchId($company);
        $module = $canFullyOperate || $canSell ? 'pdv' : 'waiter';

        abort_if(
            $lockedBranchId !== null && ! app(ModuleAccess::class)->has($lockedBranchId, $module),
            403,
            'O módulo PDV não está ativo nesta filial.',
        );

        // Só venda direta (ex.: cozinha): a única opção é o Terminal, então vai direto pra ele.
        if (! $canFullyOperate && ! $canWaiterOperate && $canSell) {
            $this->redirect(route('admin.pdv.checkout'));

            return;
        }

        // Garçom só tem uma opção válida — não faz sentido mostrar o seletor pra ele.
        if (! $canFullyOperate && $canWaiterOperate) {
            $this->redirect(route('admin.pdv.tabs'));
        }
    }

    /**
     * Senhas do totem esperando pagamento no caixa (mesmo recorte de PDV › Comandas, onde o recebimento acontece).
     * Sem item de menu próprio: o aviso mora aqui, no caminho do caixa.
     */
    #[Computed]
    public function kioskWaiting(): int
    {
        $company = app()->bound('current.company') ? app('current.company') : null;

        if (! $company?->canUseKiosk()) {
            return 0;
        }

        $branchId = auth()->user()?->branchIdForCompany($company);

        return Order::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->where('channel', OrderChannel::Totem->value)
            ->where('status', 'awaiting_payment')
            ->where('payment_on_delivery', true)
            ->whereNull('kiosk_released_at')
            ->whereDoesntHave('payments', fn ($q) => $q->where('status', '!=', 'failed'))
            ->count();
    }

    public function render()
    {
        return view('livewire.admin.pdv.selector')
            ->layout('layouts.app.pdv', ['title' => 'PDV']);
    }
}
