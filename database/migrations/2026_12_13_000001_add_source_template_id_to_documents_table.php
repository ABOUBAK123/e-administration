<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('documents', 'source_template_id')) {
            Schema::table('documents', function (Blueprint $table) {
                // Template (modèle) à partir duquel le document a été généré : sert aux règles de routage.
                $table->uuid('source_template_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('documents', 'source_template_id')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->dropIndex(['source_template_id']);
                $table->dropColumn('source_template_id');
            });
        }
    }
};
