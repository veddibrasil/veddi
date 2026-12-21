<?php

namespace App\Services\Supply;

use App\Models\Branch;
use App\Models\CompanyNotification;
use App\Models\PurchaseQuote;
use App\Models\PurchaseQuoteInvite;
use App\Models\PurchaseQuoteItem;
use App\Models\PurchaseQuoteResponse;
use App\Models\StockEntry;
use App\Models\StockItem;
use App\Models\Supplier;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Cotação simples com 2–3 fornecedores (M-Est-2, onda 4).
 * Link público tokenizado por fornecedor (sem login, sem vazamento de outros fornecedores).
 */
class PurchaseQuoteService
{
    /**
     * @param  list<array{stock_item_id: int, quantity: float, unit_name?: string}>  $items
     * @param  list<int>  $supplierIds
     */
    public function createQuote(
        Branch $branch,
        string $title,
        array $items,
        array $supplierIds,
        ?CarbonInterface $expiresAt = null,
        ?int $createdBy = null,
    ): PurchaseQuote {
        if ($items === []) {
            throw ValidationException::withMessages(['items' => 'Inclua ao menos 1 item na cotação.']);
        }

        $supplierIds = array_values(array_unique(array_map('intval', $supplierIds)));
        if ($supplierIds === []) {
            throw ValidationException::withMessages(['suppliers' => 'Selecione ao menos 1 fornecedor.']);
        }

        $validSupplierIds = Supplier::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->whereIn('id', $supplierIds)
            ->pluck('id')
            ->all();

        if (count($validSupplierIds) !== count($supplierIds)) {
            throw ValidationException::withMessages(['suppliers' => 'Fornecedor inválido para esta empresa.']);
        }

        return DB::transaction(function () use ($branch, $title, $items, $validSupplierIds, $expiresAt, $createdBy) {
            $quote = PurchaseQuote::withoutGlobalScopes()->create([
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'title' => mb_substr(trim($title), 0, 140),
                'status' => 'sent',
                'expires_at' => $expiresAt ?? now()->addDays(3),
                'created_by' => $createdBy,
            ]);

            foreach ($items as $item) {
                $stockItem = StockItem::withoutGlobalScopes()
                    ->where('company_id', $branch->company_id)
                    ->findOrFail((int) $item['stock_item_id']);

                PurchaseQuoteItem::withoutGlobalScopes()->create([
                    'company_id' => $branch->company_id,
                    'purchase_quote_id' => $quote->id,
                    'stock_item_id' => $stockItem->id,
                    'quantity' => round(max(0.001, (float) $item['quantity']), 3),
                    'unit_name' => mb_substr((string) ($item['unit_name'] ?? ($stockItem->purchase_unit_name ?: $stockItem->unit)), 0, 30),
                ]);
            }

            foreach ($validSupplierIds as $supplierId) {
                $token = Str::random(40);
                PurchaseQuoteInvite::withoutGlobalScopes()->create([
                    'company_id' => $branch->company_id,
                    'purchase_quote_id' => $quote->id,
                    'supplier_id' => $supplierId,
                    'token_hash' => hash('sha256', $token),
                    'token_encrypted' => $token,
                    'sent_via' => 'link',
                    'sent_at' => now(),
                ]);
            }

            return $quote->load(['items.stockItem', 'invites.supplier']);
        });
    }

    public function findValidInviteByToken(string $token): ?PurchaseQuoteInvite
    {
        if (strlen($token) < 20) {
            return null;
        }

        $invite = PurchaseQuoteInvite::withoutGlobalScopes()
            ->where('token_hash', hash('sha256', $token))
            ->with(['quote.items.stockItem', 'quote.branch', 'quote.company', 'supplier', 'responses'])
            ->first();

        if (! $invite || ! $invite->quote) {
            return null;
        }

        if (in_array($invite->quote->status, ['closed', 'converted'], true)) {
            return null;
        }

        if ($invite->quote->expires_at && $invite->quote->expires_at->isPast()) {
            return null;
        }

        return $invite;
    }

