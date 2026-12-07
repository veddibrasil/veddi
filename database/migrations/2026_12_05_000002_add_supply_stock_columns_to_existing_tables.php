<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('stock_module_enabled')->default(false)->after('id');
            $table->timestamp('stock_module_enabled_at')->nullable()->after('stock_module_enabled');
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->string('counter_supply_context')->default('to_go')->after('id');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('supply_rules_applied_at')->nullable()->after('id');
            $table->boolean('supply_kept_on_cancel')->nullable()->after('supply_rules_applied_at');
            $table->timestamp('production_sent_at')->nullable()->after('supply_kept_on_cancel');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->string('supply_signature')->nullable()->after('id');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('supply_signature');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['supply_rules_applied_at', 'supply_kept_on_cancel', 'production_sent_at']);
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn('counter_supply_context');
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['stock_module_enabled', 'stock_module_enabled_at']);
        });
    }
};
