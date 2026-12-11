<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('routing_rules', 'emitter_id')) {
            Schema::table('routing_rules', function (Blueprint $table) {
                // Cible « Administration émettrice » (target_type = emitter).
                $table->uuid('emitter_id')->nullable()->after('recipient_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('routing_rules', 'emitter_id')) {
            Schema::table('routing_rules', function (Blueprint $table) {
                $table->dropColumn('emitter_id');
            });
        }
    }
};
