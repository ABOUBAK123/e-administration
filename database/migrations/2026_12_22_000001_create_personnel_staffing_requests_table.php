<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('personnel_staffing_requests')) {
            return;
        }

        Schema::create('personnel_staffing_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('administration_type', 20)->default('emitter');
            $table->string('administration_id', 36)->nullable();
            $table->string('direction_label', 191)->nullable();
            $table->string('job_title', 191);
            $table->unsignedInteger('requested_count')->default(1);
            $table->string('priority', 20)->default('normal'); // urgent, high, normal, low
            $table->date('desired_date')->nullable();
            $table->text('justification')->nullable();
            $table->string('status', 20)->default('pending'); // pending, accepted, rejected, fulfilled, cancelled
            $table->uuid('requested_by_user_id')->nullable();
            $table->uuid('decided_by_user_id')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('hr_comments')->nullable();
            $table->timestamps();

            $table->index(['administration_type', 'administration_id'], 'pers_staffreq_admin_idx');
            $table->index('status', 'pers_staffreq_status_idx');
            $table->index('requested_by_user_id', 'pers_staffreq_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personnel_staffing_requests');
    }
};
