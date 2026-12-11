<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('pdv_cash_session_id')->nullable()->after('order_id')
                ->constrained('pdv_cash_sessions')->nullOnDelete();
            $table->foreignId('received_by')->nullable()->after('pdv_cash_session_id')
                ->constrained('users')->nullOnDelete();
            $table->string('status', 30)->default('pending')->change();
            $table->index(['pdv_cash_session_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['pdv_cash_session_id', 'status']);
            $table->dropConstrainedForeignId('received_by');
            $table->dropConstrainedForeignId('pdv_cash_session_id');
        });
    }
};
