<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Permission extends Model
{
    protected $fillable = ['name', 'group', 'label'];

    private const GROUP_LABELS = [
        'branches' => 'Filiais',
        'categories' => 'Categorias',
        'company' => 'Empresa',
        'coupons' => 'Cupons',
        'crm' => 'Clientes (CRM)',
        'fiscal' => 'Fiscal',
        'orders' => 'Pedidos',
        'pdv' => 'PDV',
        'products' => 'Produtos',
        'roles' => 'Tipos de usuário',
        'stock' => 'Estoque',
        'supplies' => 'Estoque Geral',
        'users' => 'Usuários',
    ];

    public static function groupLabel(string $group): string
    {
        return self::GROUP_LABELS[$group] ?? ucfirst($group);
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_permissions');
    }
}
