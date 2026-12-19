<?php

namespace App\Services\Fiscal;

use App\Models\Order;
use App\Support\Fiscal\FiscalRejectionClassifier;

/**
 * Agrupa rejeições e falhas fiscais recentes por causa raiz para correção em 1 clique.
 */
class FiscalRejectionSummaryService
{
    /**
     * @return array<int, array{
     *     key: string,
     *     category: string,
     *     sefaz_code: ?string,
     *     title: string,
     *     sample_error: string,
     *     orders_count: int,
     *     order_ids: array<int, int>,
     *     note_ids: array<int, int>,
     *     product_ids: array<int, int>,
     *     products_count: int,
     *     action_type: string,
     *     action_label: string,
     *     action_url: ?string
     * }>
     */
    public function summarize(int $companyId, ?int $branchId = null, int $days = 30, ?string $returnTo = null): array
    {
        $since = now()->subDays($days)->startOfDay();

        $orders = Order::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->excludingStaffConsumption()
            ->whereIn('status', Order::FISCAL_ISSUABLE_STATUSES)
            ->where('created_at', '>=', $since)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->where(function ($q) {
                $q->whereHas('latestFiscalNote', fn ($n) => $n->whereIn('status', ['rejected', 'error']))
                    ->orWhere(fn ($no) => $no->whereDoesntHave('latestFiscalNote')->whereNotNull('fiscal_error'));
            })
            ->with(['latestFiscalNote', 'items:id,order_id,product_id'])
            ->latest('id')
            ->limit(300)
            ->get(['id', 'company_id', 'branch_id', 'fiscal_error']);

        $groups = [];

        foreach ($orders as $order) {
            $note = $order->latestFiscalNote;
            $message = $note?->error_message ?? $order->fiscal_error;
            $classified = FiscalRejectionClassifier::classify($message, $note?->raw_response);
            $key = $classified['key'];

            $groups[$key] ??= [
                'key' => $key,
                'category' => $classified['category'],
                'sefaz_code' => $classified['sefaz_code'],
                'title' => $classified['title'],
                'sample_error' => trim((string) $message),
                'order_ids' => [],
                'note_ids' => [],
                'product_ids' => [],
                'action_type' => $classified['action_type'],
                'action_label' => $classified['action_label'],
            ];

            $groups[$key]['order_ids'][] = $order->id;
            if ($note?->id) {
                $groups[$key]['note_ids'][] = $note->id;
            }
            foreach ($order->items as $item) {
                if ($item->product_id) {
                    $groups[$key]['product_ids'][] = (int) $item->product_id;
                }
            }
        }

        $returnPath = $returnTo ?: '/admin/fiscal/controle?situationFilter=failed';

        $result = [];
        foreach ($groups as $group) {
            $orderIds = array_values(array_unique($group['order_ids']));
            $noteIds = array_values(array_unique($group['note_ids']));
            $productIds = array_values(array_unique($group['product_ids']));

            $actionUrl = match ($group['action_type']) {
                'products_template' => $productIds !== []
                    ? route('admin.fiscal.templates', array_filter([
                        'produtos' => implode(',', array_slice($productIds, 0, FiscalTemplateService::MAX_PRODUCTS)),
                        'destino' => $branchId ? (string) $branchId : null,
                        'voltar' => $returnPath,
                    ]))
                    : route('admin.fiscal.templates'),
                'fiscal_config' => route('admin.fiscal.config'),
                default => null,
            };

            $actionLabel = $group['action_type'] === 'products_template' && $productIds !== []
                ? 'Abrir os '.count($productIds).' produto(s)'
                : $group['action_label'];

            $result[] = [
                'key' => $group['key'],
                'category' => $group['category'],
                'sefaz_code' => $group['sefaz_code'],
                'title' => $group['title'],
                'sample_error' => $group['sample_error'],
                'orders_count' => count($orderIds),
                'order_ids' => $orderIds,
                'note_ids' => $noteIds,
                'product_ids' => $productIds,
                'products_count' => count($productIds),
                'action_type' => $group['action_type'],
                'action_label' => $actionLabel,
                'action_url' => $actionUrl,
            ];
        }

        usort($result, fn ($a, $b) => $b['orders_count'] <=> $a['orders_count']);

        return $result;
    }
}
