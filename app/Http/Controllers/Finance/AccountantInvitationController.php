<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Finance\Accountant\AccountantAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;

/**
 * Link do convite do contador (AccountantAccessService::invitationUrl): assinado, 7 dias, morre quando a senha
 * muda. Gera o token de definição de senha na hora e manda para a tela padrão do Fortify.
 */
class AccountantInvitationController extends Controller
{
    public function __invoke(Request $request, int $user, AccountantAccessService $access)
    {
        abort_unless($request->hasValidSignature(), 403);

        $account = User::query()->where('is_super_admin', false)->find($user);

        if (! $account || ! hash_equals($access->passwordFingerprint($account), (string) $request->query('h'))) {
            return redirect()->route('login')->with('status', 'Este convite já foi usado ou não vale mais. Entre com sua senha ou use "Esqueci minha senha".');
        }

        // Outra pessoa logada no mesmo navegador: sai antes, para a senha nova não cair na sessão errada.
        if (Auth::check() && Auth::id() !== $account->id) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        $token = Password::broker()->createToken($account);

        return redirect()->route('password.reset', ['token' => $token, 'email' => $account->email]);
    }
}
