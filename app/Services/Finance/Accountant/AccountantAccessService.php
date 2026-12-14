<?php

namespace App\Services\Finance\Accountant;

use App\Exceptions\Finance\FinanceException;
use App\Mail\AccountantInvitation;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Services\Company\UserDeletionService;
use App\Services\Company\UserPermissionService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Acesso do contador ao financeiro (docs/plano-modulo-financeiro.md §11): convite por e-mail, lista de quem
 * recebe o pacote e remoção do acesso.
 *
 * "Contador" é o papel de sistema `contador` ou um tipo criado pela empresa com a permissão finance.export
 * (escritório que também confere notas, por exemplo). O admin da empresa nunca entra nessa lista.
 *
 * O convite não manda senha: o e-mail leva um link de definição de senha (o mesmo do "esqueci a senha").
 */
class AccountantAccessService
{
    public const STATUS_CREATED = 'created';

    public const STATUS_LINKED = 'linked';

    public const STATUS_RESENT = 'resent';

    /**
     * Convida (ou reenvia o convite). Uma empresa por login: e-mail de outra empresa ou do super admin é recusado
     * com mensagem única, para não revelar quais e-mails existem na plataforma.
     *
     * @return array{status:string, user:User}
     */
    public function invite(Company $company, string $name, string $email): array
    {
        $email = Str::lower(trim($email));
        $name = trim($name);

        [$status, $user] = DB::transaction(function () use ($company, $name, $email) {
            $user = User::query()->where('email', $email)->lockForUpdate()->first();

            if (! $user) {
                $user = User::create(['name' => $name !== '' ? $name : $email, 'email' => $email, 'password' => Hash::make(Str::password(32))]);
                $user->companies()->attach($company->id, ['role' => 'contador', 'branch_id' => null]);
                UserPermissionService::assignRolePermissions($user, $company, 'contador');

                return [self::STATUS_CREATED, $user];
            }

            $refused = $user->is_super_admin
                || $user->companies()->where('companies.id', '!=', $company->id)->exists();

            if ($refused) {
                throw new FinanceException('Não é possível convidar este e-mail. Peça ao contador um e-mail usado só para esta empresa.');
            }

            $role = $user->companies()->where('companies.id', $company->id)->first()?->pivot?->role;

            if ($role === null) {
                $user->companies()->attach($company->id, ['role' => 'contador', 'branch_id' => null]);
                UserPermissionService::assignRolePermissions($user, $company, 'contador');

                return [self::STATUS_LINKED, $user];
            }

            if (! $this->isAccountant($user, $company)) {
                throw new FinanceException('Este e-mail já é usuário da empresa com outro tipo. Troque o tipo em Usuários.');
            }

            return [self::STATUS_RESENT, $user];
        });

        $this->sendInvitation($user, $company);

        return ['status' => $status, 'user' => $user];
    }

    /** E-mail do convite com link de definição de senha. Falha de envio não desfaz o acesso (o admin reenvia). */
    private function sendInvitation(User $user, Company $company): void
    {
        try {
            Mail::to($user->email)->queue(new AccountantInvitation($user, $company, $this->invitationUrl($user)));
        } catch (\Throwable $e) {
            // Só o tipo do erro: e-mail do contador não vai para log.
            report($e);

            throw new FinanceException('Acesso liberado, mas o e-mail do convite não saiu. Tente reenviar.');
        }
    }

    /**
     * Link do convite: assinado, vale 7 dias e morre quando a senha muda (leva um pedaço do hash atual). Ao abrir,
     * gera o token de definição de senha na hora, porque o token do "esqueci a senha" vence em 60 minutos.
     */
    public function invitationUrl(User $user): string
    {
        return URL::temporarySignedRoute('finance.accountant.invite', now()->addDays(7), ['user' => $user->id, 'h' => $this->passwordFingerprint($user)]);
    }

    public function passwordFingerprint(User $user): string
    {
        return substr(hash_hmac('sha256', (string) $user->getAuthPassword(), (string) config('app.key')), 0, 24);
    }

    /** Remove o acesso de contador desta empresa (só de quem é contador; o resto se gerencia em Usuários). */
    public function revoke(Company $company, int $userId): void
    {
        $user = $this->accountants($company)->firstWhere('id', $userId);

        if (! $user) {
            throw new FinanceException('Contador não encontrado nesta empresa.');
        }

        UserDeletionService::removeFromCompany($user, $company);
    }

    /** @return Collection<int, User> */
    public function accountants(Company $company): Collection
    {
        $customSlugs = $this->customAccountantSlugs($company);

        return User::query()
            ->where('is_super_admin', false)
            ->whereHas('companies', fn ($q) => $q->where('companies.id', $company->id)
                ->whereIn('company_user.role', array_merge(['contador'], $customSlugs)))
            ->orderBy('name')
            ->get(['id', 'name', 'email']);
    }

    public function isAccountant(User $user, Company $company): bool
    {
        $role = $user->roleForCompany($company);

        return $role === 'contador' || ($role !== null && in_array($role, $this->customAccountantSlugs($company), true));
    }

    /**
     * Tipos criados pela empresa que exportam o pacote do contador.
     *
     * @return list<string>
     */
    private function customAccountantSlugs(Company $company): array
    {
        return Role::query()
            ->where('company_id', $company->id)->where('is_system', false)
            ->whereHas('permissions', fn ($q) => $q->where('name', 'finance.export'))
            ->pluck('slug')->all();
    }
}
