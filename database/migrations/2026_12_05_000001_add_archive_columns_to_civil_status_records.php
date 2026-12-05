<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('civil_status_records', function (Blueprint $table) {
            // Clé de reconnaissance d'un usager d'une demande à l'autre.
            $table->string('identification_number', 100)->nullable()->after('subject_name');
            // Circuit de signature en cours / dernier circuit lancé pour l'acte du dossier.
            $table->uuid('signature_execution_id')->nullable()->after('generated_document_id');
            // Acte signé conservé à l'archivage automatique (réutilisable à la demande suivante).
            $table->uuid('archived_document_id')->nullable()->after('signature_execution_id');
            $table->timestamp('archived_at')->nullable()->after('archived_document_id');
            // Dossier archivé dont l'acte a été réutilisé.
            $table->uuid('source_record_id')->nullable()->after('archived_at');

            $table->index(['administration_id', 'record_type_id', 'identification_number'], 'cs_rec_ident_idx');
        });
    }

    public function down(): void
    {
        Schema::table('civil_status_records', function (Blueprint $table) {
            $table->dropIndex('cs_rec_ident_idx');
            $table->dropColumn(['identification_number', 'signature_execution_id', 'archived_document_id', 'archived_at', 'source_record_id']);
        });
    }
};
