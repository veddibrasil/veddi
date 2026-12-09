<?php

namespace App\Livewire\Admin\Kiosks;

use App\Enums\OrderChannel;
use App\Models\Order;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Fila do caixa: pedidos do totem aguardando pagamento no balcão, com a senha em destaque. O recebimento
 * é feito no próprio pedido (Confirmar pagamento), que libera a cozinha. Filial do usuário quando houver.
 */
class CounterQueue extends Component
{
    /**
     * Quem recebe no balcão: mesma regra do "Confirmar pagamento" do pedido (atualiza pedidos e
     * não é estação). A rota fica no grupo de pedidos, que também deixa cozinha, bar e entrega.
     */
    public function boot(): void
    {
        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;

        abort_unless($user && ($user->isSuperAdmin() || ($company
            && ! in_array($user->roleForCompany($company), ['cozinha', 'bar', 'entrega'], true)
            && $user->hasPermission('orders.update', $company))), 403);
    }

    #[Computed]
    public function orders(): Collection
    {
        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;
        $branchId = $company ? $user?->lockedBranchId($company) : null;

        return Order::query()
            ->where('channel', OrderChannel::Totem->value)
            ->where('status', 'awaiting_payment')
            ->where('payment_on_delivery', true)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->with('branch:id,name')
            ->orderBy('created_at')
            ->limit(100)
            ->get();
    }

    public function render()
    {
        return view('livewire.admin.kiosks.counter-queue')->layout('layouts.app', ['title' => 'Fila do caixa']);
    }
}
