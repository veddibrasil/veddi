<?php

namespace App\Contracts;

/**
 * Porta para o agregador de maquininhas (ConnectTEF hoje). Mantém o resto do sistema longe das
 * rotas e do formato de cada API.
 */
interface CardTerminalGatewayInterface
{
    /**
     * Cadastra o cliente (CNPJ dono das máquinas). Repetição segura volta com `repeated = true`.
     *
     * @return array{activation_code: ?string, repeated: bool, active: bool}
     */
    public function createCustomer(string $document, string $requestIdentifier, string $name, ?string $email): array;

    /**
     * QR que a Smart POS lê para se vincular ao cliente. A confirmação chega depois por webhook.
     *
     * @return array{qr_code: string, expires_at: ?int}
     */
    public function requestIdentificationQr(string $document, string $reference): array;

    /**
     * Pede a cobrança na maquininha. A resposta é só aceite (202): o resultado vem por webhook.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function requestPayment(array $payload): array;

    /**
     * Pede para tirar da fila da maquininha uma cobrança ainda não paga. O aceite não prova que o
     * cliente não pagou: o operador confere a máquina antes de dar a cobrança por cancelada.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function requestQueueRemoval(array $payload): array;

    /**
     * Pede impressão na Smart POS (POST /v1/print-jobs). 202 = aceito; o resultado vem por webhook
     * (impressao.concluida/impressao.falhou) e nunca tem efeito financeiro.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function requestPrint(array $payload): array;

    /**
     * Pede estorno na Smart POS (POST /v1/refunds). 202 = aceito; o resultado vem por webhook
     * (estorno.aprovado/estorno.falhou).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function refund(array $payload): array;
}
