<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La colonne field_type était un ENUM (text, date, number, select, textarea) : MySQL refusait
 * le type « increment » (erreur 500 à l'enregistrement). Elle devient une chaîne libre ;
 * les types autorisés restent contrôlés par la validation.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE template_variables MODIFY field_type VARCHAR(30) NOT NULL DEFAULT 'text'");

            return;
        }

        Schema::table('template_variables', function (Blueprint $table) {
            $table->string('field_type', 30)->default('text')->change();
        });
    }

    public function down(): void
    {
        // Les variables « increment » redeviennent du texte avant de restaurer l'ENUM.
        DB::table('template_variables')->where('field_type', 'increment')->update(['field_type' => 'text']);

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE template_variables MODIFY field_type ENUM('text','date','number','select','textarea') NOT NULL DEFAULT 'text'");

            return;
        }

        Schema::table('template_variables', function (Blueprint $table) {
            $table->enum('field_type', ['text', 'date', 'number', 'select', 'textarea'])->default('text')->change();
        });
    }
};
