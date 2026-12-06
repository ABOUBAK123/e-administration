<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('civil_status_record_types', function (Blueprint $table) {
            // Entité sous tutelle concernée ; null = type valable pour toute l'administration.
            $table->char('sub_entity_id', 36)->nullable()->after('administration_id');
            $table->dropUnique('cs_rec_type_admin_code_uq');
            $table->unique(['administration_type', 'administration_id', 'sub_entity_id', 'code'], 'cs_rec_type_admin_entity_code_uq');
        });
    }

    public function down(): void
    {
        Schema::table('civil_status_record_types', function (Blueprint $table) {
            $table->dropUnique('cs_rec_type_admin_entity_code_uq');
            $table->dropColumn('sub_entity_id');
            $table->unique(['administration_type', 'administration_id', 'code'], 'cs_rec_type_admin_code_uq');
        });
    }
};
