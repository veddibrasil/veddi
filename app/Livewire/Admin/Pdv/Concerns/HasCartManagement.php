<?php

namespace App\Livewire\Admin\Pdv\Concerns;

use App\Models\Product;
use Livewire\Attributes\Computed;

trait HasCartManagement
{
    /** $quantity vem do atalho "3*nome" + Enter da busca (mesmo limite do lançamento na comanda). */
    public function addProduct(int $productId, int $quantity = 1): void
    {
        if (! $this->selectedBranchId) {
            return;
        }

        $quantity = max(1, min(99, $quantity));

        $this->assertSelectedBranchBelongsToCurrentCompany();

        $product = Product::withoutGlobalScopes()
            ->whereHas('branches', fn ($q) => $q
                ->where('branches.id', $this->selectedBranchId)
                ->where('branch_product.available', true)
                ->whereNull('branch_product.system_paused_at')
            )
            ->where('active', true)
            ->where('available_in_pdv', true)
            ->find($productId);

        if (! $product) {
            return;
        }

        if (! $this->checkStockBeforeAdd($productId, $product->name, $quantity)) {
            return;
        }

        $cartKey = (string) $productId;

        if (isset($this->cart[$cartKey])) {
            $this->cart[$cartKey]['qty'] += $quantity;
        } else {
            $this->cart[$cartKey] = [
                'product_id' => $productId,
                'name' => $product->name,
                'price' => (float) $product->effective_price,
                'image_url' => $product->image_url,
                'qty' => $quantity,
            ];
        }

        $this->cart = $this->cart;
        $this->lastCartKey = $cartKey;

        $this->dispatch('product-added-to-cart', name: $product->name, quantity: $quantity);
    }

    public function addProductWithOptions(int $productId, array $optionSelections, int $quantity = 1): void
    {
        if (! $this->selectedBranchId) {
            return;
        }

        $quantity = max(1, min(99, $quantity));

        $this->assertSelectedBranchBelongsToCurrentCompany();

        $product = Product::withoutGlobalScopes()
            ->with('optionGroups')
            ->whereHas('branches', fn ($q) => $q
                ->where('branches.id', $this->selectedBranchId)
                ->where('branch_product.available', true)
                ->whereNull('branch_product.system_paused_at')
            )
            ->where('active', true)
            ->where('available_in_pdv', true)
            ->find($productId);

        if (! $product) {
            return;
        }

        if (! $this->checkStockBeforeAdd($productId, $product->name, $quantity)) {
            return;
        }

        $allFixed = $product->optionGroups->isNotEmpty()
            && $product->optionGroups->every(fn ($g) => $g->fixed);

        if ($allFixed) {
            $key = (string) $productId;
            if (isset($this->cart[$key])) {
                $this->cart[$key]['qty'] += $quantity;
            } else {
                $this->cart[$key] = [
                    'product_id' => $productId,
                    'name' => $product->name,
                    'price' => (float) $product->effective_price,
                    'image_url' => $product->image_url,
                    'qty' => $quantity,
                    'options' => $optionSelections,
                ];
            }
        } else {
            $index = 1;
            while (isset($this->cart["{$productId}_{$index}"])) {
                $index++;
            }
            $key = "{$productId}_{$index}";
            $this->cart[$key] = [
                'product_id' => $productId,
                'name' => $product->name,
                'price' => (float) $product->effective_price,
                'image_url' => $product->image_url,
                'qty' => $quantity,
                'options' => $optionSelections,
            ];
        }

        $this->cart = $this->cart;
        $this->lastCartKey = $key;

        $this->dispatch('product-added-to-cart', name: $product->name, quantity: $quantity);
    }

    /** +/− do teclado: ajusta a linha que recebeu o último lançamento (ou a última do carrinho). */
    public function adjustLastCartItem(int $delta): void
    {
        if (! in_array($delta, [-1, 1], true) || $this->cart === [] || $this->step !== 'catalog') {
            return;
        }

        $key = $this->lastCartKey !== null && isset($this->cart[$this->lastCartKey])
            ? $this->lastCartKey
            : (string) array_key_last($this->cart);

        $name = $this->cart[$key]['name'];
        $newQty = (int) $this->cart[$key]['qty'] + $delta;

        $this->resetErrorBag('stock');
        $this->updateCartQty($key, $newQty);

        if ($this->getErrorBag()->has('stock')) {
            return;
        }

        $this->dispatch('pdv-toast', message: $newQty <= 0 ? "{$name} removido" : "{$name}: {$newQty}x");
    }

