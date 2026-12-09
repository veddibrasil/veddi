<?php

namespace App\Livewire\Admin\Pdv\Concerns;

use App\DTOs\CardPaymentDetails;
use App\Support\MoneyInput;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Estado e validação do split de pagamento — dividir o valor do pedido/comanda em
 * várias partes, cada uma com método e valor próprios, somando o total. Usado tanto
 * por Terminal (venda direta) quanto TabTerminal (fechamento de comanda) via
 * HasPaymentFlow/HasOpenTabs, que chamam PaymentOrchestrator::processSplit().
 */
trait HasSplitPayment
{
    use HasPaymentAvailability;

    public bool $isSplitPayment = false;

    /**
     * `key` identifica a parte (a posição muda ao remover); `auto` = o valor se ajusta sozinho até o operador
     * digitar nela; `channel` só vale para cartão e `pix_channel` só para Pix; `paid` é a marcação "recebido"
     * da comanda. Parte aprovada na maquininha é decidida pelo banco, nunca por aqui.
     *
     * @var array<int, array{key: string, auto: bool, method: string, channel: string, pix_channel: string, amount: string, cash_received: string, paid: bool, card: array<string, mixed>}>
     */
    public array $splitPayments = [];

    /** Total (em centavos) usado no último rateio: mudou (desconto, entrega, itens), as partes automáticas se ajustam. */
    #[Locked]
    public ?int $splitBalancedCents = null;

    public function renderingHasSplitPayment(): void
    {
        if (! $this->isSplitPayment) {
            return;
        }

        unset($this->cartTotalAfterDiscount);

        if ($this->splitBalancedCents !== (int) round($this->cartTotalAfterDiscount * 100)) {
            $this->balanceAutoSplitParts();
        }
    }

    /** Livewire chama automaticamente ao mudar $isSplitPayment (bound via wire:model.live no switch). */
    public function updatedIsSplitPayment(): void
    {
        if ($this->hasApprovedSplitParts()) {
            $this->isSplitPayment = true;

            return;
        }

        $methods = array_values(array_diff($this->availablePaymentMethods, ['staff']));
        $first = in_array('cash', $methods, true) ? 'cash' : ($methods[0] ?? '');
        $second = in_array('credit_card', $methods, true) ? 'credit_card' : (array_values(array_diff($methods, ['cash']))[0] ?? '');
        $this->splitPayments = $this->isSplitPayment
            ? [$this->newSplitPart($first), $this->newSplitPart($second)]
            : [];
        $this->balanceAutoSplitParts();
    }

    /** Valor digitado pelo operador vira fixo; as partes automáticas absorvem a diferença. */
    public function updatedSplitPayments(mixed $value, ?string $key = null): void
    {
        [$index, $field] = array_pad(explode('.', (string) $key), 2, null);

        if ($field === 'amount' && isset($this->splitPayments[$index])) {
            $this->splitPayments[$index]['auto'] = false;

            // Com duas partes não há dúvida sobre quem absorve a diferença: é a outra, mesmo já digitada.
            if (count($this->splitPayments) === 2) {
                $other = (int) $index === 0 ? 1 : 0;

                if (! $this->splitPartIsSettled($this->splitPayments[$other])) {
                    $this->splitPayments[$other]['auto'] = true;
                }
            }

            $this->balanceAutoSplitParts();
        }
    }

    /**
     * Valor que não muda mais sozinho: aprovado na maquininha ou marcado como "Recebido" na comanda.
     *
     * @param  array<string, mixed>  $part
     */
    private function splitPartIsSettled(array $part): bool
    {
        return ($part['paid'] ?? false) || $this->splitPartIsApproved($part);
    }

    /** Reparte entre as partes automáticas o que as fixas não cobrem (os centavos vão nas primeiras). */
    private function balanceAutoSplitParts(): void
    {
        if (! $this->isSplitPayment) {
            return;
        }

        $total = (int) round($this->cartTotalAfterDiscount * 100);
        $this->splitBalancedCents = $total;
        $auto = [];
        $fixed = 0;

        foreach ($this->splitPayments as $index => $part) {
            if (($part['auto'] ?? false) && ! $this->splitPartIsSettled($part)) {
                $auto[] = $index;
            } else {
                $fixed += (int) round(MoneyInput::toFloat($part['amount']) * 100);
            }
        }

        if ($auto === []) {
            return;
        }

        $cents = max(0, $total - $fixed);

        foreach ($auto as $position => $index) {
            $share = intdiv($cents, count($auto)) + ($position < $cents % count($auto) ? 1 : 0);
            $this->splitPayments[$index]['amount'] = $share > 0 ? number_format($share / 100, 2, '.', '') : '';
        }

        $this->forgetSplitTotals();
    }

