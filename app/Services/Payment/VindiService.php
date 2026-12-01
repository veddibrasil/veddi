<?php

namespace App\Services\Payment;

use App\DTOs\CreditCardDTO;
use App\DTOs\CreditCardHolderDTO;
use App\Enums\CardBrand;
use App\Models\Company;
use App\Models\Customer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class VindiService
{
    private string $baseUrl;

    public function __construct()
    {
        $sandbox = config('app.env') !== 'production';
        $this->baseUrl = $sandbox
            ? 'https://api.intermediador.sandbox.yapay.com.br/api/v3'
            : 'https://api.intermediador.yapay.com.br/api/v3';
    }

    public function createPixCharge(
        float $amount,
        string $externalRef,
        Customer $customer,
        ?string $affiliateEmail = null,
        float $affiliatePercentual = 100.0,
        array $address = [],
        float $deliveryFee = 0.0,
        ?string $fallbackPhone = null,
    ): array {
        $payload = $this->buildBasePayload($externalRef);
        $payload['customer'] = $this->buildCustomerPayload($customer, $externalRef, $address, $fallbackPhone);
        $payload['payment'] = ['payment_method_id' => '27'];

        $affiliates = [];
        if ($affiliateEmail) {
            $commissionAmount = round($amount * $affiliatePercentual / 100, 2);
            $affiliates[] = $this->buildAffiliate($affiliateEmail, $commissionAmount);
        }

        if ($affiliates !== []) {
            $payload['affiliates'] = $affiliates;
            $payload['payment']['split'] = '1';
        }

        $productAmount = round($amount - $deliveryFee, 2);

        $payload['transaction']['amount'] = number_format($amount, 2, '.', '');
        $payload['transaction']['shipping_price'] = $deliveryFee > 0.0 ? number_format($deliveryFee, 2, '.', '') : null;
        $payload['transaction']['shipping_type'] = $deliveryFee > 0.0 ? 'Entrega' : null;
        $payload['transaction_product'] = [
            [
                'description' => 'Pedido #'.$externalRef,
                'quantity' => '1',
                'price_unit' => number_format($productAmount, 2, '.', ''),
            ],
        ];

        $result = $this->createTransaction($payload);

        Log::channel('payments')->info('Vindi PIX criado', [
            'external_ref' => $externalRef,
            'amount' => $amount,
        ]);

        if (empty($result['pix_qr_code']) && empty($result['pix_copy_paste'])) {
            Log::channel('discord_pix')->critical('PIX: cobrança criada sem QR code/copia-e-cola', [
                'external_ref' => $externalRef,
                'status_name' => $result['status_name'] ?? null,
            ]);
        }

        return [
            'transaction_token' => $result['transaction_token'],
            'transaction_id' => $result['transaction_id'] ?? null,
            'status' => 'pending',
            'pix_qr_code' => $result['pix_qr_code'] ?? null,
            'pix_copy_paste' => $result['pix_copy_paste'] ?? null,
        ];
    }

    public function createCreditCardCharge(
        float $amount,
        string $externalRef,
        CreditCardDTO $card,
        CreditCardHolderDTO $holder,
        CardBrand $brand,
        int $installments = 1,
        ?string $affiliateEmail = null,
        float $affiliatePercentual = 100.0,
        ?Company $company = null,
        float $deliveryFee = 0.0,
    ): array {
        $payload = $this->buildBasePayload($externalRef);
        $payload['customer'] = $this->buildHolderPayload($holder, $externalRef);

        $basePayment = ['payment_method_id' => $brand->methodId()];

        // Cartão salvo: reusa card_token em vez de reenviar PAN/validade/nome.
        // card_cvv continua obrigatório em ambos os casos (exigência da Vindi).
        if ($card->token) {
            $basePayment['card_token'] = $card->token;
            $basePayment['card_cvv'] = $card->ccv;
        } else {
            $basePayment['card_number'] = preg_replace('/\D/', '', $card->number);
            $basePayment['card_name'] = $card->holderName;
            $basePayment['card_expdate_month'] = $card->expiryMonth;
            $basePayment['card_expdate_year'] = $card->expiryYear;
            $basePayment['card_cvv'] = $card->ccv;
        }

        $affiliates = [];
        if ($affiliateEmail) {
            $commissionAmount = round($amount * $affiliatePercentual / 100, 2);
            $affiliates[] = $this->buildAffiliate($affiliateEmail, $commissionAmount);
        }

        if ($affiliates !== []) {
            $payload['affiliates'] = $affiliates;
            $payload['payment'] = array_merge($basePayment, ['split' => '1']);
            $payload['transaction']['available_payment_methods'] = '3,4,5,6,16,20,25,27';
            $payload['transaction']['max_split_transaction'] = '1';
        } else {
            $payload['payment'] = array_merge($basePayment, ['split' => (string) $installments]);
            $payload['transaction']['available_payment_methods'] = '3,4,5,6,16,20,25,27';
            $payload['transaction']['max_split_transaction'] = (string) $installments;
        }

        $productAmount = round($amount - $deliveryFee, 2);

        $payload['transaction']['price_additional'] = null;
        $payload['transaction']['price_discount'] = null;
        $payload['transaction']['shipping_price'] = $deliveryFee > 0.0 ? number_format($deliveryFee, 2, '.', '') : null;
        $payload['transaction']['shipping_type'] = $deliveryFee > 0.0 ? 'Entrega' : null;
        $payload['transaction_product'] = [
            [
                'description' => 'Pedido #'.$externalRef,
                'quantity' => '1',
                'price_unit' => number_format($productAmount, 2, '.', ''),
            ],
        ];

        Log::channel('payments')->debug('Vindi cobrança cartão', [
            'external_ref' => $externalRef, 'amount' => $amount, 'installments' => $installments,
        ]);

        $result = $this->createTransaction($payload);

        Log::channel('payments')->info('Vindi cartão criado', [
            'external_ref' => $externalRef,
            'amount' => $amount,
            'installments' => $installments,
        ]);

        return [
            'transaction_token' => $result['transaction_token'],
            'transaction_id' => $result['transaction_id'] ?? null,
            'status' => 'pending',
            'status_name' => $result['status_name'] ?? 'pending',
            'card_token' => $result['card_token'] ?? null,
            'payment_response' => $result['payment_response'] ?? null,
        ];
    }

    public function getTransactionStatus(string $transactionToken): string
    {
        // Consulta da Yapay é GET /transactions/get_by_token com o token na query string.
        // "/transactions/{token}" não existe na API (devolve página HTML 404) e fazia todo
        // webhook "Aprovada" e o polling de PIX expirado falharem com status 'unknown'.
        $response = Http::timeout(15)->acceptJson()->get("{$this->baseUrl}/transactions/get_by_token", [
            'token_account' => config('payments.vindi_token_account'),
            'token_transaction' => $transactionToken,
            'reseller_token' => config('payments.vindi_reseller_token'),
        ]);

        $data = $response->json();
        $status = $data['data_response']['transaction']['status_name'] ?? 'unknown';

        Log::channel('payments')->debug('Vindi getTransactionStatus', [
            'http_status' => $response->status(),
            'status_name' => $status,
        ]);

        if ($response->failed() || $status === 'unknown') {
            Log::channel('payments')->warning('Vindi getTransactionStatus: resposta inesperada', [
                'http_status' => $response->status(),
            ]);
        }

        return $status;
    }

    /**
     * Mascara PAN/CVV e dado pessoal do titular antes de logar — nunca persistir
     * dado de cartão (PCI-DSS) nem CPF/e-mail/telefone/endereço em texto puro em
     * log, mesmo em canal interno, já que 'payments' replica pro Nightwatch.
     */
    private function redactCardPayload(array $payload): array
    {
        if (isset($payload['payment']['card_number'])) {
            $digits = (string) $payload['payment']['card_number'];
            $payload['payment']['card_number'] = str_repeat('*', max(strlen($digits) - 4, 0)).substr($digits, -4);
        }

        if (isset($payload['payment']['card_cvv'])) {
            $payload['payment']['card_cvv'] = '***';
        }

        if (isset($payload['payment']['card_token'])) {
            $payload['payment']['card_token'] = substr((string) $payload['payment']['card_token'], 0, 8).'...';
        }

        if (isset($payload['customer']) && is_array($payload['customer'])) {
            $payload['customer'] = $this->redactCustomerPayload($payload['customer']);
        }

        return $payload;
    }

    private function redactCustomerPayload(array $customer): array
    {
        foreach (['cpf', 'cnpj'] as $key) {
            if (! empty($customer[$key])) {
                $digits = (string) $customer[$key];
                $customer[$key] = str_repeat('*', max(strlen($digits) - 2, 0)).substr($digits, -2);
            }
        }

        if (! empty($customer['name'])) {
            $customer['name'] = '[REDACTED]';
        }

        if (! empty($customer['email']) && is_string($customer['email']) && str_contains($customer['email'], '@')) {
            [$local, $domain] = explode('@', $customer['email'], 2);
            $customer['email'] = substr($local, 0, 1).'***@'.$domain;
        }

        if (! empty($customer['contacts']) && is_array($customer['contacts'])) {
            foreach ($customer['contacts'] as &$contact) {
                if (! empty($contact['number_contact'])) {
                    $digits = (string) $contact['number_contact'];
                    $contact['number_contact'] = str_repeat('*', max(strlen($digits) - 4, 0)).substr($digits, -4);
                }
            }
            unset($contact);
        }

        if (! empty($customer['addresses']) && is_array($customer['addresses'])) {
            foreach ($customer['addresses'] as &$address) {
                unset($address['street'], $address['number'], $address['completion'], $address['neighborhood']);
            }
            unset($address);
        }

        return $customer;
    }

    private function createTransaction(array $payload): array
    {
        $response = Http::asJson()->timeout(15)->post("{$this->baseUrl}/transactions/payment", $payload);

        $data = $response->json();

        Log::channel('payments')->debug('Vindi createTransaction resposta', [
            'status' => $response->status(),
        ]);

        Log::channel('discord')->debug('Vindi createTransaction resposta', [
            'status' => $response->status(),
        ]);

        // Yapay sometimes returns HTTP 4xx with validation warnings but still creates the transaction.
        // Check additional_data for a valid token before deciding to fail.
        $fallbackToken = $data['additional_data']['token_transaction'] ?? null;
        $fallbackStatus = $data['additional_data']['status_name'] ?? null;

        if ($response->failed() && ! $fallbackToken) {
            $validationErrors = $data['error_response']['validation_errors'] ?? [];
            $duplicateOrderNumber = false;
            foreach ($validationErrors as $validationError) {
                if (($validationError['field'] ?? null) === 'order_number') {
                    $duplicateOrderNumber = true;
                    break;
                }
            }

            // order_number is never reusable at Vindi. A duplicate here means a prior
            // attempt (job retry after a client-side timeout/exception) already created
            // the transaction remotely — we have no token to show it, but the eventual
            // webhook will reconcile via order_number (see ProcessVindiWebhook fallback).
            // Failing hard here would wrongly cancel an order that may already be paid.
            if ($duplicateOrderNumber) {
                Log::channel('payments')->warning('Vindi: order_number duplicado — transação já existe remotamente, aguardando webhook', [
                    'order_number' => $payload['transaction']['order_number'] ?? null,
                ]);

                Log::channel('discord')->warning('Vindi: order_number duplicado — pedido sem QR/confirmação local, aguardando webhook', [
                    'channel' => 'payments',
                    'order_number' => $payload['transaction']['order_number'] ?? null,
                ]);

                return [
                    'transaction_token' => null,
                    'transaction_id' => null,
                    'status_name' => 'pending_reconciliation',
                ];
            }

            Log::channel('payments')->error('Vindi API erro', [
                'http_status' => $response->status(), 'validation_error_count' => count($validationErrors),
                // Só os códigos (ex.: 037024 afiliado sem conta verificada): a mensagem pode trazer e-mail.
                'general_error_codes' => array_values(array_filter(array_column($data['error_response']['general_errors'] ?? [], 'code'))),
            ]);

            $message = "Vindi API error {$response->status()}: cobrança recusada pelo gateway.";

            throw $response->status() === 422 && $validationErrors !== []
                ? new \App\Exceptions\VindiValidationException($message)
                : new \RuntimeException($message);
        }

        if ($response->failed() && $fallbackToken) {
            $validationErrors = $data['error_response']['validation_errors'] ?? [];
            Log::channel('payments')->warning('Vindi soft validation error — transação criada via additional_data', [
                'status' => $fallbackStatus,
            ]);
        }

        $transaction = $data['data_response']['transaction'] ?? null;
        $tokenTransaction = $transaction['token_transaction'] ?? $fallbackToken ?? null;

        if (! $tokenTransaction) {
            Log::channel('payments')->error('Vindi resposta inesperada', ['http_status' => $response->status()]);
            throw new \RuntimeException('Vindi: resposta sem transaction token');
        }

        $result = [
            'transaction_token' => $tokenTransaction,
            'transaction_id' => $transaction['transaction_id'] ?? null,
            'status_name' => $transaction['status_name'] ?? $fallbackStatus ?? 'pending',
        ];

        $payment = $transaction['payment'] ?? [];
        if (! empty($payment['qrcode_original_path'])) {
            $result['pix_qr_code'] = $payment['qrcode_path'] ?? null;
            $result['pix_copy_paste'] = $payment['qrcode_original_path'];
        }

        if (! empty($payment['payment_response'])) {
            $result['payment_response'] = $payment['payment_response'];
        }

        if (! empty($payment['card_token'])) {
            $result['card_token'] = $payment['card_token'];
        }

        return $result;
    }

    private function buildBasePayload(string $externalRef): array
    {
        return [
            'token_account' => config('payments.vindi_token_account'),
            'reseller_token' => config('payments.vindi_reseller_token'),
            'finger_print' => null,
            'transaction' => [
                'order_number' => $externalRef,
                'customer_ip' => request()->ip() ?? '127.0.0.1',
                'url_notification' => $this->notificationUrl(),
            ],
        ];
    }

    /**
     * URL do webhook vem do APP_URL, nunca do host da requisição: o totem/PDV pode estar aberto por
     * localhost, IP da rede ou outro alias, e a Vindi (WAF) recusa a cobrança inteira com 403 quando
     * o host da notificação é localhost/IP. O webhook só precisa existir no endereço público do app.
     */
    private function notificationUrl(): string
    {
        return rtrim((string) config('app.url'), '/').route('webhook.vindi', absolute: false);
    }

    private function resolveCustomerEmail(?string $email, string $taxId, ?string $phone, string $externalRef): string
    {
        $email = trim((string) $email);
        if ($email !== '') {
            return $email;
        }

        // Contatos do checkout não têm customer.id. Um e-mail genérico associa
        // compradores distintos ao mesmo cadastro na Vindi. Use a mesma identidade
        // no PIX e no cartão, sem incluir CPF/telefone em texto puro no endereço.
        $document = preg_replace('/\D/', '', $taxId);
        $phone = preg_replace('/\D/', '', $phone ?? '');
        $identity = $document !== '' ? "document:{$document}" : ($phone !== '' ? "phone:{$phone}" : "order:{$externalRef}");
        $hash = substr(hash_hmac('sha256', $identity, (string) config('app.key')), 0, 40);

        return "cliente{$hash}@sememail.veddi.com.br";
    }

    private function buildCustomerPayload(Customer $customer, string $externalRef, array $address = [], ?string $fallbackPhone = null): array
    {
        $taxId = preg_replace('/\D/', '', $customer->tax_id ?? '');
        $isCnpj = strlen($taxId) === 14;

        $data = [
            'name' => $customer->name,
            'email' => $this->resolveCustomerEmail($customer->email, $taxId, $customer->phone, $externalRef),
            'cpf' => $isCnpj ? null : $taxId,
            'cnpj' => $isCnpj ? $taxId : null,
            'company_name' => null,
            'trade_name' => null,
        ];

        $phone = preg_replace('/\D/', '', $customer->phone ?? '');

        // A Vindi recusa a cobrança (422 person_contacts.value) quando não chega nenhum contato. Comprador sem
        // telefone (totem só pede nome e CPF) usa o telefone da filial, só se tiver DDD + 8/9 dígitos.
        if ($phone === '') {
            $fallback = preg_replace('/\D/', '', (string) $fallbackPhone);
            $phone = in_array(strlen($fallback), [10, 11], true) ? $fallback : '';
        }

        if ($phone !== '') {
            $data['contacts'] = [
                [
                    'type_contact' => strlen($phone) === 11 ? 'M' : 'H',
                    'number_contact' => $phone,
                ],
            ];
        }

        $rawPostal = $address['postal_code'] ?? $customer->cep ?? '';
        $digits = preg_replace('/\D/', '', $rawPostal);
        $postalCode = strlen($digits) === 8
            ? substr($digits, 0, 5).'-'.substr($digits, 5)
            : $rawPostal;

        $stateRaw = strtoupper(trim((string) ($address['state'] ?? $customer->state ?? '')));
        if ($stateRaw === '') {
            $stateRaw = $this->inferStateFromPostalCode($digits);
        }
        $state = $this->stateFullName($stateRaw);

        $data['addresses'] = [
            [
                'type_address' => 'D',
                'street' => trim((string) ($address['street'] ?? $customer->address ?? '')),
                'number' => trim((string) ($address['number'] ?? $customer->number ?? '')),
                'completion' => trim((string) ($address['complement'] ?? $customer->complement ?? '')),
                'neighborhood' => trim((string) ($address['neighborhood'] ?? $customer->neighborhood ?? '')),
                'city' => trim((string) ($address['city'] ?? $customer->city ?? '')),
                'state' => $state,
                'postal_code' => $postalCode,
            ],
        ];

        return $data;
    }

    private function buildHolderPayload(CreditCardHolderDTO $holder, string $externalRef): array
    {
        $cpfCnpj = preg_replace('/\D/', '', $holder->cpfCnpj);
        $isCnpj = strlen($cpfCnpj) === 14;

        $data = [
            'name' => $holder->name,
            'email' => $this->resolveCustomerEmail($holder->email, $cpfCnpj, $holder->mobilePhone ?? $holder->phone, $externalRef),
            'cpf' => $isCnpj ? null : $cpfCnpj,
            'cnpj' => $isCnpj ? $cpfCnpj : null,
            'company_name' => null,
            'trade_name' => null,
        ];

        $phone = preg_replace('/\D/', '', $holder->mobilePhone ?? $holder->phone ?? '');
        if ($phone !== '') {
            $data['contacts'] = [
                [
                    'type_contact' => strlen($phone) === 11 ? 'M' : 'H',
                    'number_contact' => $phone,
                ],
            ];
        }

        $digits = preg_replace('/\D/', '', $holder->postalCode ?? '');
        $postalCode = strlen($digits) === 8
            ? substr($digits, 0, 5).'-'.substr($digits, 5)
            : ($holder->postalCode ?? '');

        $stateRaw = strtoupper(trim((string) ($holder->state ?? '')));
        if ($stateRaw === '') {
            $stateRaw = $this->inferStateFromPostalCode($digits);
        }
        $state = $this->stateFullName($stateRaw);

        $data['addresses'] = [
            [
                'type_address' => 'D',
                'street' => trim((string) ($holder->street ?? '')),
                'number' => trim((string) ($holder->addressNumber ?? '')),
                'completion' => trim((string) ($holder->complement ?? '')),
                'neighborhood' => trim((string) ($holder->neighborhood ?? '')),
                'city' => trim((string) ($holder->city ?? '')),
                'state' => $state,
                'postal_code' => $postalCode,
            ],
        ];

        return $data;
    }

    private function buildAffiliate(string $affiliateEmail, float $commissionAmount): array
    {
        return [
            'account_email' => $affiliateEmail,
            'commission_amount' => number_format($commissionAmount, 2, '.', ''),
        ];
    }

    private function stateFullName(string $abbr): string
    {
        return match (strtoupper($abbr)) {
            'AC' => 'Acre',
            'AL' => 'Alagoas',
            'AP' => 'Amapá',
            'AM' => 'Amazonas',
            'BA' => 'Bahia',
            'CE' => 'Ceará',
            'DF' => 'Distrito Federal',
            'ES' => 'Espírito Santo',
            'GO' => 'Goiás',
            'MA' => 'Maranhão',
            'MT' => 'Mato Grosso',
            'MS' => 'Mato Grosso do Sul',
            'MG' => 'Minas Gerais',
            'PA' => 'Pará',
            'PB' => 'Paraíba',
            'PR' => 'Paraná',
            'PE' => 'Pernambuco',
            'PI' => 'Piauí',
            'RJ' => 'Rio de Janeiro',
            'RN' => 'Rio Grande do Norte',
            'RS' => 'Rio Grande do Sul',
            'RO' => 'Rondônia',
            'RR' => 'Roraima',
            'SC' => 'Santa Catarina',
            'SP' => 'São Paulo',
            'SE' => 'Sergipe',
            'TO' => 'Tocantins',
            default => $abbr,
        };
    }

    private function inferStateFromPostalCode(string $postalCode): string
    {
        if (strlen($postalCode) !== 8) {
            return '';
        }

        $cep = (int) substr($postalCode, 0, 5);

        return match (true) {
            $cep <= 19999 => 'SP',
            $cep <= 28999 => 'RJ',
            $cep <= 29999 => 'ES',
            $cep <= 39999 => 'MG',
            $cep <= 48999 => 'BA',
            $cep <= 49999 => 'SE',
            $cep <= 56999 => 'PE',
            $cep <= 57999 => 'AL',
            $cep <= 58999 => 'PB',
            $cep <= 59999 => 'RN',
            $cep <= 63999 => 'CE',
            $cep <= 64999 => 'PI',
            $cep <= 65999 => 'MA',
            $cep <= 68899 => 'PA',
            $cep <= 68999 => 'AP',
            $cep <= 69299 => 'AM',
            $cep <= 69399 => 'RR',
            $cep <= 69899 => 'AM',
            $cep <= 69999 => 'AC',
            $cep <= 72799 => 'DF',
            $cep <= 72999 => 'GO',
            $cep <= 73699 => 'DF',
            $cep <= 76799 => 'GO',
            $cep <= 76999 => 'RO',
            $cep <= 77999 => 'TO',
            $cep <= 78899 => 'MT',
            $cep <= 78999 => 'RO',
            $cep <= 79999 => 'MS',
            $cep <= 87999 => 'PR',
            $cep <= 89999 => 'SC',
            $cep <= 99999 => 'RS',
            default => '',
        };
    }
}
