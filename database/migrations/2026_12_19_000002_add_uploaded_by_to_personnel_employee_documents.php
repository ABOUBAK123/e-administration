<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('personnel_employee_documents') && !Schema::hasColumn('personnel_employee_documents', 'uploaded_by_user_id')) {
            Schema::table('personnel_employee_documents', function (Blueprint $table) {
                $table->string('uploaded_by_user_id', 36)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('personnel_employee_documents', 'uploaded_by_user_id')) {
            Schema::table('personnel_employee_documents', function (Blueprint $table) {
                $table->dropColumn('uploaded_by_user_id');
            });
        }
    }
};
