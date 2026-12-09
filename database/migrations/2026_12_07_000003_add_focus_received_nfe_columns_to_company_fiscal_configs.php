<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_fiscal_configs', function (Blueprint $table) {
            $table->boolean('received_nfe_enabled')->default(false)->after('auto_issue_resumed_at');
            $table->string('focus_nfe_received_webhook_id')->nullable()->after('focus_nfe_webhook_id');
            $table->unsignedBigInteger('received_nfe_last_version')->default(0)->after('received_nfe_enabled');
            $table->timestamp('received_nfe_synced_at')->nullable()->after('received_nfe_last_version');
        });
    }

    public function down(): void
    {
        Schema::table('company_fiscal_configs', function (Blueprint $table) {
            $table->dropColumn([
                'received_nfe_enabled',
                'focus_nfe_received_webhook_id',
                'received_nfe_last_version',
                'received_nfe_synced_at',
            ]);
        });
    }
};
