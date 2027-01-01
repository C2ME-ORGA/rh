<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_reconciliations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('distribution_id');
            $table->uuid('attempt_id');
            $table->timestamp('detected_at');
            $table->string('detected_reason', 64);
            $table->string('before_status', 32);
            $table->string('after_status', 32);
            $table->string('decision', 32)->default('unresolved');
            $table->text('justification')->nullable();
            $table->string('evidence_reference', 255)->nullable();
            $table->string('actor_type', 32)->nullable();
            $table->string('actor_id', 64)->nullable();
            $table->timestamp('worker_quiescence_confirmed_at')->nullable();
            $table->string('worker_quiescence_reference', 255)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->foreign('distribution_id')
                ->references('id')
                ->on('notification_distributions')
                ->restrictOnDelete();
            $table->foreign('attempt_id')
                ->references('id')
                ->on('notification_attempts')
                ->restrictOnDelete();

            $table->unique('attempt_id', 'notification_reconciliations_attempt_unique');
            $table->index('distribution_id', 'notification_reconciliations_distribution_index');
            $table->index(
                ['decision', 'resolved_at'],
                'notification_reconciliations_decision_resolved_index',
            );
        });
    }

    public function down(): void
    {
        if (DB::table('notification_reconciliations')->exists()) {
            throw new LogicException(
                'Le rollback de notification_reconciliations est refusé tant que des décisions de réconciliation existent.',
            );
        }

        Schema::dropIfExists('notification_reconciliations');
    }
};
