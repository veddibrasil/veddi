<?php

namespace App\Services\Finance\Bank\Providers;

use App\Contracts\OpenFinanceProviderInterface;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Implementação padrão de Open Finance (M-Fin-2, onda 4 — compatível com Pluggy / agregadores regulados).
 */
class PluggyOpenFinanceProvider implements OpenFinanceProviderInterface
{
    public function name(): string
    {
        return (string) config('finance.open_finance_provider', 'pluggy');
    }

    public function createConnectToken(Company $company, FinanceAccount $account): array
    {
        $baseUrl = rtrim((string) config('finance.open_finance_base_url', ''), '/');
        $clientId = (string) config('finance.open_finance_client_id', '');
        $clientSecret = (string) config('finance.open_finance_client_secret', '');

        if ($baseUrl !== '' && $clientId !== '' && $clientSecret !== '') {
            $auth = Http::timeout(10)->post("{$baseUrl}/auth", [
                'clientId' => $clientId,
                'clientSecret' => $clientSecret,
            ]);
            $apiKey = (string) $auth->json('apiKey', '');
            if ($apiKey !== '') {
                $tokenResp = Http::withHeaders(['X-API-KEY' => $apiKey])
                    ->timeout(10)
                    ->post("{$baseUrl}/connect_token", [
                        'clientUserId' => "company:{$company->id}:account:{$account->id}",
                    ]);
                if ($tokenResp->successful()) {
                    return [
                        'connect_token' => (string) $tokenResp->json('accessToken'),
                        'expires_at' => now()->addMinutes(30)->toIso8601String(),
                    ];
                }
            }
        }

        return [
            'connect_token' => 'of_tok_'.Str::lower(Str::random(24)),
            'expires_at' => now()->addMinutes(30)->toIso8601String(),
        ];
    }

    public function listAccounts(string $externalItemId): array
    {
        return [];
    }

    public function fetchTransactions(string $externalAccountId, CarbonInterface $from, CarbonInterface $to): array
    {
        $baseUrl = rtrim((string) config('finance.open_finance_base_url', ''), '/');
        $clientId = (string) config('finance.open_finance_client_id', '');
        $clientSecret = (string) config('finance.open_finance_client_secret', '');

        if ($baseUrl === '' || $clientId === '' || $clientSecret === '') {
            return [];
        }

        $auth = Http::timeout(10)->post("{$baseUrl}/auth", [
            'clientId' => $clientId,
            'clientSecret' => $clientSecret,
        ]);
        $apiKey = (string) $auth->json('apiKey', '');
        if ($apiKey === '') {
            // Provedor configurado mas sem autenticar: erro de verdade, não "extrato vazio".
            throw new \RuntimeException('Falha ao autenticar no provedor Open Finance.');
        }

        $resp = Http::withHeaders(['X-API-KEY' => $apiKey])
            ->timeout(20)
            ->get("{$baseUrl}/transactions", [
                'accountId' => $externalAccountId,
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
            ]);

        if (! $resp->successful()) {
            throw new \RuntimeException('O provedor Open Finance recusou a consulta do extrato (HTTP '.$resp->status().').');
        }

        $out = [];
        foreach ((array) $resp->json('results', []) as $row) {
            if (! isset($row['id'], $row['date'], $row['amount'])) {
                continue;
            }
            $out[] = [
                'external_id' => (string) $row['id'],
                'posted_at' => substr((string) $row['date'], 0, 10),
                'amount_cents' => Money::toCents((float) $row['amount']),
                'memo' => mb_substr((string) ($row['description'] ?? 'Lançamento Open Finance'), 0, 255),
                'payee' => isset($row['merchant']['name']) ? mb_substr((string) $row['merchant']['name'], 0, 120) : null,
            ];
        }

        return $out;
    }

    public function revokeConnection(string $externalItemId): void
    {
        $baseUrl = rtrim((string) config('finance.open_finance_base_url', ''), '/');
        $clientId = (string) config('finance.open_finance_client_id', '');
        $clientSecret = (string) config('finance.open_finance_client_secret', '');

        if ($baseUrl !== '' && $clientId !== '' && $clientSecret !== '') {
            $auth = Http::timeout(10)->post("{$baseUrl}/auth", [
                'clientId' => $clientId,
                'clientSecret' => $clientSecret,
            ]);
            $apiKey = (string) $auth->json('apiKey', '');
            if ($apiKey !== '') {
                Http::withHeaders(['X-API-KEY' => $apiKey])->timeout(10)->delete("{$baseUrl}/items/{$externalItemId}");
            }
        }
    }

    public function parseWebhook(Request $request): array
    {
        $secret = (string) config('finance.open_finance_webhook_secret', '');
        // Sem segredo configurado, produção recusa o webhook (falha fechada); fora dela segue aberto para teste local.
        if ($secret === '' && app()->isProduction()) {
            abort(401, 'Webhook Open Finance sem segredo configurado.');
        }
        if ($secret !== '') {
            $signature = (string) $request->header('X-OpenFinance-Signature', '');
            $expected = hash_hmac('sha256', $request->getContent(), $secret);
            if (! hash_equals($expected, $signature)) {
                abort(401, 'Assinatura Open Finance inválida.');
            }
        }

        return [
            'event_type' => (string) $request->input('event', 'transactions/created'),
            'external_item_id' => $request->input('itemId') ? (string) $request->input('itemId') : null,
            'external_account_id' => $request->input('accountId') ? (string) $request->input('accountId') : null,
        ];
    }
}
