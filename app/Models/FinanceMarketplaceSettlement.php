<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** Módulo financeiro (F7): repasse real de um pedido de marketplace e a diferença contra a taxa prevista. */
class FinanceMarketplaceSettlement extends Model
{
    use BelongsToCompany;

    public const STATUS_MATCHED = 'matched';

    public const STATUS_ADJUSTED = 'adjusted';

    public const STATUS_UNMATCHED = 'unmatched';

    protected $table = 'finance_marketplace_settlements';

    protected $fillable = [
        'company_id', 'channel', 'ref', 'csv_row_hash', 'order_ref', 'order_id', 'source', 'gross', 'commission', 'net', 'expected_fee',
        'difference', 'status', 'reason', 'entry_id', 'adjustment_entry_id', 'user_id',
    ];

    protected $casts = [
        'gross' => 'decimal:2', 'commission' => 'decimal:2', 'net' => 'decimal:2',
        'expected_fee' => 'decimal:2', 'difference' => 'decimal:2',
    ];
}
