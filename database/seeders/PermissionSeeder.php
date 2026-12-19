<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            // Pedidos
            ['name' => 'orders.view',   'group' => 'orders', 'label' => 'Visualizar pedidos'],
            ['name' => 'orders.update', 'group' => 'orders', 'label' => 'Atualizar status de pedidos'],
            ['name' => 'orders.report', 'group' => 'orders', 'label' => 'Visualizar relatório de pedidos'],

            // Produtos
            ['name' => 'products.view',   'group' => 'products', 'label' => 'Visualizar produtos'],
            ['name' => 'products.create', 'group' => 'products', 'label' => 'Criar produto'],
            ['name' => 'products.update', 'group' => 'products', 'label' => 'Editar produto'],
            ['name' => 'products.delete', 'group' => 'products', 'label' => 'Remover produto'],
            ['name' => 'products.pause',  'group' => 'products', 'label' => 'Pausar/retomar produto na filial'],

            // Categorias
            ['name' => 'categories.view',   'group' => 'categories', 'label' => 'Visualizar categorias'],
            ['name' => 'categories.create', 'group' => 'categories', 'label' => 'Criar categoria'],
            ['name' => 'categories.update', 'group' => 'categories', 'label' => 'Editar categoria'],
            ['name' => 'categories.delete', 'group' => 'categories', 'label' => 'Remover categoria'],

            // Filiais
            ['name' => 'branches.view',   'group' => 'branches', 'label' => 'Visualizar filiais'],
            ['name' => 'branches.create', 'group' => 'branches', 'label' => 'Criar filial'],
            ['name' => 'branches.update', 'group' => 'branches', 'label' => 'Editar filial'],
            ['name' => 'branches.delete', 'group' => 'branches', 'label' => 'Remover filial'],

            // Empresa
            ['name' => 'company.settings', 'group' => 'company', 'label' => 'Configurações da empresa'],

            // Usuários
            ['name' => 'users.view',   'group' => 'users', 'label' => 'Visualizar usuários'],
            ['name' => 'users.manage', 'group' => 'users', 'label' => 'Gerenciar usuários'],

            // Roles (tipos de usuário)
            ['name' => 'roles.manage', 'group' => 'roles', 'label' => 'Gerenciar tipos de usuário'],

            // Estoque
            ['name' => 'stock.view',   'group' => 'stock', 'label' => 'Visualizar estoque'],
            ['name' => 'stock.adjust', 'group' => 'stock', 'label' => 'Ajustar estoque manualmente'],
            ['name' => 'stock.toggle', 'group' => 'stock', 'label' => 'Habilitar/desabilitar rastreamento de estoque'],

            // Cupons
            ['name' => 'coupons.view',   'group' => 'coupons', 'label' => 'Visualizar cupons'],
            ['name' => 'coupons.create', 'group' => 'coupons', 'label' => 'Criar cupom'],
            ['name' => 'coupons.update', 'group' => 'coupons', 'label' => 'Editar cupom'],
            ['name' => 'coupons.delete', 'group' => 'coupons', 'label' => 'Remover cupom'],

            // PDV
            ['name' => 'pdv.operate', 'group' => 'pdv', 'label' => 'Operar terminal PDV'],
            ['name' => 'pdv.waiter_operate', 'group' => 'pdv', 'label' => 'Operar PDV (garçom — mesas e comandas)'],
            ['name' => 'pdv.sell', 'group' => 'pdv', 'label' => 'Venda direta no PDV (sem relatórios nem fechamento)'],
            ['name' => 'pdv.card_terminal_reconcile', 'group' => 'pdv', 'label' => 'Conciliar cobranças da maquininha integrada'],

            // Fiscal
            ['name' => 'fiscal.view',     'group' => 'fiscal', 'label' => 'Visualizar notas fiscais'],
            ['name' => 'fiscal.issue',    'group' => 'fiscal', 'label' => 'Emitir/cancelar notas fiscais'],
            ['name' => 'fiscal.settings', 'group' => 'fiscal', 'label' => 'Configurações fiscais'],

            // Estoque Geral (Insumos)
            ['name' => 'supplies.view',    'group' => 'supplies', 'label' => 'Visualizar estoque de insumos'],
            ['name' => 'supplies.manage',  'group' => 'supplies', 'label' => 'Gerenciar insumos, fichas e regras'],
            ['name' => 'supplies.receive', 'group' => 'supplies', 'label' => 'Registrar entradas de compra e NF-e'],
            ['name' => 'supplies.count',   'group' => 'supplies', 'label' => 'Realizar contagens de estoque'],
            ['name' => 'supplies.loss',    'group' => 'supplies', 'label' => 'Registrar perdas e uso interno'],
            ['name' => 'suppliers.manage', 'group' => 'supplies', 'label' => 'Gerenciar fornecedores'],

            // Financeiro
            ['name' => 'finance.view',      'group' => 'finance', 'label' => 'Visualizar financeiro'],
            ['name' => 'finance.manage',    'group' => 'finance', 'label' => 'Lançar contas a pagar/receber e contas financeiras'],
            ['name' => 'finance.settle',    'group' => 'finance', 'label' => 'Baixar contas (pagar/receber)'],
            ['name' => 'finance.reconcile', 'group' => 'finance', 'label' => 'Conciliar extrato bancário'],
            ['name' => 'finance.reports',   'group' => 'finance', 'label' => 'Ver DRE, fluxo de caixa e relatórios financeiros'],
            ['name' => 'finance.export',    'group' => 'finance', 'label' => 'Exportar pacote do contador'],
            ['name' => 'finance.settings',  'group' => 'finance', 'label' => 'Configurar financeiro, impostos e fechamento de mês'],

            // CRM (Onda 2, N1)
            ['name' => 'crm.view',      'group' => 'crm', 'label' => 'Ver clientes e segmentos do CRM'],
            ['name' => 'crm.manage',    'group' => 'crm', 'label' => 'Editar dados e consentimentos dos clientes no CRM'],
            ['name' => 'crm.campaigns', 'group' => 'crm', 'label' => 'Criar e enviar campanhas do CRM'],
        ];

        foreach ($permissions as $data) {
            Permission::firstOrCreate(['name' => $data['name']], $data);
        }

        $companyAdminPermissions = [
            'orders.view', 'orders.update', 'orders.report',
            'products.view', 'products.create', 'products.update', 'products.delete', 'products.pause',
            'categories.view', 'categories.create', 'categories.update', 'categories.delete',
            'branches.view', 'branches.create', 'branches.update', 'branches.delete',
            'company.settings',
            'users.view', 'users.manage',
            'roles.manage',
            'stock.view', 'stock.adjust', 'stock.toggle',
            'coupons.view', 'coupons.create', 'coupons.update', 'coupons.delete',
            'pdv.operate',
            'pdv.card_terminal_reconcile',
            'fiscal.view', 'fiscal.issue', 'fiscal.settings',
            'supplies.view', 'supplies.manage', 'supplies.receive', 'supplies.count', 'supplies.loss', 'suppliers.manage',
            'finance.view', 'finance.manage', 'finance.settle', 'finance.reconcile', 'finance.reports', 'finance.export', 'finance.settings',
            'crm.view', 'crm.manage', 'crm.campaigns',
        ];

        $branchManagerPermissions = [
            'orders.view', 'orders.update', 'orders.report',
            'products.view', 'products.create', 'products.update', 'products.delete', 'products.pause',
            'categories.view', 'categories.create', 'categories.update', 'categories.delete',
            'branches.view',
            'stock.view', 'stock.adjust', 'stock.toggle',
            'fiscal.view',
            'supplies.view', 'supplies.manage', 'supplies.receive', 'supplies.count', 'supplies.loss', 'suppliers.manage',
            'finance.view', 'finance.manage', 'finance.settle', 'finance.reconcile', 'finance.reports',
        ];

        $roles = [
            [
                'name' => 'Administrador da Empresa',
                'slug' => 'company_admin',
                'company_id' => null,
                'is_system' => true,
                'permissions' => $companyAdminPermissions,
            ],
            [
                'name' => 'Gerente de Filial',
                'slug' => 'branch_manager',
                'company_id' => null,
                'is_system' => true,
                'permissions' => $branchManagerPermissions,
            ],
            [
                'name' => 'Cozinha',
                'slug' => 'cozinha',
                'company_id' => null,
                'is_system' => true,
                'permissions' => ['orders.view', 'orders.update', 'pdv.sell', 'products.pause', 'supplies.view', 'supplies.count', 'supplies.loss'],
            ],
            [
                'name' => 'Caixa',
                'slug' => 'caixa',
                'company_id' => null,
                'is_system' => true,
                'permissions' => ['orders.view', 'orders.update', 'pdv.operate', 'products.pause', 'supplies.view'],
            ],
            [
                'name' => 'Bar',
                'slug' => 'bar',
                'company_id' => null,
                'is_system' => true,
                'permissions' => ['orders.view', 'orders.update', 'products.pause', 'supplies.view', 'supplies.count', 'supplies.loss'],
            ],
            [
                'name' => 'Entrega',
                'slug' => 'entrega',
                'company_id' => null,
                'is_system' => true,
                'permissions' => ['orders.view', 'orders.update'],
            ],
            [
                'name' => 'Garçom',
                'slug' => 'garcom',
                'company_id' => null,
                'is_system' => true,
                'permissions' => ['pdv.waiter_operate'],
            ],
            [
                'name' => 'Contador',
                'slug' => 'contador',
                'company_id' => null,
                'is_system' => true,
                'permissions' => ['finance.view', 'finance.reports', 'finance.export', 'fiscal.view'],
            ],
        ];

        foreach ($roles as $roleData) {
            $perms = $roleData['permissions'];
            unset($roleData['permissions']);

            $role = Role::firstOrCreate(
                ['slug' => $roleData['slug'], 'company_id' => null],
                $roleData
            );

            $permissionIds = Permission::whereIn('name', $perms)->pluck('id');
            $role->permissions()->syncWithoutDetaching($permissionIds);
        }
    }
}
