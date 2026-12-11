<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('routing_rules', 'sub_entity_code')) {
            Schema::table('routing_rules', function (Blueprint $table) {
                // Entité sous tutelle (de l'administration ciblée) qui doit recevoir le document. Null = administration entière.
                $table->string('sub_entity_code', 50)->nullable()->after('emitter_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('routing_rules', 'sub_entity_code')) {
            Schema::table('routing_rules', function (Blueprint $table) {
                $table->dropColumn('sub_entity_code');
            });
        }
    }
};
