<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa separada de ficha técnica com IA após a importação de cardápio:
 * guarda os produtos criados pela importação e o ciclo de sugestão/revisão das receitas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_import_jobs', function (Blueprint $table) {
            $table->json('imported_product_ids')->nullable()->after('applied_at');
            $table->string('recipe_status', 30)->nullable()->after('imported_product_ids');
            $table->json('recipe_payload')->nullable()->after('recipe_status');
            $table->text('recipe_error_message')->nullable()->after('recipe_payload');
            $table->dateTime('recipes_applied_at')->nullable()->after('recipe_error_message');
        });
    }

    public function down(): void
    {
        Schema::table('menu_import_jobs', function (Blueprint $table) {
            $table->dropColumn([
                'imported_product_ids',
                'recipe_status',
                'recipe_payload',
                'recipe_error_message',
                'recipes_applied_at',
            ]);
        });
    }
};