    /** Teto por linha — só barra digitação absurda (ex.: 99999999); o estoque real é conferido logo abaixo e no commit. */
    private const MAX_CART_LINE_QTY = 999;

    // O identificador do toque evita que o Livewire agrupe chamadas idênticas na mesma requisição.
    public function adjustCartQty(string $cartKey, int $delta, int $tap): void
    {
        if ($tap < 1 || ! in_array($delta, [-1, 1], true) || ! isset($this->cart[$cartKey])) {
            return;
        }

        $this->updateCartQty($cartKey, (int) $this->cart[$cartKey]['qty'] + $delta);
    }

    public function updateCartQty(string $cartKey, int $qty): void
    {
        // Chave que não está no carrinho (payload forjado ou linha já removida) criaria uma
        // linha fantasma sem product_id, que derrubava buildOrderCart() na confirmação.
        if (! isset($this->cart[$cartKey])) {
            return;
        }

        if ($qty <= 0) {
            $this->removeItem($cartKey);

            return;
        }

        $qty = min($qty, self::MAX_CART_LINE_QTY);

        $productId = (int) ($this->cart[$cartKey]['product_id'] ?? 0);
        $stocks = $this->productStocks;

        if ($productId && array_key_exists($productId, $stocks)) {
            $otherLines = 0;

            foreach ($this->cart as $key => $item) {
                if ((string) $key !== $cartKey && (int) ($item['product_id'] ?? 0) === $productId) {
                    $otherLines += (int) ($item['qty'] ?? 0);
                }
            }

            $maxForLine = max(0, (int) $stocks[$productId] - $otherLines);

            if ($qty > $maxForLine) {
                $this->addError('stock', "Estoque insuficiente para \"{$this->cart[$cartKey]['name']}\": disponível {$stocks[$productId]}.");
                $qty = $maxForLine;

                if ($qty <= 0) {
                    $this->removeItem($cartKey);

                    return;
                }
            }
        }

        $this->cart[$cartKey]['qty'] = $qty;
        $this->cart = $this->cart;
    }

    public function decrementProductFromCart(int $productId): void
    {
        $cart = $this->cart;
        $directKey = (string) $productId;

        if (isset($cart[$directKey])) {
            $this->updateCartQty($directKey, (int) ($cart[$directKey]['qty'] ?? 0) - 1);

            return;
        }

        $keys = array_keys($cart);
        for ($i = count($keys) - 1; $i >= 0; $i--) {
            $key = (string) $keys[$i];
            $item = $cart[$key] ?? null;
            $itemProductId = (int) ($item['product_id'] ?? (int) explode('_', $key)[0]);

            if ($itemProductId !== $productId) {
                continue;
            }

            $this->updateCartQty($key, (int) ($item['qty'] ?? 0) - 1);

            return;
        }
    }

    public function removeItem(string $cartKey): void
    {
        unset($this->cart[$cartKey]);
        $this->cart = $this->cart;
    }

    public function clearCart(): void
    {
        if (! $this->discardTerminalOrder()) {
            return;
        }

        $this->cart = [];
        $this->lastCartKey = null;
        $this->step = 'catalog';
        $this->showSessionHistory = false;
        $this->resetPaymentState();
    }

    #[Computed]
    public function cartCount(): int
    {
        return array_sum(array_column($this->cart, 'qty'));
    }

    private function buildOrderCart(): array
    {
        $orderCart = [];
        foreach ($this->cart as $cartKey => $item) {
            $orderCart[$cartKey] = [
                'product_id' => $item['product_id'],
                'qty' => $item['qty'],
                'options' => $item['options'] ?? [],
            ];
        }

        return $orderCart;
    }
}
