<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('requested_acts') || Schema::hasColumn('requested_acts', 'payment_providers')) {
            return;
        }

        Schema::table('requested_acts', function (Blueprint $table) {
            // Moyens de paiement imposés pour cet acte payant (ex. ["orange_money","wave"]) ; NULL = tous ceux configurés.
            $table->json('payment_providers')->nullable()->after('amount');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('requested_acts') && Schema::hasColumn('requested_acts', 'payment_providers')) {
            Schema::table('requested_acts', function (Blueprint $table) {
                $table->dropColumn('payment_providers');
            });
        }
    }
};