    /**
     * @param  array<int, array{unit_price_cents: int, available?: bool, brand_note?: ?string}>  $responsesByItemId
     */
    public function submitResponse(
        PurchaseQuoteInvite $invite,
        array $responsesByItemId,
        int $freightCents = 0,
        ?int $deliveryDays = null,
        ?string $notes = null,
    ): PurchaseQuoteInvite {
        $firstResponse = $invite->responded_at === null;

        $result = DB::transaction(function () use ($invite, $responsesByItemId, $freightCents, $deliveryDays, $notes) {
            $validItemIds = $invite->quote->items()->pluck('id')->all();

            foreach ($responsesByItemId as $itemId => $data) {
                $itemId = (int) $itemId;
                if (! in_array($itemId, $validItemIds, true)) {
                    continue;
                }

                PurchaseQuoteResponse::withoutGlobalScopes()->updateOrCreate(
                    [
                        'invite_id' => $invite->id,
                        'quote_item_id' => $itemId,
                    ],
                    [
                        'company_id' => $invite->company_id,
                        'unit_price_cents' => max(0, (int) ($data['unit_price_cents'] ?? 0)),
                        'available' => (bool) ($data['available'] ?? true),
                        'brand_note' => isset($data['brand_note']) ? mb_substr(trim((string) $data['brand_note']), 0, 120) : null,
                    ]
                );
            }

            $invite->update([
                'freight_cents' => max(0, $freightCents),
                'delivery_days' => $deliveryDays !== null ? max(0, $deliveryDays) : null,
                'notes' => $notes ? mb_substr(trim($notes), 0, 1000) : null,
                'responded_at' => now(),
            ]);

            return $invite->refresh()->load('responses');
        });

        if ($firstResponse) {
            try {
                CompanyNotification::create([
                    'company_id' => $invite->company_id,
                    'type' => 'stock_quote_response',
                    'is_admin_only' => true,
                    'title' => 'Fornecedor respondeu à cotação',
                    'subtitle' => ($invite->supplier?->name ?? 'Um fornecedor').' enviou preços para "'.$invite->quote->title.'".',
                    'link' => route('admin.stock.quotes'),
                ]);
            } catch (\Throwable) {
                // O aviso nunca derruba o envio da proposta.
            }
        }

        return $result;
    }

    /**
     * Monta matriz comparativa em centavos destacando menor preço por item e menor total geral.
     *
     * @return array{
     *   best_invite_id: ?int,
     *   totals_by_invite: array<int, int>,
     *   coverage_by_invite: array<int, int>,
     *   best_price_by_item: array<int, array{invite_id: int, unit_price_cents: int}>
     * }
     */
    public function compare(PurchaseQuote $quote): array
    {
        $quote->loadMissing(['items', 'invites.responses']);

        $bestByItem = [];
        $totalsByInvite = [];
        $coverageByInvite = [];

        foreach ($quote->invites as $invite) {
            if (! $invite->responded_at) {
                continue;
            }

            $sum = (int) $invite->freight_cents;
            $covered = 0;
            foreach ($quote->items as $item) {
                $resp = $invite->responses->firstWhere('quote_item_id', $item->id);
                if (! $resp || ! $resp->available || $resp->unit_price_cents <= 0) {
                    continue;
                }

                $lineCents = (int) round($resp->unit_price_cents * (float) $item->quantity);
                $sum += $lineCents;
                $covered++;

                if (! isset($bestByItem[$item->id]) || $resp->unit_price_cents < $bestByItem[$item->id]['unit_price_cents']) {
                    $bestByItem[$item->id] = [
                        'invite_id' => $invite->id,
                        'unit_price_cents' => $resp->unit_price_cents,
                    ];
                }
            }

            $totalsByInvite[$invite->id] = $sum;
            $coverageByInvite[$invite->id] = $covered;
        }

        // Quem não cobre todos os itens parece mais barato: o menor total só vale entre os que cobrem mais itens.
        $bestInviteId = null;
        if ($totalsByInvite !== []) {
            $maxCovered = max($coverageByInvite);
            $eligible = array_filter($totalsByInvite, fn ($t, $id) => $coverageByInvite[$id] === $maxCovered, ARRAY_FILTER_USE_BOTH);
            asort($eligible);
            $bestInviteId = array_key_first($eligible);
        }

        return [
            'best_invite_id' => $bestInviteId,
            'totals_by_invite' => $totalsByInvite,
            'coverage_by_invite' => $coverageByInvite,
            'best_price_by_item' => $bestByItem,
        ];
    }

