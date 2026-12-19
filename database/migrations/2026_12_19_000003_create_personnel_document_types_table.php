<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personnel_document_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('administration_type', 20);
            $table->string('administration_id', 36);
            $table->string('code', 100);
            $table->string('label', 191);
            $table->boolean('allow_agent_upload')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['administration_type', 'administration_id', 'code'], 'personnel_doc_types_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personnel_document_types');
    }
};
