<?php

namespace App\Services\Crm;

use App\Models\Customer;
use App\Models\CustomerEmailSuppression;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Consentimento de e-mail marketing do cliente final (LGPD), sempre por empresa.
 *
 * - opt-in guarda data e origem (manual pelo painel, chat, resubscribe pelo link);
 * - opt-out grava a data e põe o e-mail na lista de descadastro da empresa;
 * - quem se descadastrou pelo link só volta pelo próprio link (o painel não sobrescreve);
 * - bounce/reclamação nunca volta sozinho.
 */
class CustomerConsentService
{
    public const SOURCES = ['manual', 'chat', 'resubscribe'];

    public function optIn(Customer $customer, string $source): void
    {
        if (! in_array($source, self::SOURCES, true)) {
            throw new RuntimeException('Origem de consentimento inválida.');
        }

        $email = CustomerEmailSuppression::normalize((string) $customer->email);

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Cliente sem e-mail válido.');
        }

        DB::transaction(function () use ($customer, $source, $email) {
            $suppression = CustomerEmailSuppression::query()
                ->where('company_id', $customer->company_id)
                ->where('email', $email)
                ->lockForUpdate()
                ->first();

            if ($suppression) {
                $canClear = ($source === 'resubscribe' && $suppression->reason === 'unsubscribe')
                    || ($source === 'manual' && $suppression->reason === 'manual');

                if (! $canClear) {
                    throw new RuntimeException($suppression->reason === 'unsubscribe'
                        ? 'O cliente pediu para sair. Só ele pode voltar, pelo link do último e-mail.'
                        : 'Este e-mail foi bloqueado por falha de entrega ou reclamação.');
                }

                $suppression->delete();
            }

            Customer::withoutGlobalScopes()->whereKey($customer->id)->update([
                'email_marketing_opt_in_at' => now(),
                'email_marketing_opt_out_at' => null,
                'email_marketing_opt_in_source' => $source,
            ]);
        });

        $customer->refresh();
    }

    public function optOut(Customer $customer, string $reason = 'unsubscribe'): void
    {
        $email = CustomerEmailSuppression::normalize((string) $customer->email);

        DB::transaction(function () use ($customer, $reason, $email) {
            if ($email !== '') {
                DB::table('customer_email_suppressions')->insertOrIgnore([
                    'company_id' => $customer->company_id,
                    'email' => $email,
                    'reason' => $reason,
                    'created_at' => now(),
                ]);
            }

            Customer::withoutGlobalScopes()
                ->whereKey($customer->id)
                ->whereNull('email_marketing_opt_out_at')
                ->update(['email_marketing_opt_out_at' => now()]);
        });

        $customer->refresh();
    }

    public function isSuppressed(Customer $customer): bool
    {
        return $this->suppressionReason($customer) !== null;
    }

    public function suppressionReason(Customer $customer): ?string
    {
        $email = CustomerEmailSuppression::normalize((string) $customer->email);

        if ($email === '') {
            return null;
        }

        return CustomerEmailSuppression::query()
            ->where('company_id', $customer->company_id)
            ->where('email', $email)
            ->value('reason');
    }
}
