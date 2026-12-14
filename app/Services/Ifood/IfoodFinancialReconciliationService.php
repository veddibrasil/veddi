<?php

namespace App\Services\Ifood;

use App\Contracts\IfoodGatewayContract;
use App\Enums\OrderChannel;
use App\Models\Company;
use App\Models\FinancePaymentPosting;
use App\Models\IfoodIntegration;
use App\Models\Order;
use App\Services\Finance\Marketplace\MarketplaceSettlementService;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * Repasse do iFood no razão novo do financeiro (R5, docs/plano-modulo-financeiro.md §7.2): cada settlement vira uma
 * linha de repasse (bruto, comissão = bruto - líquido, líquido) entregue ao MarketplaceSettlementService, que corrige a
 * taxa prevista do recebível `order:{id}:mkt` ou lança o ajuste. Nada é gravado em CompanyWalletEntry (legado) e
 * nada do iFood aparece na carteira Vindi. Empresa sem o módulo contratado não grava nada.
 *
 * Formato de settlement especulativo (Financial API do iFood não confirmada em sandbox ainda) — ver
 * IfoodGatewayService::getSettlements. Ajustar os campos abaixo quando o payload real for confirmado.
 * Cancelamento (`CANCELLATION`) não gera linha: o estorno do recebível vem do cancelamento do pedido
 * (PaymentReceivableService::reversePostings), nunca do repasse.
 */
class IfoodFinancialReconciliationService
{
    public function __construct(
        private readonly IfoodGatewayContract $gateway,
        private readonly ?MarketplaceSettlementService $settlements = null,
    ) {}

    public function reconcile(IfoodIntegration $integration, CarbonInterface $from, CarbonInterface $to): void
    {
        $company = Company::withoutGlobalScopes()->find($integration->company_id);

        if (! $company?->hasFinanceModule()) {
            return;
        }

        $settlements = $this->gateway->getSettlements($integration, $from, $to);
        $rows = [];

        foreach ($settlements as $settlement) {
            try {
                if ($row = $this->row($integration, $settlement)) {
                    $rows[] = $row;
                }
            } catch (\Throwable $e) {
                Log::channel('ifood')->error('iFood: falha ao ler settlement, seguindo para os demais', [
                    'ifood_integration_id' => $integration->id,
                    'settlement_id' => $settlement['id'] ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($rows === []) {
            return;
        }

        $summary = ($this->settlements ?? app(MarketplaceSettlementService::class))
            ->reconcile($company, OrderChannel::Ifood, $rows, 'api');

        Log::channel('ifood')->info('iFood: repasses conciliados no financeiro', [
            'ifood_integration_id' => $integration->id,
            'company_id' => $company->id,
        ] + $summary);
    }

    /** @return array{ref:string, order_ref:string, gross:int, commission:int, net:int}|null */
    private function row(IfoodIntegration $integration, array $settlement): ?array
    {
        $settlementId = $settlement['id'] ?? null;
        $ifoodOrderId = $settlement['orderId'] ?? null;

        if (! $settlementId || ! $ifoodOrderId) {
            Log::channel('ifood')->warning('iFood: settlement sem id ou orderId, ignorado');

            return null;
        }

        if (($settlement['type'] ?? 'ORDER') === 'CANCELLATION') {
            return null;
        }

        $order = Order::withoutGlobalScopes()
            ->where('company_id', $integration->company_id)
            ->where('external_order_id', $ifoodOrderId)
            ->first();

        if (! $order) {
            Log::channel('ifood')->warning('iFood: settlement referencia pedido não encontrado', [
                'settlement_id' => $settlementId,
            ]);

            return null;
        }

        // Bruto = o que foi pago online (recebível do pedido); sem recebível, o total do pedido.
        $posting = FinancePaymentPosting::withoutGlobalScopes()
            ->where('company_id', $integration->company_id)->where('ref', "order:{$order->id}:mkt")->whereNull('reversed_at')->first();
        $gross = Money::toCents($posting?->gross ?? $order->total);
        $net = Money::toCents(abs((float) ($settlement['netAmount'] ?? 0.0)));

        return [
            'ref' => (string) $settlementId,
            'order_ref' => (string) $ifoodOrderId,
            'gross' => $gross,
            'commission' => max(0, $gross - $net),
            'net' => $net,
        ];
    }
}
