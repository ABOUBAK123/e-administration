<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personnel_leave_plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('employee_id', 36)->index();
            $table->string('administration_type', 20)->nullable();
            $table->string('administration_id', 36)->nullable();
            $table->unsignedSmallInteger('plan_year');
            $table->date('planned_start_date');
            $table->date('planned_end_date');
            $table->decimal('planned_days', 6, 2)->default(0);
            $table->string('note', 500)->nullable();
            $table->string('status', 20)->default('pending'); // pending, approved, rejected, cancelled
            $table->string('requested_by_user_id', 36)->nullable();
            $table->string('decided_by_user_id', 36)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->text('manager_comments')->nullable();
            $table->timestamp('notice_sent_at')->nullable();   // « faites votre demande » (J-1 mois)
            $table->timestamp('reminder_sent_at')->nullable(); // relance (+2 jours)
            $table->json('metadata')->nullable();              // approval_workflow
            $table->timestamps();

            $table->index(['employee_id', 'plan_year', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personnel_leave_plans');
    }
};
