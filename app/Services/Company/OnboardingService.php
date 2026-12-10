<?php

namespace App\Services\Company;

use App\Contracts\AsaasServiceInterface;
use App\DTOs\AsaasCustomerDTO;
use App\DTOs\OnboardingDTO;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class OnboardingService
{
    public function __construct(
        private AsaasServiceInterface $asaasService,
        private CompanyService $companyService,
    ) {}

    /**
     * Handle the full onboarding flow atomically:
     * Company + Branch + User + Asaas customer.
     *
     * Every plan starts on a free trial (config plans.trial_days), already active and with nothing
     * charged. Payment happens on the billing screen (ActivationPaymentService); when the trial
     * ends without it, companies:enforce-billing-status suspends the account.
     *
     * The Asaas customer creation is intentionally called BEFORE the DB
     * transaction to fail fast without holding an open connection during
     * a slow HTTP request.
     */
    public function handle(OnboardingDTO $dto): Company
    {
        // 1. Create Asaas customer (outside transaction — fail fast)
        $asaasCustomerId = $this->asaasService->createCustomer(new AsaasCustomerDTO(
            name: $dto->companyName,
            email: $dto->userEmail,
            cpfCnpj: $dto->asaasCpfCnpj,
        ));

        // 2. Create all DB records atomically (activated right below)
        $company = DB::transaction(function () use ($dto, $asaasCustomerId) {
            $company = Company::create([
                'name' => $dto->companyName,
                'slug' => $dto->slug,
                'plan' => $dto->plan,
                'status' => 'PENDING_PAYMENT',
                'active' => false,
                'asaas_customer_id' => $asaasCustomerId,
                'trial_ends_at' => now()->addDays((int) config('plans.trial_days', 7)),
                'order_prefix' => strtoupper(substr(preg_replace('/[^a-z0-9]/i', '', $dto->slug), 0, 3)) ?: 'ORD',
                'subscription_payment_method' => $dto->paymentMethod,
                'owner_cpf_cnpj' => preg_replace('/\D/', '', $dto->asaasCpfCnpj),
            ]);

            // Leva o administrador ao guia de configuração no primeiro acesso (Dashboard).
            $company->forceFill(['setup_state' => ['redirect' => true]])->save();

            // withoutGlobalScopes() prevents CompanyScope from filtering the create call,
            // since app('current.company') is null during onboarding.
            Branch::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'name' => $dto->branchName,
                'phone' => $dto->branchPhone,
                'address' => '',
                'city' => '',
                'active' => true,
                'requires_delivery_config' => true,
            ]);

            $user = User::create([
                'name' => $dto->userName,
                'email' => $dto->userEmail,
                'password' => Hash::make($dto->userPassword),
            ]);

            // Consentimento de e-mail marketing com data (LGPD); fora do fillable de propósito.
            if ($dto->marketingOptIn) {
                $user->forceFill(['marketing_opt_in_at' => now()])->save();
            }

            $company->users()->attach($user->id, [
                'role' => 'company_admin',
                'branch_id' => null,
            ]);

            UserPermissionService::assignRolePermissions($user, $company, 'company_admin');

            if ($dto->termsAccepted) {
                $company->forceFill([
                    'terms_accepted_at' => now(),
                    'terms_accepted_by_user_id' => $user->id,
                    'terms_version' => now()->format('Y-m-d'),
                ])->save();
            }

            return $company;
        });

        // 3. Trial starts now: activate() also sends the welcome e-mail and opens the Vindi account.
        $this->companyService->activate($company);

        Log::channel('payments')->info('Onboarding concluído — teste grátis iniciado', [
            'company_id' => $company->id,
            'plan' => $dto->plan,
        ]);

        return $company;
    }
}
