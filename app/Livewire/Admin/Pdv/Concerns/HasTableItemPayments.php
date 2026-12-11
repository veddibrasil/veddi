<?php

namespace App\Livewire\Admin\Pdv\Concerns;

use App\Exceptions\PdvPaymentException;
use App\Services\Pdv\TabItemPaymentService;
use App\Services\Pdv\TableTerminalChargeService;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

trait HasTableItemPayments
{
    public string $tablePaymentMode = 'value';

    public array $tableItemSelections = [];

    public string $tablePayerName = '';

    #[Locked]
    public ?string $tableReceiptToken = null;

    private function resetTableItemReceipt(): void
    {
        $this->tableItemSelections = [];
        $this->tablePayerName = '';
        $this->tableReceiptToken = (string) Str::uuid();
        unset($this->tableItemGroups);
        if ($this->tablePaymentMode === 'items') {
            foreach ($this->tableItemGroups as $group) {
                foreach ($group['items'] as $item) {
                    $this->tableItemSelections[$group['id']][$item['id']] = [
                        'selected' => false, 'quantity' => $item['quantity'], 'people' => 1,
                    ];
                }
            }
        }
    }

    public function updatedTablePaymentMode(): void
    {
        if ($this->pendingTableChargeId) {
            return;
        }
        $this->tablePaymentMode = $this->tablePaymentMode === 'items' ? 'items' : 'value';
        unset($this->cartTotalAfterDiscount);
        $this->resetTableItemReceipt();
        $this->tablePaymentAmount = $this->tablePaymentMode === 'items' ? '0.00'
            : number_format($this->cartTotalAfterDiscount, 2, '.', '');
        $this->resetErrorBag('order');
    }

    #[Computed]
    public function tableItemGroups(): \Illuminate\Support\Collection
    {
        $balances = app(TableTerminalChargeService::class)->itemBalances($this->closingTableOrders, $this->serviceFeeAmount, $this->couvertFeeAmount);

        return $this->closingTableOrders->map(fn ($order) => [
            'id' => $order->id, 'label' => $order->table_label,
            'items' => app(TabItemPaymentService::class)->items($order, $balances[$order->id]),
        ]);
    }

    private function prepareTableItemReceipt(): array
    {
        if (! in_array($this->tablePaymentMode, ['value', 'items'], true)) {
            throw new PdvPaymentException('Escolha receber por produtos ou por valor.');
        }
        if ($this->tablePaymentMode !== 'items') {
            return [];
        }
        $balances = app(TableTerminalChargeService::class)->itemBalances($this->closingTableOrders, $this->serviceFeeAmount, $this->couvertFeeAmount);
        $quotes = app(TabItemPaymentService::class)->quoteTable($this->closingTableOrders, $this->tableItemSelections, $balances);
        $this->tablePaymentAmount = number_format(collect($quotes)->sum(fn ($items) => array_sum(array_column($items, 'amount_cents'))) / 100, 2, '.', '');

        return $this->tableItemSelections;
    }

    public function updatedTableItemSelections(): void
    {
        $this->resetErrorBag('order');
        if ($this->tablePaymentMode !== 'items' || $this->pendingTableChargeId) {
            return;
        }
        try {
            $this->prepareTableItemReceipt();
        } catch (PdvPaymentException $exception) {
            $this->tablePaymentAmount = '0.00';
            $hasSelected = collect($this->tableItemSelections)->contains(fn ($items) => is_array($items)
                && collect($items)->contains(fn ($item) => is_array($item) && ($item['selected'] ?? false)));
            if ($hasSelected) {
                $this->addError('order', $exception->getMessage());
            }
        }
    }
}
