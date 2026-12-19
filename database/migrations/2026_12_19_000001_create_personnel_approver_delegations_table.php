<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personnel_approver_delegations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('user_id', 36)->index();          // valideur qui délègue
            $table->string('delegate_user_id', 36)->index(); // intérimaire choisi
            $table->date('start_date');
            $table->date('end_date');
            $table->string('note', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personnel_approver_delegations');
    }
};
