<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('mobile_money_transactions')) {
            return;
        }
        Schema::table('mobile_money_transactions', function (Blueprint $table) {
            if (!Schema::hasColumn('mobile_money_transactions', 'provider_reference')) {
                // Référence côté fournisseur : pay_token Orange Money, id de session Wave.
                $table->string('provider_reference', 191)->nullable()->index()->after('external_id');
            }
            if (!Schema::hasColumn('mobile_money_transactions', 'notif_token')) {
                // Jeton renvoyé par le fournisseur dans sa notification (Orange Money).
                $table->string('notif_token', 191)->nullable()->index()->after('provider_reference');
            }
            if (!Schema::hasColumn('mobile_money_transactions', 'redirect_url')) {
                $table->text('redirect_url')->nullable()->after('notif_token');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('mobile_money_transactions')) {
            return;
        }
        Schema::table('mobile_money_transactions', function (Blueprint $table) {
            foreach (['redirect_url', 'notif_token', 'provider_reference'] as $col) {
                if (Schema::hasColumn('mobile_money_transactions', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
