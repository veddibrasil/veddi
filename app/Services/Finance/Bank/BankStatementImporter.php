<?php

namespace App\Services\Finance\Bank;

use App\Exceptions\Finance\FinanceException;
use App\Models\BankStatementImport;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Importa extrato OFX/CSV para uma conta (docs/plano-modulo-financeiro.md §8.1-8.2).
 * Reimportar o mesmo arquivo não faz nada (`file_hash`); arquivos que se sobrepõem não duplicam linhas
 * (`unique(account_id, external_id)`). OFX de outra conta pede confirmação (`$force`).
 */
class BankStatementImporter
{
    public function __construct(
        private readonly OfxParser $ofx = new OfxParser,
        private readonly CsvStatementParser $csv = new CsvStatementParser,
    ) {}

    /**
     * @param  array|null  $csvMap  mapeamento de colunas do CSV (ver CsvStatementParser); sem ele usa o salvo na conta
     * @return array{status:'ok'|'duplicate_file'|'account_mismatch', lines:int, new_lines:int, import:?BankStatementImport, parsed_account:?array}
     */
    public function import(FinanceAccount $account, string $content, string $format, ?string $fileName = null, ?int $userId = null, bool $force = false, ?array $csvMap = null): array
    {
        $company = Company::withoutGlobalScopes()->findOrFail($account->company_id);
        if (! $company->hasFinanceModule()) {
            throw new FinanceException('O módulo Financeiro não está ativo para esta empresa.');
        }
        if ($account->type === 'cash') {
            throw new FinanceException('Caixa físico não tem extrato para importar.');
        }

        $format = strtolower($format);
        $hash = hash('sha256', $content);

        $dup = BankStatementImport::withoutGlobalScopes()->where('account_id', $account->id)->where('file_hash', $hash)->first();
        if ($dup) {
            return ['status' => 'duplicate_file', 'lines' => $dup->lines, 'new_lines' => 0, 'import' => $dup, 'parsed_account' => null];
        }

        $accountInfo = null;
        if ($format === 'ofx') {
            $parsed = $this->ofx->parse($content);
            $accountInfo = ['bank_id' => $parsed['bank_id'], 'branch_id' => $parsed['branch_id'], 'account_id' => $parsed['account_id']];

            if (! $force && ! OfxParser::sameAccount($parsed, $account->bank_code, $account->agency, $account->account_number)) {
                return ['status' => 'account_mismatch', 'lines' => count($parsed['lines']), 'new_lines' => 0, 'import' => null, 'parsed_account' => $accountInfo];
            }
        } elseif ($format === 'csv') {
            $map = $csvMap ?? (array) data_get($account->settings, 'csv_map');
            if (! isset($map['date'], $map['description']) || (! isset($map['amount']) && ! isset($map['credit']) && ! isset($map['debit']))) {
                throw new FinanceException('Informe quais colunas do CSV são data, descrição e valor.');
            }
            $parsed = $this->csv->parse($content, $map);
        } else {
            throw new FinanceException('Formato de extrato não suportado. Use OFX ou CSV.');
        }

        return DB::transaction(function () use ($account, $company, $format, $hash, $fileName, $userId, $parsed, $csvMap, $accountInfo) {
            $ids = array_column($parsed['lines'], 'external_id');
            $existing = $ids === [] ? [] : BankTransaction::withoutGlobalScopes()
                ->where('account_id', $account->id)->whereIn('external_id', $ids)->pluck('external_id')->flip()->all();

            $import = BankStatementImport::withoutGlobalScopes()->create([
                'company_id' => $company->id, 'account_id' => $account->id, 'format' => $format, 'file_hash' => $hash,
                'file_name' => $fileName !== null ? mb_substr($fileName, 0, 255) : null,
                'period_start' => $parsed['period_start'], 'period_end' => $parsed['period_end'],
                'lines' => count($parsed['lines']), 'new_lines' => 0, 'user_id' => $userId,
            ]);

            $new = 0;
            foreach (array_chunk(array_filter($parsed['lines'], fn ($l) => ! isset($existing[$l['external_id']])), 200) as $chunk) {
                $now = now();
                BankTransaction::withoutGlobalScopes()->insert(array_map(fn ($l) => [
                    'company_id' => $company->id, 'account_id' => $account->id, 'import_id' => $import->id,
                    'external_id' => $l['external_id'], 'posted_at' => $l['posted_at'], 'amount' => Money::toDecimal($l['amount']),
                    'memo' => $l['memo'], 'payee' => $l['payee'], 'check_number' => $l['check_number'],
                    'status' => 'unmatched', 'created_at' => $now, 'updated_at' => $now,
                ], $chunk));
                $new += count($chunk);
            }

            $import->update(['new_lines' => $new]);

            // Guarda o mapeamento de colunas do CSV: da próxima vez o lojista só escolhe o arquivo.
            if ($csvMap !== null) {
                $account->update(['settings' => array_merge((array) $account->settings, ['csv_map' => $csvMap])]);
            }

            return ['status' => 'ok', 'lines' => count($parsed['lines']), 'new_lines' => $new, 'import' => $import, 'parsed_account' => $accountInfo];
        });
    }
}
