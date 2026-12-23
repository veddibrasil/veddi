<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Um registro por documento aceito (ou de que se tomou ciência), com a versão e a operação.
     * Aceites anteriores a esta tabela continuam só em companies.terms_* e não ganham versão
     * retroativa.
     */
    public function up(): void
    {
        Schema::create('legal_acceptances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('document', 30);
            $table->string('kind', 20);
            $table->string('version', 20);
            $table->string('context', 40);
            $table->timestamp('accepted_at');
            $table->timestamps();

            $table->index(['company_id', 'document', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_acceptances');
    }
};
