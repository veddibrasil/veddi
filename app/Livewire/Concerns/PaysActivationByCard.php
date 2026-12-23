<?php

namespace App\Livewire\Concerns;

use App\DTOs\CreditCardDTO;
use App\DTOs\CreditCardHolderDTO;
use App\Exceptions\ActivationPendingException;
use App\Exceptions\CardPaymentDeclinedException;
use App\Models\Company;
use App\Services\Company\ActivationPaymentService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

/**
 * Formulário de cartão da ativação (partial components/onboarding/card-fields).
 * Número, validade e CVV não são propriedades: chegam só como parâmetro de submitCard()
 * (o formulário guarda no Alpine), para não trafegarem no snapshot do Livewire.
 */
trait PaysActivationByCard
{
    public string $cardHolderName = '';

    public string $cardCpfCnpj = '';

    public string $cardPostalCode = '';

    public string $cardAddressNumber = '';

    public bool $cardProcessing = false;

    public ?string $cardError = null;

    public bool $cardSuccess = false;

    /** Empresa que este componente pode cobrar agora, ou null. */
    abstract protected function activationCompany(): ?Company;

    abstract protected function afterActivation(Company $company): void;

    /**
     * Grade opcional de módulos escolhidos na ativação (`filial_id => [modulo => bool]`), ou null
     * para manter os módulos atuais da empresa sem alterar.
     *
     * @return array<int|string, array<string, mixed>>|null
     */
    protected function activationModuleGrid(): ?array
    {
        return null;
    }

    /**
     * Quantidade opcional de maquininhas contratadas por filial na ativação (`filial_id => int`),
     * ou null para manter a contagem atual sem alterar.
     *
     * @return array<int|string, int>|null
     */
    protected function activationTerminalCounts(): ?array
    {
        return null;
    }

    /**
     * Filiais novas planejadas para criar junto com a ativação, ou null.
     *
     * @return list<array{key: string, name: string, phone?: string}>|null
     */
    protected function activationPlannedBranches(): ?array
    {
        return null;
    }

    protected function activationUnavailableMessage(): string
    {
        return 'Não foi possível continuar o pagamento. Recarregue a página e tente novamente.';
    }

