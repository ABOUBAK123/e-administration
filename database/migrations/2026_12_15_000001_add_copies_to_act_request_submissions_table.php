<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('act_request_submissions')) {
            return;
        }

        Schema::table('act_request_submissions', function (Blueprint $table) {
            if (!Schema::hasColumn('act_request_submissions', 'copies')) {
                // Nombre de copies demandées (champ par défaut de tout formulaire de demande d'acte).
                $table->unsignedSmallInteger('copies')->default(1);
            }
            if (!Schema::hasColumn('act_request_submissions', 'unit_amount')) {
                // Prix unitaire de l'acte au moment de la demande (acte tarifé uniquement).
                $table->decimal('unit_amount', 12, 2)->nullable();
            }
            if (!Schema::hasColumn('act_request_submissions', 'amount_total')) {
                // Montant à payer = copies × prix unitaire.
                $table->decimal('amount_total', 12, 2)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('act_request_submissions')) {
            Schema::table('act_request_submissions', function (Blueprint $table) {
                $table->dropColumn(['copies', 'unit_amount', 'amount_total']);
            });
        }
    }
};
