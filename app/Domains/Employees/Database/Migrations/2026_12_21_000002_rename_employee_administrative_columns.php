<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->renameColumn('hire_date', 'company_entry_date');
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->renameColumn('establishment', 'establishment_name');
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->string('establishment_name', 150)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('establishment_name', 255)->nullable()->change();
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->renameColumn('establishment_name', 'establishment');
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->renameColumn('company_entry_date', 'hire_date');
        });
    }
};