    /**
     * Converte vencedores (por item ou fornecedor único) em rascunhos de StockEntry (1 por fornecedor).
     *
     * @param  array<int, int>  $inviteIdByItemId  [quote_item_id => invite_id]
     * @return list<StockEntry>
     */
    public function convertToDraftEntries(PurchaseQuote $quote, array $inviteIdByItemId = []): array
    {
        $quote->loadMissing(['items.stockItem', 'invites.responses']);

        if ($inviteIdByItemId === []) {
            $comparison = $this->compare($quote);
            foreach ($comparison['best_price_by_item'] as $itemId => $winner) {
                $inviteIdByItemId[$itemId] = $winner['invite_id'];
            }
        }

        if ($inviteIdByItemId === []) {
            throw ValidationException::withMessages(['quote' => 'Nenhuma resposta disponível para converter em entrada de compra.']);
        }

        return DB::transaction(function () use ($quote, $inviteIdByItemId) {
            $invites = $quote->invites->keyBy('id');
            $items = $quote->items->keyBy('id');
            $linesBySupplier = [];

            foreach ($inviteIdByItemId as $itemId => $inviteId) {
                $item = $items->get((int) $itemId);
                $invite = $invites->get((int) $inviteId);
                if (! $item || ! $invite) {
                    continue;
                }

                $response = $invite->responses->firstWhere('quote_item_id', $item->id);
                if (! $response || ! $response->available) {
                    continue;
                }

                $linesBySupplier[$invite->supplier_id][] = [
                    'stock_item_id' => $item->stock_item_id,
                    'purchase_unit_name' => $item->unit_name,
                    'purchase_unit_factor' => (float) ($item->stockItem?->purchase_unit_factor ?: 1.0),
                    'quantity' => (float) $item->quantity,
                    'unit_cost_cents' => (int) $response->unit_price_cents,
                ];
            }

            $created = [];
            foreach ($linesBySupplier as $supplierId => $lines) {
                $totalCents = 0;
                foreach ($lines as $l) {
                    $totalCents += (int) round($l['unit_cost_cents'] * $l['quantity']);
                }

                $entry = StockEntry::withoutGlobalScopes()->create([
                    'company_id' => $quote->company_id,
                    'branch_id' => $quote->branch_id,
                    'supplier_id' => $supplierId,
                    'entry_date' => now()->toDateString(),
                    'total' => Money::toDecimal($totalCents),
                    'status' => 'draft',
                    'source' => 'manual',
                    'notes' => "Gerada pela cotação #{$quote->id} — {$quote->title}",
                ]);

                foreach ($lines as $l) {
                    $entry->lines()->create([
                        'company_id' => $quote->company_id,
                        'stock_item_id' => $l['stock_item_id'],
                        'product_id' => null,
                        'purchase_unit_name' => $l['purchase_unit_name'],
                        'purchase_unit_factor' => $l['purchase_unit_factor'],
                        'quantity' => $l['quantity'],
                        'unit_cost' => Money::toDecimal($l['unit_cost_cents']),
                    ]);
                }

                $created[] = $entry;
            }

            $quote->update([
                'status' => 'converted',
                'selected_supplier_id' => count($created) === 1 ? $created[0]->supplier_id : null,
            ]);

            return $created;
        });
    }
}
