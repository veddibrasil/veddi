<?php

namespace App\Livewire\Chat\Concerns;

use App\Models\Company;
use App\Services\Chat\CartUpsellService;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;

/**
 * "Complete seu pedido" na revisão do carrinho (M-Chat-1). As sugestões vêm do servidor
 * (CartUpsellService) e o "+ Adicionar" passa pelo mesmo addToCart do cardápio: disponibilidade,
 * estoque e preço são conferidos de novo, e o pedido reprecifica tudo no OrderService.
 */
trait HasCartUpsell
{
    #[Computed]
    public function upsellSuggestions(): Collection
    {
        if ($this->step !== 'CART_REVIEW' || ! $this->selectedBranchId || ! $this->companyId || $this->cart === []) {
            return collect();
        }

        $company = Company::find($this->companyId);

        if (! CartUpsellService::enabledFor($company)) {
            return collect();
        }

        $service = app(CartUpsellService::class);
        $suggestions = $service->suggest((int) $this->companyId, (int) $this->selectedBranchId, $this->cartProductIds());

        if ($suggestions->isNotEmpty()) {
            rescue(fn () => $service->recordShown((int) $this->companyId, (int) $this->selectedBranchId, $this->upsellSessionHash(), $suggestions->pluck('id')->all()), report: false);
        }

        return $suggestions;
    }

    public function addUpsellProduct(int $productId): void
    {
        if ($this->step !== 'CART_REVIEW') {
            return;
        }

        // Só o que está sendo sugerido agora: o botão não vira atalho para qualquer produto.
        if (! $this->upsellSuggestions()->contains('id', $productId)) {
            return;
        }

        $before = $this->cart;
        $this->addToCart($productId);

        $key = (string) $productId;

        if ($this->cartError !== null || ! isset($this->cart[$key]) || isset($before[$key])) {
            return;
        }

        $cart = $this->cart;
        $cart[$key]['via_upsell'] = true;
        $this->cart = $cart;

        rescue(fn () => app(CartUpsellService::class)->recordAccepted((int) $this->companyId, (int) $this->selectedBranchId, $this->upsellSessionHash(), $productId), report: false);
    }

    /** @return list<int> */
    private function cartProductIds(): array
    {
        return collect($this->cart)
            ->map(fn ($item, $key) => (int) ($item['product_id'] ?? explode('_', (string) $key)[0]))
            ->values()
            ->all();
    }

    private function upsellSessionHash(): string
    {
        $funnelHash = property_exists($this, 'funnelHash') ? $this->funnelHash : null;

        return is_string($funnelHash) && $funnelHash !== ''
            ? hash('sha256', 'upsell|'.$funnelHash)
            : hash('sha256', 'upsell|'.session()->getId().'|'.$this->companyId);
    }
}
