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

    public ?string $unavailableReason = null;

    public function mount(string $token, PurchaseQuoteService $service): void
    {
        abort_unless(config('stock.quotes_enabled', true), 404);
        $invite = $service->findInviteByToken($token);
        abort_unless($invite, 404);

        $this->token = $token;
        $this->unavailableReason = $this->resolveUnavailableReason($invite);

        if ($this->unavailableReason !== null) {
            return;
        }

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
        $invite = $service->findInviteByToken($this->token);
        abort_unless($invite, 404);

        $this->unavailableReason = $this->resolveUnavailableReason($invite);
        if ($this->unavailableReason !== null) {
            return;
        }

        $this->freight = $this->normalizeDecimal($this->freight);
        foreach ($this->prices as $key => $val) {
            $this->prices[$key] = $this->normalizeDecimal($val);
        }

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
            $raw = $this->normalizeDecimal($this->prices[$item->id] ?? '');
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

        $freightRaw = $this->normalizeDecimal($this->freight);
        $freightCents = is_numeric($freightRaw) && (float) $freightRaw >= 0 ? Money::toCents((float) $freightRaw) : 0;

        $service->submitResponse($invite, $payload, $freightCents, $this->deliveryDays, $this->notes ?: null);
        $this->submitted = true;
        $this->dispatch('quote-submitted');
    }

    private function normalizeDecimal(mixed $value): string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return '';
        }

        if (str_contains($raw, ',')) {
            $raw = str_replace('.', '', $raw);
            $raw = str_replace(',', '.', $raw);
        }

        return $raw;
    }

    private function resolveUnavailableReason(PurchaseQuoteInvite $invite): ?string
    {
        $quote = $invite->quote;
        if (! $quote) {
            return 'not_found';
        }

        if ($quote->status === 'converted') {
            return 'converted';
        }

        if ($quote->status === 'cancelled') {
            return 'cancelled';
        }

        if ($quote->status === 'closed') {
            return 'closed';
        }

        if ($quote->expires_at && $quote->expires_at->isPast()) {
            return 'expired';
        }

        return null;
    }

    public function render(PurchaseQuoteService $service)
    {
        $invite = $service->findInviteByToken($this->token);
        abort_unless($invite instanceof PurchaseQuoteInvite, 404);

        $this->unavailableReason = $this->resolveUnavailableReason($invite);

        return view('livewire.public.purchase-quote-form', [
            'invite' => $invite,
        ])->layout('layouts.table', ['title' => 'Cotação — '.$invite->quote->title]);
    }
}
