<?php

namespace App\Livewire\Public;

use App\Models\PurchaseQuoteInvite;
use App\Services\Supply\PurchaseQuoteService;
use App\Support\Money;
use Livewire\Attributes\Locked;
use Livewire\Component;

class PurchaseQuoteForm extends Component
{
    #[Locked]
    public string $token = '';

    public array $prices = [];

    public array $available = [];

    public array $brands = [];

    public string $freight = '0';

    public ?int $deliveryDays = null;

    public string $notes = '';

    public bool $submitted = false;

    public function mount(string $token, PurchaseQuoteService $service): void
    {
        abort_unless(config('stock.quotes_enabled', true), 404);
        $invite = $service->findValidInviteByToken($token);
        abort_unless($invite, 404);

        $this->token = $token;
        $this->freight = number_format($invite->freight_cents / 100, 2, '.', '');
        $this->deliveryDays = $invite->delivery_days;
        $this->notes = (string) ($invite->notes ?? '');

        $responses = $invite->responses->keyBy('quote_item_id');
        foreach ($invite->quote->items as $item) {
            $resp = $responses->get($item->id);
            $this->prices[$item->id] = $resp ? number_format($resp->unit_price_cents / 100, 2, '.', '') : '';
            $this->available[$item->id] = $resp ? (bool) $resp->available : true;
            $this->brands[$item->id] = (string) ($resp?->brand_note ?? '');
        }
    }

    public function submit(PurchaseQuoteService $service): void
    {
        $invite = $service->findValidInviteByToken($this->token);
        abort_unless($invite, 404);

        $this->validate([
            'freight' => ['nullable', 'numeric', 'min:0'],
            'deliveryDays' => ['nullable', 'integer', 'min:0', 'max:90'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'brands.*' => ['nullable', 'string', 'max:120'],
        ], [
            'freight.numeric' => 'Informe o frete só com números (ex.: 25,00).',
            'freight.min' => 'O frete não pode ser negativo.',
            'deliveryDays.integer' => 'Informe o prazo em dias, só números.',
            'deliveryDays.max' => 'O prazo pode ter no máximo 90 dias.',
            'notes.max' => 'As observações aceitam até 1000 caracteres.',
            'brands.*.max' => 'A marca aceita até 120 caracteres.',
        ]);

        $payload = [];
        $missing = false;
        foreach ($invite->quote->items as $item) {
            $isAvailable = (bool) ($this->available[$item->id] ?? true);
            $raw = str_replace(',', '.', trim((string) ($this->prices[$item->id] ?? '')));
            $cents = is_numeric($raw) && (float) $raw >= 0 ? Money::toCents((float) $raw) : 0;

            if ($isAvailable && $cents <= 0) {
                $this->addError("prices.{$item->id}", 'Informe o preço ou desmarque "Tenho este item".');
                $missing = true;
            }

            $payload[$item->id] = [
                'unit_price_cents' => $isAvailable ? $cents : 0,
                'available' => $isAvailable,
                'brand_note' => $this->brands[$item->id] ?? null,
            ];
        }

        if ($missing) {
            return;
        }

        $freightRaw = str_replace(',', '.', (string) $this->freight);
        $freightCents = is_numeric($freightRaw) && (float) $freightRaw >= 0 ? Money::toCents((float) $freightRaw) : 0;

        $service->submitResponse($invite, $payload, $freightCents, $this->deliveryDays, $this->notes ?: null);
        $this->submitted = true;
        $this->dispatch('quote-submitted');
    }

    public function render(PurchaseQuoteService $service)
    {
        $invite = $service->findValidInviteByToken($this->token);
        abort_unless($invite instanceof PurchaseQuoteInvite, 404);

        return view('livewire.public.purchase-quote-form', [
            'invite' => $invite,
        ])->layout('layouts.table', ['title' => 'Cotação — '.$invite->quote->title]);
    }
}
