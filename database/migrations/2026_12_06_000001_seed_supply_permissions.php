<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        $perms = [
            'supplies.view' => 'Ver estoque de insumos',
            'supplies.manage' => 'Cadastrar e editar itens, fichas e regras de embalagem',
            'supplies.receive' => 'Lançar entradas de compra',
            'supplies.count' => 'Realizar contagens',
            'supplies.loss' => 'Lançar perdas e uso interno',
            'suppliers.manage' => 'Cadastrar e editar fornecedores',
        ];

        foreach ($perms as $name => $label) {
            DB::table('permissions')->updateOrInsert(
                ['name' => $name],
                ['group' => 'supplies', 'label' => $label, 'created_at' => $now, 'updated_at' => $now]
            );
        }

        $allPerms = array_keys($perms);
        $opPerms = ['supplies.view', 'supplies.count', 'supplies.loss'];
        $viewPerms = ['supplies.view'];

        $map = [
            'company_admin' => $allPerms,
            'branch_manager' => $allPerms,
            'cozinha' => $opPerms,
            'bar' => $opPerms,
            'caixa' => $viewPerms,
        ];

        foreach ($map as $slug => $names) {
            $roleId = DB::table('roles')->where('slug', $slug)->whereNull('company_id')->value('id');
            if (! $roleId) {
                continue;
            }
            foreach ($names as $name) {
                $permId = DB::table('permissions')->where('name', $name)->value('id');
                if ($permId) {
                    DB::table('role_permissions')->updateOrInsert(
                        ['role_id' => $roleId, 'permission_id' => $permId]
                    );
                }
            }
        }
    }

    public function down(): void
    {
        $perms = [
            'supplies.view', 'supplies.manage', 'supplies.receive',
            'supplies.count', 'supplies.loss', 'suppliers.manage',
        ];

        $permIds = DB::table('permissions')->whereIn('name', $perms)->pluck('id');

        if ($permIds->isNotEmpty()) {
            DB::table('role_permissions')->whereIn('permission_id', $permIds)->delete();
            DB::table('permissions')->whereIn('id', $permIds)->delete();
        }
    }
};
