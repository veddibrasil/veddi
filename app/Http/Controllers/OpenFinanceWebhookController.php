<?php

namespace App\Http\Controllers;

use App\Contracts\OpenFinanceProviderInterface;
use App\Jobs\SyncOpenFinanceTransactionsJob;
use App\Models\BankOpenFinanceConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OpenFinanceWebhookController extends Controller
{
    public function __invoke(string $provider, Request $request, OpenFinanceProviderInterface $openFinance): JsonResponse
    {
        if (! config('finance.open_finance_enabled', false)) {
            return response()->json(['status' => 'disabled'], 200);
        }

        $parsed = $openFinance->parseWebhook($request);

        // Sem identificador de conta nem de item o evento não aponta para ninguém: nunca sincroniza "todas".
        if (! $parsed['external_account_id'] && ! $parsed['external_item_id']) {
            return response()->json(['status' => 'ignored', 'matched' => 0], 200);
        }

        $connections = BankOpenFinanceConnection::withoutGlobalScopes()
            ->where('provider', $provider)
            ->when($parsed['external_account_id'], fn ($q, $id) => $q->where('external_account_id', $id))
            ->when(! $parsed['external_account_id'] && $parsed['external_item_id'], fn ($q) => $q->where('external_item_id', $parsed['external_item_id']))
            ->get();

        foreach ($connections as $conn) {
            SyncOpenFinanceTransactionsJob::dispatch($conn->id);
        }

        return response()->json(['status' => 'queued', 'matched' => $connections->count()], 200);
    }
}
