<?php

namespace App\DTOs;

readonly class OnboardingDTO
{
    public function __construct(
        public string $companyName,
        public string $slug,
        public string $plan,
        public string $asaasCpfCnpj,
        public string $branchName,
        public string $branchPhone,
        public string $userName,
        public string $userEmail,
        public string $userPassword,
        public string $paymentMethod = 'PIX',
        public bool $marketingOptIn = false,
        public bool $termsAccepted = false,
        /** @var list<string> */
        public array $selectedModules = [],
        public int $cardTerminals = 0,
        /** @var list<array{name: string, phone?: string, modules?: list<string>, terminals?: int}> */
        public array $extraBranches = [],
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            companyName: $data['company_name'],
            slug: $data['slug'],
            plan: $data['plan'],
            asaasCpfCnpj: $data['asaas_cpf_cnpj'],
            branchName: $data['branch_name'],
            branchPhone: $data['branch_phone'],
            userName: $data['user_name'],
            userEmail: $data['user_email'],
            userPassword: $data['user_password'],
            paymentMethod: $data['payment_method'] ?? 'PIX',
            marketingOptIn: (bool) ($data['marketing_opt_in'] ?? false),
            termsAccepted: (bool) ($data['terms_accepted'] ?? false),
            selectedModules: array_values(array_filter((array) ($data['selected_modules'] ?? []), 'is_string')),
            cardTerminals: max(0, (int) ($data['card_terminals'] ?? 0)),
            extraBranches: array_values(array_filter((array) ($data['extra_branches'] ?? []), 'is_array')),
        );
    }
}
