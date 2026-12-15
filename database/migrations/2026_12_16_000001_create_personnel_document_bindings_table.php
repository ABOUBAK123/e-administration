<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('personnel_document_bindings')) {
            return;
        }

        Schema::create('personnel_document_bindings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('administration_type', 20);
            $table->string('administration_id', 64);
            $table->string('document_type', 60);
            $table->string('template_id', 64)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['administration_type', 'administration_id', 'document_type'], 'pers_doc_bind_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personnel_document_bindings');
    }
};
