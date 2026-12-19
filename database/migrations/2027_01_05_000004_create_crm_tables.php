<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CRM do restaurante (N1 da Onda 2, sem cashback/fidelidade por decisão do plano): ficha do
 * cliente com RFM, campanhas por e-mail com descadastro por empresa e atribuição de receita.
 * Tudo isolado por empresa: o descadastro na empresa A não afeta a B.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'crm.view' => 'Ver clientes e segmentos do CRM',
        'crm.manage' => 'Editar dados e consentimentos dos clientes no CRM',
        'crm.campaigns' => 'Criar e enviar campanhas do CRM',
    ];

    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->timestamp('email_marketing_opt_in_at')->nullable();
            $table->timestamp('email_marketing_opt_out_at')->nullable();
            // chat | pdv | manual (registrado no painel, com o consentimento obtido fora do sistema)
            $table->string('email_marketing_opt_in_source', 20)->nullable();
            $table->date('birth_date')->nullable();
            $table->json('tags')->nullable();
            $table->timestamp('first_order_at')->nullable();
            $table->timestamp('last_order_at')->nullable();
            $table->unsignedInteger('orders_count_cached')->default(0);
            $table->unsignedBigInteger('total_spent_cents_cached')->default(0);
            // new | returning | champion | at_risk | lost (null = sem pedido próprio)
            $table->string('rfm_segment', 12)->nullable();
            $table->timestamp('rfm_updated_at')->nullable();

            $table->index(['company_id', 'rfm_segment']);
        });

        Schema::create('crm_campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('channel', 12)->default('email');
            // campaign | automation
            $table->string('kind', 12)->default('campaign');
            // winback | post_first_order (automações)
            $table->string('automation_trigger', 30)->nullable();
            $table->json('segment_filter')->nullable();
            $table->string('email_subject', 150)->nullable();
            $table->text('email_body')->nullable();
            // draft | sending | sent | active | paused | cancelled
            $table->string('status', 12)->default('draft');
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('recipients_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('attributed_orders_count')->default(0);
            $table->unsignedBigInteger('attributed_revenue_cents')->default(0);
            $table->timestamps();

            $table->index(['company_id', 'kind', 'status']);
        });

        Schema::create('crm_campaign_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained('crm_campaigns')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            // sha256 do e-mail: dedupe sem copiar o endereço para outra tabela
            $table->string('destination_hash', 64)->nullable();
            // queued | sending | sent | failed | skipped
            $table->string('status', 10)->default('queued');
            $table->string('provider_message_id', 191)->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('converted_order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->timestamp('converted_at')->nullable();
            $table->unsignedBigInteger('attributed_revenue_cents')->default(0);
            $table->timestamps();

            $table->unique(['campaign_id', 'customer_id']);
            $table->index(['company_id', 'customer_id', 'sent_at']);
            $table->index(['campaign_id', 'status']);
        });

        Schema::create('customer_email_suppressions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('email', 191);
            // unsubscribed | hard_bounce | complaint | manual
            $table->string('reason', 20);
            $table->timestamp('created_at')->nullable();

            $table->unique(['company_id', 'email']);
        });

        $now = now();
        $adminRoleId = DB::table('roles')->where('slug', 'company_admin')->whereNull('company_id')->value('id');

        foreach (self::PERMISSIONS as $name => $label) {
            $permissionId = DB::table('permissions')->where('name', $name)->value('id')
                ?? DB::table('permissions')->insertGetId([
                    'name' => $name,
                    'group' => 'crm',
                    'label' => $label,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

            if ($adminRoleId) {
                DB::table('role_permissions')->updateOrInsert(['role_id' => $adminRoleId, 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->pluck('id');
        DB::table('role_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();

        Schema::dropIfExists('customer_email_suppressions');
        Schema::dropIfExists('crm_campaign_recipients');
        Schema::dropIfExists('crm_campaigns');

        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'rfm_segment']);
            $table->dropColumn([
                'email_marketing_opt_in_at', 'email_marketing_opt_out_at', 'email_marketing_opt_in_source',
                'birth_date', 'tags', 'first_order_at', 'last_order_at', 'orders_count_cached',
                'total_spent_cents_cached', 'rfm_segment', 'rfm_updated_at',
            ]);
        });
    }
};
