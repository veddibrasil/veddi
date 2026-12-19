<?php

namespace App\Livewire\Concerns;

use App\Support\Catalog\PriceContext;

/**
 * Tela que vende: Product::effective_price passa a ler o preço do canal/horário (M-Card-2) da
 * filial atual da tela. O closure é avaliado a cada leitura, então a troca de filial na mesma
 * ação já vale. Desligado para a empresa, nada muda.
 */
trait AppliesChannelPricing
{
    public function bootAppliesChannelPricing(): void
    {
        PriceContext::bind(fn () => [$this->priceChannel(), $this->priceBranchId()]);
    }

    abstract protected function priceChannel(): string;

    protected function priceBranchId(): ?int
    {
        return property_exists($this, 'selectedBranchId') && $this->selectedBranchId ? (int) $this->selectedBranchId : null;
    }
}
