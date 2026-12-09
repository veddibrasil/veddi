<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessFocusReceivedNfeJob;
use App\Models\Company;
use App\Models\CompanyFiscalConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class FocusReceivedNfeWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->json()->all();
        $cnpj = preg_replace('/\D/', '', (string) ($data['cnpj_destinatario'] ?? $data['cnpj'] ?? ''));
        $accessKey = preg_replace('/\D/', '', (string) ($data['chave_nfe'] ?? $data['chave'] ?? ''));
        $token = (string) $request->header('x-focus-nfe-token', '');

        $configs = $cnpj !== ''
            ? CompanyFiscalConfig::withoutGlobalScopes()
                ->whereNotNull('issuer_cnpj')
                ->get()
                ->filter(fn (CompanyFiscalConfig $cfg) => preg_replace('/\D/', '', (string) $cfg->issuer_cnpj) === $cnpj)
            : collect();

        $matchedConfig = $configs->first(function (CompanyFiscalConfig $cfg) use ($token): bool {
            $expected = $cfg->resolveWebhookToken();

            return filled($expected) && hash_equals((string) $expected, $token);
        });

        // Quando o CNPJ não existe no banco, valida contra o token global só para não vazar existência de CNPJ.
        if (! $matchedConfig) {
            $globalExpected = (string) config('fiscal.focus_nfe.webhook_token', '');
            if ($configs->isNotEmpty() || $globalExpected === '' || ! hash_equals($globalExpected, $token)) {
                Log::channel('stock')->warning('Focus NFe MD-e webhook: token inválido', [
                    'ip' => $request->ip(),
                ]);

                return response()->json(['error' => 'Unauthorized'], 401);
            }

            return response()->json(['status' => 'ignored']);
        }

        if (strlen($accessKey) !== 44) {
            return response()->json(['error' => 'Invalid chave_nfe'], 422);
        }

        $company = Company::withoutGlobalScopes()->find($matchedConfig->company_id);

        if (! $matchedConfig->received_nfe_enabled || ! $company?->canUseSupplyStock() || ! $company->stock_module_enabled) {
            return response()->json(['status' => 'ignored']);
        }

        ProcessFocusReceivedNfeJob::dispatch($matchedConfig->id, $data);

        Log::channel('stock')->info('Focus NFe MD-e webhook enfileirado', [
            'company_id' => $matchedConfig->company_id,
            'fiscal_config_id' => $matchedConfig->id,
        ]);

        return response()->json(['status' => 'ok']);
    }
}
