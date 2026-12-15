<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BranchPrinter extends Model
{
    public const STATIONS = ['geral', 'cozinha', 'bar', 'entrega'];

    public const CONNECTION_TYPES = ['network', 'usb'];

    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
        'station',
        'connection_type',
        'ip_address',
        'port',
        'printer_name',
        'paper_width',
        'auto_print',
        'print_fiscal_note',
        'active',
    ];

    protected $casts = [
        'port' => 'integer',
        'paper_width' => 'integer',
        'auto_print' => 'boolean',
        'print_fiscal_note' => 'boolean',
        'active' => 'boolean',
    ];

    /**
     * Nome da impressora USB no sistema operacional. Espaço sobrando nas pontas fazia o QZ Tray
     * não achar o nome exato e usar outra impressora cujo nome começa igual.
     */
    protected function printerName(): Attribute
    {
        return Attribute::set(fn (?string $value) => self::trimmedOrNull($value));
    }

    protected function name(): Attribute
    {
        return Attribute::set(fn (?string $value) => self::trimmedOrNull($value));
    }

    private static function trimmedOrNull(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
