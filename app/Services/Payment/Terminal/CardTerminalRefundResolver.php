<?php

namespace App\Services\Payment\Terminal;

use App\Contracts\RefundServiceInterface;
use App\Exceptions\CardTerminalEventRejected;
use App\Models\CardTerminalCustomer;
use App\Models\CompanyNotification;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentTerminal;
use App\Services\Fiscal\FiscalRecipient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Aplica estorno.aprovado / estorno.falhou ao PaymentRefund da referência enviada ao ConnectTEF.
 * Idempotente: o RefundService já ignora um estorno concluído.
 */
class CardTerminalRefundResolver
{
    public function __construct(private readonly RefundServiceInterface $refunds) {}

    /**
     * @param  array<string, mixed>  $dados
     *
     * @throws CardTerminalEventRejected
     */
    public function approved(array $dados): void
    {
        $refund = $this->refundFor($dados);

        if ($refund->status === 'succeeded') {
            return;
        }

        $this->refunds->markSucceeded($refund, [
            'external_refund_id' => (string) $dados['referencia'],
            'external_status' => (string) ($dados['status'] ?? 'estornado'),
            'raw' => $dados,
        ]);
    }

    /**
     * @param  array<string, mixed>  $dados
     *
     * @throws CardTerminalEventRejected
     */
    public function failed(array $dados): void
    {
        $refund = $this->refundFor($dados);

        // O operador marcou como devolvido e a máquina diz que falhou: nada é desfeito, mas precisa ser conferido.
        if ($refund->status === 'succeeded' && $refund->external_status === PaymentRefund::CONFIRMED_BY_OPERATOR) {
            $this->notify($refund, 'Maquininha informou falha em estorno marcado como devolvido', 'Confira na maquininha (comprovante de estorno ou histórico de vendas) se o cliente recebeu o valor.');

            return;
        }

        if (in_array($refund->status, ['succeeded', 'failed', 'canceled'], true)) {
            return;
        }

        $message = (string) ($dados['resultadoSmartPOS']['mensagemOperador'] ?? 'Estorno não concluído pela maquininha.');

        $this->refunds->markFailed($refund, 'ESTORNO_FALHOU', mb_substr($message, 0, 500));

        // A máquina pode devolver "falhou" por motivo que não é a recusa (ex.: impressão cancelada):
        // quem decide é o operador, conferindo a maquininha.
        $this->notify($refund, 'Estorno não confirmado pela maquininha', 'Confira na maquininha (comprovante de estorno ou histórico de vendas) antes de tentar de novo: '.$message);
    }

    /**
     * Aviso do terminal de que a solicitação chegou (RECEBIDA_POS). Só informa a tela: não é o resultado
     * e nunca tem efeito financeiro. Referência desconhecida (ex.: cobrança) é ignorada.
     */
    public function received(string $reference, string $document): void
    {
        try {
            $refund = $this->refundFor(['referencia' => $reference, 'documentoCliente' => $document]);
        } catch (CardTerminalEventRejected) {
            return;
        }

        PaymentRefund::withoutGlobalScopes()
            ->whereKey($refund->id)
            ->where('company_id', $refund->company_id)
            ->whereIn('status', ['requested', 'in_progress'])
            ->update(['external_status' => PaymentRefund::TERMINAL_RECEIVED]);
    }

    /**
     * O operador confere a máquina e informa o que houve. "Devolvido" vale a qualquer momento
     * (ex.: estornou direto na máquina); "não devolvido" só depois do prazo, para não liberar um segundo envio com
     * o primeiro ainda na tela. "Não devolvido" vira canceled, para um job atrasado na fila não enviar o estorno depois. Um
     * estorno.aprovado que chegue mais tarde ainda conclui o estorno.
     */
    public function resolveByOperator(PaymentRefund $refund, bool $refunded, int $userId): bool
    {
        return DB::transaction(function () use ($refund, $refunded, $userId) {
            $locked = PaymentRefund::withoutGlobalScopes()
                ->where('company_id', $refund->company_id)
                ->lockForUpdate()
                ->find($refund->id);

            // O webhook pode ter chegado enquanto o operador decidia.
            if (! $locked || ! ($refunded ? $locked->awaitsTerminal() : $locked->terminalReturnOverdue())) {
                return false;
            }

            if ($refunded) {
                $this->refunds->markSucceeded($locked, [
                    'external_status' => PaymentRefund::CONFIRMED_BY_OPERATOR,
                    'raw' => ['confirmed_by' => $userId],
                    'confirmed_by' => $userId,
                ]);
            } else {
                $locked->update([
                    'status' => 'canceled',
                    'failure_code' => 'SEM_RETORNO',
                    'failure_message' => 'Sem retorno da maquininha. O operador conferiu e informou que o valor não foi devolvido.',
                    'processed_at' => now(),
                ]);
            }

            Log::channel('payments')->warning('Estorno sem retorno da maquininha resolvido pelo operador', [
                'refund_id' => $locked->id,
                'order_id' => $locked->order_id,
                'user_id' => $userId,
                'refunded' => $refunded,
            ]);

            return true;
        });
    }

    private function notify(PaymentRefund $refund, string $title, string $subtitle): void
    {
        CompanyNotification::create([
            'company_id' => $refund->company_id,
            'type' => 'refund_failed',
            'title' => $title,
            'subtitle' => Str::limit($subtitle, 250),
            'link' => route('admin.orders.show', $refund->order_id),
        ]);
    }

    /**
     * @param  array<string, mixed>  $dados
     *
     * @throws CardTerminalEventRejected
     */
    private function refundFor(array $dados): PaymentRefund
    {
        $reference = (string) ($dados['referencia'] ?? '');

        $refund = $reference === '' ? null : PaymentRefund::withoutGlobalScopes()
            ->where('gateway', 'connecttef')
            ->where('external_refund_id', $reference)
            ->first();

        if (! $refund) {
            throw new CardTerminalEventRejected('Estorno não encontrado para a referência da maquininha.');
        }

        // O documento é o da maquininha da venda: a empresa pode ter mais de um cliente cadastrado.
        $terminal = PaymentTerminal::withoutGlobalScopes()
            ->where('company_id', $refund->company_id)
            ->find(Payment::query()->whereKey($refund->payment_id)->value('payment_terminal_id'));

        $customer = $terminal ? CardTerminalCustomer::withoutGlobalScopes()
            ->where('company_id', $refund->company_id)
            ->find($terminal->card_terminal_customer_id) : null;

        if (! $customer || $customer->document !== FiscalRecipient::normalizeDocument((string) ($dados['documentoCliente'] ?? ''))) {
            throw new CardTerminalEventRejected('Documento do estorno não confere com a empresa da venda.');
        }

        return $refund;
    }
}
