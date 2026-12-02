<?php

namespace App\Livewire\Onboarding;

use App\DTOs\OnboardingDTO;
use App\Enums\Plan;
use App\Helpers\Validation;
use App\Livewire\Concerns\PaysActivationByCard;
use App\Models\Company;
use App\Rules\ReservedSlug;
use App\Services\Company\ActivationPaymentService;
use App\Services\Company\OnboardingService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

class RegisterForm extends Component
{
    use PaysActivationByCard;

    /**
     * Empresa criada por este navegador em submit(), aguardando o cartão.
     * submitCard() só aceita o id que estiver aqui e na sessão.
     */
    private const SESSION_PENDING_COMPANY = 'onboarding.pending_company_id';

    // O throttle:5,1 da rota POST /cadastro não vale para /livewire/update,
    // que é por onde esta tela cria a conta e cobra o cartão.
    private const SUBMIT_MAX_ATTEMPTS = 3;

    private const SUBMIT_DECAY_SECONDS = 3600;

    public int $currentStep = 1;

    // Step 1: Company
    public string $companyName = '';

    public string $slug = '';

    public bool $slugManuallyEdited = false;

    // Step 2: Branch
    public string $branchName = '';

    public string $branchPhone = '';

    public bool $branchPhoneValid = false;

    public ?string $branchPhoneError = null;

    // Step 3: User
    public string $userName = '';

    public string $userEmail = '';

    // Sem wire:model.live: o medidor de força é calculado no navegador
    // (Alpine lendo $wire.userPassword), a senha não vai ao servidor a cada tecla.
    public string $userPassword = '';

    // Termos de Responsabilidade: obrigatórios nos planos pagos, conferidos no servidor.
    public bool $termsAccepted = false;

    // Aceite de e-mail marketing (LGPD): opcional, desmarcado por padrão.
    public bool $marketingOptIn = false;

    // Step 4: Plan
    public string $plan = 'free';

    public string $paymentMethod = 'CREDIT_CARD';

    public string $asaasCpfCnpj = '';

    public bool $asaasCpfCnpjValid = false;

    public ?string $asaasCpfCnpjError = null;

    public bool $submitting = false;

    public ?string $errorMessage = null;

    // Locked: sem isso, um visitante anônimo trocava o id e cobrava/reativava
    // empresa de terceiro (inclusive BLOCKED) pelo submitCard().
    #[Locked]
    public ?int $pendingCompanyId = null;

    #[Computed]
    public function firstPaymentTotal(): float
    {
        return ActivationPaymentService::amountFor(Plan::tryFrom($this->plan));
    }

    #[Computed]
    public function planMonthlyPrice(): float
    {
        return (float) (Plan::tryFrom($this->plan)?->monthlyPrice() ?? 0.0);
    }

    #[Computed]
    public function planHasMonthly(): bool
    {
        return (bool) (Plan::tryFrom($this->plan)?->hasMonthlySubscription() ?? false);
    }

    public function updatedCompanyName(string $value): void
    {
        if (! $this->slugManuallyEdited) {
            $this->slug = Str::slug($value);
        }
    }

    public function updatedSlug(string $value): void
    {
        $this->slugManuallyEdited = true;
        $this->slug = Str::slug($value);
    }

    public function updatedBranchPhone(string $value): void
    {
        $digits = preg_replace('/\D/', '', $value);

        // Auto-format as (XX) XXXXX-XXXX or (XX) XXXX-XXXX
        $this->branchPhone = $this->formatPhone($digits);

        $len = strlen($digits);

        if ($len === 0) {
            $this->branchPhoneValid = false;
            $this->branchPhoneError = null;

            return;
        }

        if ($len < 10) {
            $this->branchPhoneValid = false;
            $this->branchPhoneError = 'Número incompleto.';

            return;
        }

        if (! Validation::isValidPhone($this->branchPhone)) {
            $this->branchPhoneValid = false;
            $this->branchPhoneError = 'Telefone inválido.';

            return;
        }

        $this->branchPhoneValid = true;
        $this->branchPhoneError = null;
    }

