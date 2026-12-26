<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('mobile_money_provider_configs') || Schema::hasColumn('mobile_money_provider_configs', 'logo_path')) {
            return;
        }

        Schema::table('mobile_money_provider_configs', function (Blueprint $table) {
            // Logo du moyen de paiement (disque public), affiché au demandeur sur la page de paiement.
            $table->string('logo_path', 255)->nullable()->after('label');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('mobile_money_provider_configs') && Schema::hasColumn('mobile_money_provider_configs', 'logo_path')) {
            Schema::table('mobile_money_provider_configs', function (Blueprint $table) {
                $table->dropColumn('logo_path');
            });
        }
    }
};
