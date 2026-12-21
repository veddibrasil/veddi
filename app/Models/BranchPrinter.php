<?php

namespace App\Models;

use App\Support\Printing\ThermalWriter;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BranchPrinter extends Model
{
    public const STATIONS = ['geral', 'cozinha', 'bar', 'entrega'];

    public const CONNECTION_TYPES = ['network', 'usb'];

    /** Colunas por linha aceitas no ajuste da impressora (Font A); o padrão vem da largura da bobina. */
    public const COLUMN_OPTIONS = [30, 32, 36, 40, 42, 44, 48];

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
        'columns',
        'auto_print',
        'print_direct_sales',
        'print_fiscal_note',
        'active',
    ];

    /** Padrão do banco também no objeto novo, antes de recarregar. */
    protected $attributes = [
        'print_direct_sales' => true,
    ];

    protected $casts = [
        'port' => 'integer',
        'paper_width' => 'integer',
        'columns' => 'integer',
        'auto_print' => 'boolean',
        'print_direct_sales' => 'boolean',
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

    /** Caracteres por linha deste cupom: o ajuste do modelo ou, sem ele, o padrão da bobina. */
    public function receiptColumns(): int
    {
        return ThermalWriter::columnsFor((int) $this->paper_width, $this->columns);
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