    public function updatedAsaasCpfCnpj(string $value): void
    {
        $digits = preg_replace('/\D/', '', $value);
        $len = strlen($digits);

        // Auto-format CPF (11 digits) or CNPJ (14 digits)
        if ($len <= 11) {
            $this->asaasCpfCnpj = $this->formatCpf($digits);
        } else {
            $this->asaasCpfCnpj = $this->formatCnpj($digits);
        }

        if ($len === 0) {
            $this->asaasCpfCnpjValid = false;
            $this->asaasCpfCnpjError = null;

            return;
        }

        if ($len < 11) {
            $this->asaasCpfCnpjValid = false;
            $this->asaasCpfCnpjError = 'Número incompleto.';

            return;
        }

        if ($len === 11) {
            if (! Validation::isValidCpf($digits)) {
                $this->asaasCpfCnpjValid = false;
                $this->asaasCpfCnpjError = 'CPF inválido.';

                return;
            }
            $this->asaasCpfCnpjValid = true;
            $this->asaasCpfCnpjError = null;

            return;
        }

        if ($len > 11 && $len < 14) {
            $this->asaasCpfCnpjValid = false;
            $this->asaasCpfCnpjError = 'CNPJ incompleto.';

            return;
        }

        if ($len === 14) {
            if (! Validation::isValidCnpj($digits)) {
                $this->asaasCpfCnpjValid = false;
                $this->asaasCpfCnpjError = 'CNPJ inválido.';

                return;
            }
            $this->asaasCpfCnpjValid = true;
            $this->asaasCpfCnpjError = null;

            return;
        }

        // More than 14 digits
        $this->asaasCpfCnpjValid = false;
        $this->asaasCpfCnpjError = 'Número de dígitos inválido.';
    }

    private function formatPhone(string $digits): string
    {
        $digits = substr($digits, 0, 11);
        $len = strlen($digits);

        if ($len === 0) {
            return '';
        }
        if ($len <= 2) {
            return "({$digits}";
        }
        if ($len <= 6) {
            return '('.substr($digits, 0, 2).') '.substr($digits, 2);
        }

        // Celular (11 digits): (XX) XXXXX-XXXX
        if ($len === 11) {
            return '('.substr($digits, 0, 2).') '.substr($digits, 2, 5).'-'.substr($digits, 7, 4);
        }

        // Fixo (10 digits): (XX) XXXX-XXXX
        return '('.substr($digits, 0, 2).') '.substr($digits, 2, 4).'-'.substr($digits, 6, 4);
    }

    private function formatCpf(string $digits): string
    {
        $digits = substr($digits, 0, 11);
        $len = strlen($digits);

        if ($len <= 3) {
            return $digits;
        }
        if ($len <= 6) {
            return substr($digits, 0, 3).'.'.substr($digits, 3);
        }
        if ($len <= 9) {
            return substr($digits, 0, 3).'.'.substr($digits, 3, 3).'.'.substr($digits, 6);
        }

        return substr($digits, 0, 3).'.'.substr($digits, 3, 3).'.'.substr($digits, 6, 3).'-'.substr($digits, 9, 2);
    }

    private function formatCnpj(string $digits): string
    {
        $digits = substr($digits, 0, 14);
        $len = strlen($digits);

        if ($len <= 2) {
            return $digits;
        }
        if ($len <= 5) {
            return substr($digits, 0, 2).'.'.substr($digits, 2);
        }
        if ($len <= 8) {
            return substr($digits, 0, 2).'.'.substr($digits, 2, 3).'.'.substr($digits, 5);
        }
        if ($len <= 12) {
            return substr($digits, 0, 2).'.'.substr($digits, 2, 3).'.'.substr($digits, 5, 3).'/'.substr($digits, 8);
        }

        return substr($digits, 0, 2).'.'.substr($digits, 2, 3).'.'.substr($digits, 5, 3).'/'.substr($digits, 8, 4).'-'.substr($digits, 12, 2);
    }