    /**
     * @param  array{number?: string, expiry?: string, cvv?: string}  $card
     */
    public function submitCard(array $card = []): void
    {
        $company = $this->activationCompany();

        if (! $company) {
            $this->cardError = $this->activationUnavailableMessage();

            return;
        }

        // Por IP e por empresa: sem isso o formulário virava oráculo de teste de cartão.
        $rateLimitKeys = [
            'onboarding-card:ip:'.request()->ip(),
            'onboarding-card:company:'.$company->id,
        ];

        foreach ($rateLimitKeys as $key) {
            if (RateLimiter::tooManyAttempts($key, 5)) {
                $this->cardError = 'Muitas tentativas de pagamento em pouco tempo. Aguarde alguns minutos e tente novamente.';

                return;
            }
        }

        $cardNumber = preg_replace('/\D/', '', (string) ($card['number'] ?? ''));
        $cardExpiry = trim((string) ($card['expiry'] ?? ''));
        $cardCvv = trim((string) ($card['cvv'] ?? ''));

        Validator::make([
            'cardNumber' => $cardNumber,
            'cardExpiry' => $cardExpiry,
            'cardCvv' => $cardCvv,
            'cardHolderName' => $this->cardHolderName,
            'cardCpfCnpj' => $this->cardCpfCnpj,
            'cardPostalCode' => $this->cardPostalCode,
            'cardAddressNumber' => $this->cardAddressNumber,
        ], [
            'cardNumber' => ['required', 'digits_between:13,19'],
            'cardExpiry' => ['required', 'regex:/^\d{2}\/\d{2}$/', function ($attr, $value, $fail) {
                [$month, $year] = explode('/', $value);
                $month = (int) $month;
                $year = (int) ('20'.$year);
                if ($month < 1 || $month > 12) {
                    $fail('Mês de validade inválido.');

                    return;
                }
                if ($year < now()->year || ($year === now()->year && $month < now()->month)) {
                    $fail('Cartão vencido.');
                }
            }],
            'cardCvv' => ['required', 'digits_between:3,4'],
            'cardHolderName' => ['required', 'string', 'min:3'],
            'cardCpfCnpj' => ['required', 'string', function ($attr, $value, $fail) {
                $digits = preg_replace('/\D/', '', $value);
                if (strlen($digits) !== 11 && strlen($digits) !== 14) {
                    $fail('CPF deve ter 11 dígitos e CNPJ 14 dígitos.');
                }
            }],
            'cardPostalCode' => ['required', 'string', 'min:8'],
            'cardAddressNumber' => ['required', 'string'],
        ], [
            'cardNumber.required' => 'Informe o número do cartão.',
            'cardNumber.digits_between' => 'Número do cartão inválido.',
            'cardExpiry.required' => 'Informe a validade.',
            'cardExpiry.regex' => 'Use o formato MM/AA.',
            'cardCvv.required' => 'Informe o CVV.',
            'cardCvv.digits_between' => 'CVV deve ter 3 ou 4 dígitos.',
            'cardHolderName.required' => 'Informe o nome conforme está no cartão.',
            'cardCpfCnpj.required' => 'Informe o CPF ou CNPJ do titular.',
            'cardPostalCode.required' => 'Informe o CEP de cobrança.',
            'cardPostalCode.min' => 'CEP inválido.',
            'cardAddressNumber.required' => 'Informe o número do endereço.',
        ])->validate();

        foreach ($rateLimitKeys as $key) {
            RateLimiter::hit($key, 600);
        }

        $this->cardProcessing = true;
        $this->cardError = null;

        try {
            $admin = $company->users()->wherePivot('role', 'company_admin')->first();
            $phone = preg_replace('/\D/', '', (string) $company->branches()->withoutGlobalScopes()->where('company_id', $company->id)->value('phone'));
            [$month, $year] = explode('/', $cardExpiry);

            $paid = app(ActivationPaymentService::class)->payByCard(
                $company,
                new CreditCardDTO(
                    holderName: $this->cardHolderName,
                    number: $cardNumber,
                    expiryMonth: $month,
                    expiryYear: '20'.$year,
                    ccv: $cardCvv,
                ),
                new CreditCardHolderDTO(
                    name: $admin?->name ?? $this->cardHolderName,
                    email: $admin?->email ?? '',
                    cpfCnpj: $this->cardCpfCnpj,
                    postalCode: $this->cardPostalCode,
                    addressNumber: $this->cardAddressNumber,
                    mobilePhone: $phone,
                    phone: $phone,
                ),
                $this->activationModuleGrid(),
                $this->activationTerminalCounts(),
                $this->activationPlannedBranches(),
            );

            if (! $paid) {
                $this->cardError = $this->activationUnavailableMessage();
                $this->cardProcessing = false;

                return;
            }

            if (auth()->id()) {
                app(\App\Services\Legal\LegalAcceptanceService::class)
                    ->record($company, auth()->id(), \App\Services\Legal\LegalAcceptanceService::CONTEXT_SUBSCRIPTION);
            }

            $this->cardSuccess = true;
            $this->cardProcessing = false;

            $this->afterActivation($company);
        } catch (ActivationPendingException $e) {
            // Mensagem escrita para o cliente: diz para não pagar de novo ou quando tentar.
            $this->cardError = $e->getMessage();
            $this->cardProcessing = false;
        } catch (CardPaymentDeclinedException $e) {
            // Motivo da recusa só no log: devolvê-lo na tela ajudava a testar cartões.
            Log::channel('payments')->warning('Onboarding: cartão da taxa de ativação recusado', [
                'company_id' => $company->id,
                'decline_reason' => $e->reason,
            ]);

            $this->cardError = 'Pagamento não aprovado. Confira os dados do cartão ou use outro cartão.';
            $this->cardProcessing = false;
        } catch (\Throwable $e) {
            Log::channel('payments')->warning('Onboarding: falha ao processar cartão da taxa de ativação', [
                'company_id' => $company->id,
                'exception' => $e::class,
            ]);

            $this->cardError = 'Erro ao processar pagamento. Por favor, tente novamente.';
            $this->cardProcessing = false;
        }
    }
}