    /** @return array{key: string, auto: bool, method: string, channel: string, pix_channel: string, amount: string, cash_received: string, paid: bool, card: array<string, mixed>} */
    private function newSplitPart(string $method, string $amount = '', string $cashReceived = ''): array
    {
        return [
            'key' => Str::random(8),
            'auto' => $amount === '',
            'method' => $method,
            'channel' => 'integrated',
            'pix_channel' => 'integrated',
            'amount' => $amount,
            'cash_received' => $cashReceived,
            'paid' => false,
            'card' => CardPaymentDetails::defaultInput(),
        ];
    }

    /** Divide o total em N partes iguais (centavos que sobram vão nas primeiras). */
    public function splitEqually(int $people): void
    {
        if (! $this->isSplitPayment || $people < 2 || $people > 10 || $this->hasApprovedSplitParts()) {
            return;
        }

        $methods = array_values(array_diff($this->availablePaymentMethods, ['staff']));
        $nonCash = in_array('credit_card', $methods, true) ? 'credit_card' : (array_values(array_diff($methods, ['cash']))[0] ?? 'cash');
        $this->splitPayments = array_map(function (int $index) use ($nonCash) {
            $part = $this->splitPayments[$index] ?? $this->newSplitPart($nonCash);

            return ['auto' => true, 'cash_received' => '', 'paid' => false] + $part;
        }, range(0, $people - 1));

        $this->balanceAutoSplitParts();
    }

    /** Joga nesta parte a diferença para o total: soma o que falta ou tira o que passou. */
    public function fillSplitRemaining(int $index): void
    {
        if (! isset($this->splitPayments[$index]) || $this->splitPartIsApproved($this->splitPayments[$index])) {
            return;
        }

        $this->forgetSplitTotals();
        $others = $this->splitPaymentsTotal - round(MoneyInput::toFloat($this->splitPayments[$index]['amount']), 2);
        $remaining = round($this->cartTotalAfterDiscount - $others, 2);

        if ($remaining > 0) {
            $this->splitPayments[$index]['auto'] = false;
            $this->splitPayments[$index]['amount'] = number_format($remaining, 2, '.', '');
        }

        $this->forgetSplitTotals();
    }

    private function forgetSplitTotals(): void
    {
        unset($this->splitPaymentsTotal, $this->splitPaymentsRemaining, $this->splitPaymentsPaidAmount, $this->splitPaymentsRemainingToCollect);
    }

    /** Livewire chama automaticamente ao marcar/desmarcar isenção de taxa — redistribui o
     * valor removido (ou devolvido) proporcionalmente entre as partes já preenchidas do split,
     * em vez de deixar a soma desatualizada esperando ajuste manual. */
    public function updatedServiceFeeWaived(): void
    {
        $this->rescaleSplitPaymentsToTotal();
    }

    /** Idem updatedServiceFeeWaived(), pro couvert. */
    public function updatedCouvertFeeWaived(): void
    {
        $this->rescaleSplitPaymentsToTotal();
    }

    private function rescaleSplitPaymentsToTotal(): void
    {
        // Com parte já aprovada na maquininha o total não muda mais (a venda é recusada se mudar).
        if (! $this->isSplitPayment || $this->splitPayments === [] || $this->hasApprovedSplitParts()) {
            return;
        }

        unset($this->splitPaymentsTotal);
        $currentSum = $this->splitPaymentsTotal;

        if ($currentSum <= 0.0) {
            return;
        }

        $targetTotal = $this->cartTotalAfterDiscount;
        $this->splitBalancedCents = (int) round($targetTotal * 100);
        $ratio = $targetTotal / $currentSum;

        $this->splitPayments = array_map(function ($part) use ($ratio) {
            $part['amount'] = number_format(round((MoneyInput::toFloat($part['amount'])) * $ratio, 2), 2, '.', '');

            if ($part['method'] === 'cash' && filled($part['cash_received'] ?? null)) {
                $part['cash_received'] = number_format(round(MoneyInput::toFloat($part['cash_received']) * $ratio, 2), 2, '.', '');
            }

            return $part;
        }, $this->splitPayments);

        // Corrige resíduo de arredondamento (centavos) na última parte, pra soma bater exatamente.
        unset($this->splitPaymentsTotal);
        $diff = round($targetTotal - $this->splitPaymentsTotal, 2);

        if (abs($diff) > 0.0) {
            $lastIndex = array_key_last($this->splitPayments);
            $lastAmount = MoneyInput::toFloat($this->splitPayments[$lastIndex]['amount']);
            $this->splitPayments[$lastIndex]['amount'] = number_format($lastAmount + $diff, 2, '.', '');

            if ($this->splitPayments[$lastIndex]['method'] === 'cash' && filled($this->splitPayments[$lastIndex]['cash_received'] ?? null)) {
                $lastReceived = MoneyInput::toFloat($this->splitPayments[$lastIndex]['cash_received']);
                $this->splitPayments[$lastIndex]['cash_received'] = number_format($lastReceived + $diff, 2, '.', '');
            }
        }
    }

