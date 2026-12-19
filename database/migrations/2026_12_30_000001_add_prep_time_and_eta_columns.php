<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'prep_time_minutes')) {
                $table->unsignedSmallInteger('prep_time_minutes')->nullable()->after('sort_order');
            }
        });

        Schema::table('branches', function (Blueprint $table) {
            if (! Schema::hasColumn('branches', 'default_prep_time_minutes')) {
                $table->unsignedSmallInteger('default_prep_time_minutes')->default(20)->after('offers_delivery');
            }
            if (! Schema::hasColumn('branches', 'default_delivery_time_minutes')) {
                $table->unsignedSmallInteger('default_delivery_time_minutes')->default(25)->after('default_prep_time_minutes');
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'preparing_started_at')) {
                $table->timestamp('preparing_started_at')->nullable()->after('production_sent_at');
            }
            if (! Schema::hasColumn('orders', 'ready_at')) {
                $table->timestamp('ready_at')->nullable()->after('preparing_started_at');
            }
            if (! Schema::hasColumn('orders', 'dispatched_at')) {
                $table->timestamp('dispatched_at')->nullable()->after('ready_at');
            }
            if (! Schema::hasColumn('orders', 'delivered_at')) {
                $table->timestamp('delivered_at')->nullable()->after('dispatched_at');
            }
            if (! Schema::hasColumn('orders', 'estimated_ready_at')) {
                $table->timestamp('estimated_ready_at')->nullable()->after('delivered_at');
            }
            if (! Schema::hasColumn('orders', 'estimated_delivery_at')) {
                $table->timestamp('estimated_delivery_at')->nullable()->after('estimated_ready_at');
            }
            $table->index(['company_id', 'branch_id', 'ready_at'], 'orders_branch_ready_idx');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_branch_ready_idx');
            $cols = array_filter([
                'preparing_started_at', 'ready_at', 'dispatched_at',
                'delivered_at', 'estimated_ready_at', 'estimated_delivery_at',
            ], fn (string $c) => Schema::hasColumn('orders', $c));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('branches', function (Blueprint $table) {
            $cols = array_filter([
                'default_prep_time_minutes', 'default_delivery_time_minutes',
            ], fn (string $c) => Schema::hasColumn('branches', $c));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'prep_time_minutes')) {
                $table->dropColumn('prep_time_minutes');
            }
        });
    }
};
