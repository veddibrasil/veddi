<?php

namespace App\Livewire\Admin\Wallet;

use App\Models\CompanyTransaction;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

// Histórico dos pagamentos online. Saldo e saque ficam no portal Vindi (botão "Ver saldo"); o saldo
// local está em BalanceService, usado no dashboard. A lista vem de CompanyTransaction (o que o gateway
// deve à empresa), a fonte única: CompanyWalletEntry é legado e deixa de ser lido (R4, §7.2 do plano).
// Com o módulo Financeiro contratado, /admin/wallet redireciona para Financeiro > Recebíveis.
// A view escuta o canal privado wallet.{companyId} (WalletBalanceUpdated) e chama
// refreshWallet() via Livewire quando o saldo mudar em tempo real.
class CompanyWallet extends Component
{
    use WithPagination;

    #[Locked]
    public int $companyId = 0;

    public function mount()
    {
        $company = app('current.company');
        $user = auth()->user();

        if ($company->hasFinanceModule() && $user?->hasPermission('finance.view', $company)) {
            return $this->redirectRoute('admin.finance.sales-receivables', navigate: true);
        }

        $this->companyId = $company->id;
    }

    // Só força um novo render com o histórico atualizado.
    public function refreshWallet(): void {}

    public function render(): View
    {
        $transactions = CompanyTransaction::query()
            ->whereIn('status', ['pending', 'confirmed', 'released', 'refunded'])
            ->latest('id')
            ->paginate(15);

        return view('livewire.admin.wallet.company-wallet', [
            'transactions' => $transactions,
        ])->layout('layouts.app', ['title' => 'Carteira']);
    }
}