    public function addSplitPart(): void
    {
        $methods = array_values(array_diff($this->availablePaymentMethods, ['staff']));
        $method = in_array('credit_card', $methods, true) ? 'credit_card' : (array_values(array_diff($methods, ['cash']))[0] ?? 'cash');
        $this->splitPayments[] = $this->newSplitPart($method);
        $this->forgetSplitTotals();
        $this->balanceAutoSplitParts();
    }

    public function removeSplitPart(int $index): void
    {
        if (count($this->splitPayments) <= 2 || ! isset($this->splitPayments[$index]) || $this->splitPartIsApproved($this->splitPayments[$index])) {
            return;
        }

        unset($this->splitPayments[$index]);
        $this->splitPayments = array_values($this->splitPayments);
        $this->forgetSplitTotals();
        $this->balanceAutoSplitParts();
    }

    #[Computed]
    public function splitPaymentsTotal(): float
    {
        // Arredonda parte a parte, como será gravado: somar antes aceitaria "3,333" três vezes por R$ 10,00.
        return round(array_sum(array_map(
            fn ($part) => round(MoneyInput::toFloat($part['amount']), 2),
            $this->splitPayments
        )), 2);
    }

    #[Computed]
    public function splitPaymentsRemaining(): float
    {
        return round($this->cartTotalAfterDiscount - $this->splitPaymentsTotal, 2);
    }

    /** Soma só das partes marcadas como "pago" — usado pra acompanhar recebimento parcial
     * enquanto o operador vai cobrando cada parte (ex: cada convidado paga a sua). */
    #[Computed]
    public function splitPaymentsPaidAmount(): float
    {
        return round(array_sum(array_map(
            fn ($part) => ($part['paid'] ?? false) ? MoneyInput::toFloat($part['amount']) : 0.0,
            $this->splitPayments
        )), 2);
    }

    /** Quanto ainda falta receber, considerando só as partes já marcadas como pagas — distinto de
     * splitPaymentsRemaining(), que valida se a soma de TODAS as partes bate com o total. */
    #[Computed]
    public function splitPaymentsRemainingToCollect(): float
    {
        return round($this->cartTotalAfterDiscount - $this->splitPaymentsPaidAmount, 2);
    }

    private function effectivePaymentMethod(): string
    {
        return $this->isSplitPayment ? 'split' : $this->paymentMethod;
    }

    /** Valida $splitPayments. Retorna null se ok, senão a mensagem de erro. */
    private function validateSplitPayments(): ?string
    {
        if (count($this->splitPayments) < 2) {
            return 'Split precisa de ao menos duas partes.';
        }

        foreach ($this->splitPayments as $part) {
            if (! in_array($part['method'], ['cash', 'credit_card', 'pix'], true)) {
                return 'Método de pagamento inválido em uma das partes.';
            }

            $amount = MoneyInput::toFloat($part['amount']);
            if ($amount <= 0) {
                return 'Todas as partes precisam de um valor maior que zero.';
            }

            if ($part['method'] === 'cash') {
                $received = (MoneyInput::parse($part['cash_received']) ?? $amount);
                if ($received < $amount) {
                    return 'Valor recebido em dinheiro não pode ser menor que a parte em dinheiro.';
                }
            }
        }

        // Centavo a centavo: 1 centavo a menos deixaria a venda paga pela metade (e a maquininha sem fechar).
        if (abs($this->splitPaymentsRemaining) >= 0.005) {
            return 'A soma das partes precisa bater exatamente com o total do pedido.';
        }

        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $parts  null = todas
     * @return array<int, array{method: string, amount: float, cash_received?: float}>
     */
    private function buildSplitPartsForOrchestrator(?array $parts = null): array
    {
        return array_map(function ($part) {
            $amount = round(MoneyInput::toFloat($part['amount']), 2);
            $result = ['method' => $part['method'], 'amount' => $amount];

            if ($part['method'] === 'cash') {
                $result['cash_received'] = round((MoneyInput::parse($part['cash_received']) ?? $amount), 2);
            }

            if ($part['method'] === 'credit_card') {
                $result['card'] = $this->cardPartPayload($part['method'], $part['card'] ?? []);
            }

            return $result;
        }, array_values($parts ?? $this->splitPayments));
    }
}
