<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Descadastro/bounce do e-mail de um cliente, por empresa (nunca vale para outra empresa). */
class CustomerEmailSuppression extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['company_id', 'email', 'reason'];

    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
