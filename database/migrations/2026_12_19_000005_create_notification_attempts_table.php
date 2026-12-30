<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('distribution_id');
            $table->unsignedInteger('attempt_number');
            $table->string('status', 16)->default('processing');
            $table->string('result', 16)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->string('result_code', 64)->nullable();
            $table->string('result_message', 255)->nullable();
            $table->timestamps();

            $table->foreign('distribution_id')
                ->references('id')
                ->on('notification_distributions')
                ->restrictOnDelete();

            $table->unique(
                ['distribution_id', 'attempt_number'],
                'notification_attempts_distribution_attempt_unique',
            );
            $table->index('status', 'notification_attempts_status_index');
        });

        $this->addStatusResultConstraint();
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_attempts');
    }

    private function addStatusResultConstraint(): void
    {
        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            DB::statement(
                'ALTER TABLE notification_attempts ADD CONSTRAINT notification_attempts_status_result_check CHECK ('
                .$this->consistencyExpression('')
                .')',
            );

            return;
        }

        if ($driver === 'sqlite') {
            $expression = $this->consistencyExpression('NEW.');

            DB::unprepared(
                "CREATE TRIGGER notification_attempts_status_result_insert_guard
                BEFORE INSERT ON notification_attempts
                FOR EACH ROW
                WHEN NOT ({$expression})
                BEGIN
                    SELECT RAISE(ABORT, 'notification_attempts status/result mismatch');
                END;",
            );

            DB::unprepared(
                "CREATE TRIGGER notification_attempts_status_result_update_guard
                BEFORE UPDATE ON notification_attempts
                FOR EACH ROW
                WHEN NOT ({$expression})
                BEGIN
                    SELECT RAISE(ABORT, 'notification_attempts status/result mismatch');
                END;",
            );

            return;
        }

        throw new RuntimeException(
            "Le moteur SQL {$driver} ne prend pas en charge la contrainte de cohérence des tentatives.",
        );
    }

    private function consistencyExpression(string $prefix): string
    {
        return "({$prefix}status = 'processing' AND {$prefix}result IS NULL) "
            ."OR ({$prefix}status = 'completed' AND {$prefix}result IS NOT NULL "
            ."AND {$prefix}result IN ('succeeded', 'failed'))";
    }
};
