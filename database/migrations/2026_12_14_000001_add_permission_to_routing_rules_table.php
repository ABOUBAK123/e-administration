<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('routing_rules', 'permission')) {
            Schema::table('routing_rules', function (Blueprint $table) {
                // Droit accordé aux destinataires sur le document acheminé : lecture, partage ou modification.
                $table->string('permission', 20)->default('lecture')->after('sub_entity_code');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('routing_rules', 'permission')) {
            Schema::table('routing_rules', function (Blueprint $table) {
                $table->dropColumn('permission');
            });
        }
    }
};
