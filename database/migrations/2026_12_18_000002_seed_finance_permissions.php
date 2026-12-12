<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Permissões do módulo financeiro e papel de sistema "Contador" (só leitura do financeiro e
 * do fiscal). docs/plano-modulo-financeiro.md §11.3 e §13.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'finance.view' => ['label' => 'Visualizar financeiro', 'roles' => ['company_admin', 'branch_manager', 'contador']],
        'finance.manage' => ['label' => 'Lançar contas a pagar/receber e contas financeiras', 'roles' => ['company_admin', 'branch_manager']],
        'finance.settle' => ['label' => 'Baixar contas (pagar/receber)', 'roles' => ['company_admin', 'branch_manager']],
        'finance.reconcile' => ['label' => 'Conciliar extrato bancário', 'roles' => ['company_admin', 'branch_manager']],
        'finance.reports' => ['label' => 'Ver DRE, fluxo de caixa e relatórios financeiros', 'roles' => ['company_admin', 'branch_manager', 'contador']],
        'finance.export' => ['label' => 'Exportar pacote do contador', 'roles' => ['company_admin', 'contador']],
        'finance.settings' => ['label' => 'Configurar financeiro, impostos e fechamento de mês', 'roles' => ['company_admin']],
    ];

    public function up(): void
    {
        $now = now();

        if (! DB::table('roles')->where('slug', 'contador')->whereNull('company_id')->exists()) {
            DB::table('roles')->insert([
                'name' => 'Contador',
                'slug' => 'contador',
                'company_id' => null,
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // O contador também consulta as notas fiscais.
        $grants = self::PERMISSIONS;
        $fiscalView = DB::table('permissions')->where('name', 'fiscal.view')->value('id');

        foreach ($grants as $name => $permission) {
            $permissionId = DB::table('permissions')->where('name', $name)->value('id');

            if (! $permissionId) {
                $permissionId = DB::table('permissions')->insertGetId([
                    'name' => $name,
                    'group' => 'finance',
                    'label' => $permission['label'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $roleIds = DB::table('roles')->whereIn('slug', $permission['roles'])->whereNull('company_id')->pluck('id');

            foreach ($roleIds as $roleId) {
                DB::table('role_permissions')->updateOrInsert(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }

        if ($fiscalView) {
            $contadorId = DB::table('roles')->where('slug', 'contador')->whereNull('company_id')->value('id');
            DB::table('role_permissions')->updateOrInsert(['role_id' => $contadorId, 'permission_id' => $fiscalView]);
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->pluck('id');
        DB::table('role_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        DB::table('roles')->where('slug', 'contador')->whereNull('company_id')->delete();
    }
};
