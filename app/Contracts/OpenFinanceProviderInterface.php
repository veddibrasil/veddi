<?php

namespace App\Contracts;

use App\Models\Company;
use App\Models\FinanceAccount;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;

interface OpenFinanceProviderInterface
{
    public function name(): string;

    /** @return array{connect_token: string, expires_at: ?string} */
    public function createConnectToken(Company $company, FinanceAccount $account): array;

    /** @return list<array{external_account_id: string, name: string, number: ?string}> */
    public function listAccounts(string $externalItemId): array;

    /**
     * @return list<array{external_id: string, posted_at: string, amount_cents: int, memo: string, payee: ?string}>
     */
    public function fetchTransactions(string $externalAccountId, CarbonInterface $from, CarbonInterface $to): array;

    public function revokeConnection(string $externalItemId): void;

    /** @return array{event_type: string, external_item_id: ?string, external_account_id: ?string} */
    public function parseWebhook(Request $request): array;
}