    protected function rulesForStep(int $step): array
    {
        return match ($step) {
            1 => [
                'companyName' => ['required', 'string', 'max:100'],
                'slug' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9\-]+$/', new ReservedSlug, 'unique:companies,slug'],
            ],
            2 => [
                'branchName' => ['required', 'string', 'max:100'],
                'branchPhone' => ['required', Validation::PHONE_RULE],
            ],
            3 => [
                'userName' => ['required', 'string', 'max:100'],
                'userEmail' => ['required', 'email', 'unique:users,email'],
                'userPassword' => ['required', 'min:8'],
            ],
            4 => [
                'plan' => ['required', 'in:'.implode(',', Plan::values())],
                'termsAccepted' => Plan::tryFrom($this->plan) === Plan::Free ? ['boolean'] : ['accepted'],
                'paymentMethod' => Plan::tryFrom($this->plan) === Plan::Free
                    ? ['nullable']
                    : ['required', 'in:CREDIT_CARD'],
                'asaasCpfCnpj' => ['required', 'string', function (string $attr, mixed $value, \Closure $fail) {
                    $digits = preg_replace('/\D/', '', $value);
                    if (strlen($digits) === 11 && ! Validation::isValidCpf($digits)) {
                        $fail('CPF inválido.');
                    } elseif (strlen($digits) === 14 && ! Validation::isValidCnpj($digits)) {
                        $fail('CNPJ inválido.');
                    } elseif (! in_array(strlen($digits), [11, 14])) {
                        $fail('Informe um CPF (11 dígitos) ou CNPJ (14 dígitos) válido.');
                    }
                }],
            ],
            default => [],
        };
    }

    protected function messagesForStep(int $step): array
    {
        return match ($step) {
            1 => [
                'companyName.required' => 'Informe o nome da empresa.',
                'slug.required' => 'Informe o endereço da empresa.',
                'slug.unique' => 'Este endereço já está em uso.',
                'slug.regex' => 'O endereço só pode conter letras minúsculas, números e hífens.',
            ],
            2 => [
                'branchName.required' => 'Informe o nome da filial.',
                'branchPhone.required' => 'Informe o telefone da filial.',
                'branchPhone.regex' => 'Telefone inválido. Use o formato (XX) XXXXX-XXXX.',
            ],
            3 => [
                'userName.required' => 'Informe seu nome.',
                'userEmail.required' => 'Informe seu e-mail.',
                'userEmail.unique' => 'Este e-mail já está cadastrado.',
                'userPassword.required' => 'Informe uma senha.',
                'userPassword.min' => 'A senha deve ter no mínimo 8 caracteres.',
            ],
            4 => [
                'plan.required' => 'Selecione um plano.',
                'termsAccepted.accepted' => 'Aceite os Termos de Responsabilidade para continuar.',
                'plan.in' => 'Selecione um plano válido.',
                'paymentMethod.required' => 'Selecione uma forma de pagamento.',
                'paymentMethod.in' => 'Forma de pagamento inválida.',
                'asaasCpfCnpj.required' => 'CPF ou CNPJ é obrigatório para a conta de pagamento.',
                'asaasCpfCnpj.min' => 'Informe um CPF (11 dígitos) ou CNPJ (14 dígitos) válido.',
            ],
            default => [],
        };
    }

    public function nextStep(): void
    {
        $this->validate(
            $this->rulesForStep($this->currentStep),
            $this->messagesForStep($this->currentStep),
        );
        $this->currentStep++;
    }

    public function prevStep(): void
    {
        $this->currentStep = max(1, $this->currentStep - 1);
    }

    public function submit(): void
    {
        // Conta já criada neste navegador: só falta pagar.
        if ($this->pendingCompany()) {
            $this->dispatch('open-card-modal');

            return;
        }

        // submit() é chamável direto por /livewire/update, sem passar pelos
        // nextStep(): revalida todos os passos (inclusive slug, e-mail e senha)
        // antes de chamar o Asaas e volta a tela para o passo com erro.
        foreach ([1, 2, 3, 4] as $step) {
            try {
                $this->validate($this->rulesForStep($step), $this->messagesForStep($step));
            } catch (ValidationException $e) {
                $this->currentStep = $step;

                throw $e;
            }
        }

        $rateLimitKey = 'onboarding-submit:'.request()->ip();

        if (RateLimiter::tooManyAttempts($rateLimitKey, self::SUBMIT_MAX_ATTEMPTS)) {
            $this->errorMessage = 'Muitas tentativas de cadastro em pouco tempo. Aguarde e tente novamente mais tarde.';

            return;
        }

        RateLimiter::hit($rateLimitKey, self::SUBMIT_DECAY_SECONDS);

        $this->submitting = true;
        $this->errorMessage = null;

        try {
            $dto = new OnboardingDTO(
                companyName: $this->companyName,
                slug: $this->slug,
                plan: $this->plan,
                asaasCpfCnpj: $this->asaasCpfCnpj,
                branchName: $this->branchName,
                branchPhone: $this->branchPhone,
                userName: $this->userName,
                userEmail: $this->userEmail,
                userPassword: $this->userPassword,
                paymentMethod: $this->paymentMethod,
                marketingOptIn: $this->marketingOptIn,
                termsAccepted: $this->termsAccepted && Plan::tryFrom($this->plan) !== Plan::Free,
            );

            $company = app(OnboardingService::class)->handle($dto);

            // Free plan: activated immediately, no payment required
            if (Plan::tryFrom($this->plan) === Plan::Free) {
                $this->submitting = false;
                $this->signIn($company);

                return;
            }

            // Paid plans: wait for setup fee payment
            if ($this->paymentMethod === 'CREDIT_CARD') {
                $this->pendingCompanyId = $company->id;
                session()->put(self::SESSION_PENDING_COMPANY, $company->id);
                $this->cardCpfCnpj = $this->asaasCpfCnpj;
                $this->submitting = false;
                $this->dispatch('open-card-modal');

                return;
            }

            $this->redirectRoute('login');
        } catch (\Throwable $e) {
            $this->submitting = false;
            $this->errorMessage = 'Ocorreu um erro ao criar sua conta. Por favor, tente novamente.';
            Log::error('Onboarding falhou', ['error' => $e->getMessage()]);
        }
    }

    public function mount(): void
    {
        // Recarregou a página ou fechou o formulário do cartão antes de pagar: volta
        // direto ao pagamento em vez de mandar refazer o cadastro ("endereço já em uso").
        $this->pendingCompanyId = (int) session(self::SESSION_PENDING_COMPANY) ?: null;
        $company = $this->pendingCompany();

        if (! $company) {
            $this->pendingCompanyId = null;

            return;
        }

        $this->currentStep = 4;
        $this->plan = $company->plan->value;
        $this->slug = $company->slug;
        $document = (string) $company->owner_cpf_cnpj;
        $this->cardCpfCnpj = strlen($document) === 14 ? $this->formatCnpj($document) : $this->formatCpf($document);
        $this->userEmail = (string) $company->users()->value('email');
    }

    /** Descarta o pagamento pendente deste navegador para cadastrar outra empresa. */
    public function startOver(): void
    {
        session()->forget(self::SESSION_PENDING_COMPANY);
        $this->redirectRoute('register.create');
    }

    protected function activationCompany(): ?Company
    {
        return $this->pendingCompany();
    }

    protected function activationUnavailableMessage(): string
    {
        return 'Não foi possível continuar o pagamento. Entre na sua conta e pague em Assinatura.';
    }

    protected function afterActivation(Company $company): void
    {
        session()->forget(self::SESSION_PENDING_COMPANY);
        $this->signIn($company);
    }

    /** Quem acabou de criar a conta entra direto: o guia de primeiros passos abre no Dashboard. */
    private function signIn(Company $company): void
    {
        $admin = $company->users()->wherePivot('role', 'company_admin')->first();

        if (! $admin) {
            $this->redirectRoute('login');

            return;
        }

        Auth::login($admin);
        session()->regenerate();
        $this->redirectRoute('admin.dashboard');
    }

    /**
     * Empresa que este navegador acabou de criar e que ainda espera a taxa de
     * ativação. O id precisa bater com o da sessão (gravado em submit()) e a
     * empresa precisa seguir PENDING_PAYMENT sem taxa paga: nunca reativa nem
     * troca a assinatura de empresa BLOCKED/ACTIVE.
     */
    private function pendingCompany(): ?Company
    {
        $companyId = $this->pendingCompanyId;

        if (! $companyId || (int) session(self::SESSION_PENDING_COMPANY) !== $companyId) {
            return null;
        }

        return Company::query()
            ->whereKey($companyId)
            ->where('status', 'PENDING_PAYMENT')
            ->whereNull('setup_fee_paid_at')
            ->first();
    }

    public function render()
    {
        return view('livewire.onboarding.register-form')
            ->layout('layouts.auth');
    }
}
