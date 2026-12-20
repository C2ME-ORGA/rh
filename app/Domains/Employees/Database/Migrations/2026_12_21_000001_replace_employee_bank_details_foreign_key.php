<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const string FOREIGN_KEY = 'employee_bank_details_employee_id_foreign';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('employee_bank_details', function (Blueprint $table) {
            $table->dropForeign(['employee_id']);
            $table->foreign('employee_id', self::FOREIGN_KEY)
                ->references('id')
                ->on('employees')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('employee_bank_details', function (Blueprint $table) {
            $table->dropForeign(['employee_id']);
            $table->foreign('employee_id', self::FOREIGN_KEY)
                ->references('id')
                ->on('employees')
                ->cascadeOnDelete();
        });
    }
};
