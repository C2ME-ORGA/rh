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
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('employee_number', 32)->unique();
            $table->string('birth_name');
            $table->string('usage_name')->nullable();
            $table->string('first_names');
            $table->date('birth_date');
            $table->string('birth_place');
            $table->string('address');
            $table->string('address_complement')->nullable();
            $table->string('postal_code', 20);
            $table->string('city');
            $table->string('country_code', 2);
            $table->string('personal_phone', 30);
            $table->string('personal_email');
            $table->string('marital_status', 50);
            $table->unsignedSmallInteger('dependents_count')->default(0);
            $table->date('hire_date');
            $table->string('establishment')->nullable();
            $table->string('status', 20)->default('active')->index();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employees');
    }
};
