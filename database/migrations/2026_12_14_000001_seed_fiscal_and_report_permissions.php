<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Permissões que só existiam no PermissionSeeder: ambiente atualizado só com `migrate`
     * deixava o administrador sem acesso às telas fiscais, ao relatório e à conciliação.
     */
    public function up(): void
    {
        $now = now();

        $permissions = [
            'orders.report' => ['group' => 'orders', 'label' => 'Ver relatórios', 'roles' => ['company_admin', 'branch_manager']],
            'pdv.card_terminal_reconcile' => ['group' => 'pdv', 'label' => 'Conciliar cobranças da maquininha integrada', 'roles' => ['company_admin']],
            'fiscal.view' => ['group' => 'fiscal', 'label' => 'Visualizar notas fiscais', 'roles' => ['company_admin', 'branch_manager']],
            'fiscal.issue' => ['group' => 'fiscal', 'label' => 'Emitir/cancelar notas fiscais', 'roles' => ['company_admin']],
            'fiscal.settings' => ['group' => 'fiscal', 'label' => 'Configurações fiscais', 'roles' => ['company_admin']],
        ];

        foreach ($permissions as $name => $permission) {
            // Já existe: o seeder rodou neste ambiente e os papéis podem ter sido ajustados depois.
            if (DB::table('permissions')->where('name', $name)->exists()) {
                continue;
            }

            $permissionId = DB::table('permissions')->insertGetId([
                'name' => $name,
                'group' => $permission['group'],
                'label' => $permission['label'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $roleIds = DB::table('roles')->whereIn('slug', $permission['roles'])->whereNull('company_id')->pluck('id');

            foreach ($roleIds as $roleId) {
                DB::table('role_permissions')->updateOrInsert(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        // Sem volta: não há como saber se a permissão veio daqui ou do seeder.
    }
};
