<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Cliente da Maquininha Integrada no ConnectTEF: um por CNPJ/CPF dono das máquinas.
 * O código de ativação da Smart POS é cifrado e só existe logo após o cadastro.
 */
class CardTerminalCustomer extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'branch_id',
        'provider',
        'document',
        'request_identifier',
        'activation_code',
        'active',
    ];

    protected $casts = [
        'active' => 'boolean',
        'activation_code' => 'encrypted',
    ];

    /** @var array<int, string> */
    protected $hidden = ['activation_code'];

    public function terminals(): HasMany
    {
        return $this->hasMany(PaymentTerminal::class, 'card_terminal_customer_id');
    }
}
