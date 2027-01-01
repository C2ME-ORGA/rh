<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_distributions', function (Blueprint $table): void {
            $table->timestamp('next_attempt_at')->nullable();
            $table->uuid('claim_token')->nullable();
            $table->timestamp('last_dispatched_at')->nullable();
            $table->unsignedInteger('dispatch_count')->default(0);
            $table->timestamp('dispatch_reserved_until')->nullable();

            $table->unique(
                'claim_token',
                'notification_distributions_claim_token_unique',
            );
            $table->index(
                ['status', 'next_attempt_at'],
                'notification_distributions_status_next_attempt_index',
            );
            $table->index(
                ['status', 'dispatch_reserved_until'],
                'notification_distributions_status_dispatch_reserved_index',
            );
            $table->index(
                ['status', 'last_attempt_at'],
                'notification_distributions_status_last_attempt_index',
            );
        });

        Schema::table('notification_attempts', function (Blueprint $table): void {
            $table->uuid('claim_token')->nullable();
            $table->timestamp('execution_started_at')->nullable();
            $table->string('failure_category', 16)->nullable();
            $table->string('provider_reference', 255)->nullable();

            $table->unique(
                'claim_token',
                'notification_attempts_claim_token_unique',
            );
            $table->index(
                ['status', 'started_at'],
                'notification_attempts_status_started_index',
            );
        });

        $this->dropLegacyAttemptConstraint();
        $this->backfillLegacyRows();
        $this->createAttemptConstraint();
    }

    public function down(): void
    {
        if ($this->hasResilienceData()) {
            throw new LogicException(
                'Le rollback des champs de résilience est refusé tant que des données de reprise, de fencing ou de réconciliation existent.',
            );
        }

        $this->dropCurrentAttemptConstraint();
        $this->restoreLegacyAttemptConstraint();

        Schema::table('notification_attempts', function (Blueprint $table): void {
            $table->dropUnique('notification_attempts_claim_token_unique');
            $table->dropIndex('notification_attempts_status_started_index');
            $table->dropColumn([
                'claim_token',
                'execution_started_at',
                'failure_category',
                'provider_reference',
            ]);
        });

        Schema::table('notification_distributions', function (Blueprint $table): void {
            $table->dropUnique('notification_distributions_claim_token_unique');
            $table->dropIndex('notification_distributions_status_next_attempt_index');
            $table->dropIndex('notification_distributions_status_dispatch_reserved_index');
            $table->dropIndex('notification_distributions_status_last_attempt_index');
            $table->dropColumn([
                'next_attempt_at',
                'claim_token',
                'last_dispatched_at',
                'dispatch_count',
                'dispatch_reserved_until',
            ]);
        });
    }

    private function dropLegacyAttemptConstraint(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement(
                'ALTER TABLE notification_attempts DROP CHECK notification_attempts_status_result_check',
            );

            return;
        }

        if (in_array($driver, ['mariadb', 'pgsql'], true)) {
            DB::statement(
                'ALTER TABLE notification_attempts DROP CONSTRAINT notification_attempts_status_result_check',
            );

            return;
        }

        if ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS notification_attempts_status_result_insert_guard');
            DB::unprepared('DROP TRIGGER IF EXISTS notification_attempts_status_result_update_guard');

            return;
        }

        throw new LogicException(
            "Le moteur SQL {$driver} n'est pas supporté pour la migration des tentatives.",
        );
    }

    private function dropCurrentAttemptConstraint(): void
    {
        $this->dropLegacyAttemptConstraint();
    }

    private function createAttemptConstraint(): void
    {
        $driver = DB::connection()->getDriverName();
        $expression = $this->consistencyExpression('');

        if (in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            DB::statement(
                'ALTER TABLE notification_attempts ADD CONSTRAINT notification_attempts_status_result_check CHECK ('.$expression.')',
            );

            return;
        }

        if ($driver === 'sqlite') {
            $triggerExpression = $this->consistencyExpression('NEW.');

            DB::unprepared(
                "CREATE TRIGGER notification_attempts_status_result_insert_guard
                BEFORE INSERT ON notification_attempts
                FOR EACH ROW
                WHEN NOT ({$triggerExpression})
                BEGIN
                    SELECT RAISE(ABORT, 'notification_attempts status/result mismatch');
                END;",
            );

            DB::unprepared(
                "CREATE TRIGGER notification_attempts_status_result_update_guard
                BEFORE UPDATE ON notification_attempts
                FOR EACH ROW
                WHEN NOT ({$triggerExpression})
                BEGIN
                    SELECT RAISE(ABORT, 'notification_attempts status/result mismatch');
                END;",
            );
        }
    }

    private function restoreLegacyAttemptConstraint(): void
    {
        $driver = DB::connection()->getDriverName();
        $expression = "(status = 'processing' AND result IS NULL) "
            ."OR (status = 'completed' AND result IS NOT NULL "
            ."AND result IN ('succeeded', 'failed'))";

        if (in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            DB::statement(
                'ALTER TABLE notification_attempts ADD CONSTRAINT notification_attempts_status_result_check CHECK ('.$expression.')',
            );

            return;
        }

        if ($driver === 'sqlite') {
            $triggerExpression = str_replace('status', 'NEW.status', $expression);
            $triggerExpression = str_replace('result', 'NEW.result', $triggerExpression);

            DB::unprepared(
                "CREATE TRIGGER notification_attempts_status_result_insert_guard
                BEFORE INSERT ON notification_attempts
                FOR EACH ROW
                WHEN NOT ({$triggerExpression})
                BEGIN
                    SELECT RAISE(ABORT, 'notification_attempts status/result mismatch');
                END;",
            );

            DB::unprepared(
                "CREATE TRIGGER notification_attempts_status_result_update_guard
                BEFORE UPDATE ON notification_attempts
                FOR EACH ROW
                WHEN NOT ({$triggerExpression})
                BEGIN
                    SELECT RAISE(ABORT, 'notification_attempts status/result mismatch');
                END;",
            );
        }
    }

    private function backfillLegacyRows(): void
    {
        DB::table('notification_attempts')
            ->where('status', 'processing')
            ->whereNull('execution_started_at')
            ->update([
                'execution_started_at' => DB::raw('started_at'),
            ]);

        DB::table('notification_attempts')
            ->where('status', 'completed')
            ->where('result', 'failed')
            ->where('result_code', 'channel_execution_failed')
            ->update([
                'result' => 'uncertain',
                'failure_category' => 'uncertain',
            ]);

        DB::table('notification_distributions')
            ->where('status', 'retry_pending')
            ->update([
                'status' => 'uncertain',
                'next_attempt_at' => null,
                'claim_token' => null,
            ]);
    }

    private function consistencyExpression(string $prefix): string
    {
        return "(COALESCE({$prefix}status, '') = 'processing' AND {$prefix}result IS NULL AND {$prefix}failure_category IS NULL) "
            ."OR (COALESCE({$prefix}status, '') = 'completed' AND COALESCE({$prefix}result, '') = 'succeeded' AND {$prefix}failure_category IS NULL) "
            ."OR (COALESCE({$prefix}status, '') = 'completed' AND COALESCE({$prefix}result, '') = 'failed' "
            ."AND {$prefix}failure_category IS NOT NULL AND {$prefix}failure_category IN ('temporary', 'definitive', 'internal')) "
            ."OR (COALESCE({$prefix}status, '') = 'completed' AND COALESCE({$prefix}result, '') = 'uncertain' "
            ."AND {$prefix}failure_category = 'uncertain')";
    }

    private function hasResilienceData(): bool
    {
        $attempts = DB::table('notification_attempts')
            ->where('result', 'uncertain')
            ->orWhereNotNull('failure_category')
            ->orWhereNotNull('execution_started_at')
            ->orWhereNotNull('provider_reference')
            ->orWhereNotNull('claim_token')
            ->exists();

        if ($attempts) {
            return true;
        }

        return DB::table('notification_distributions')
            ->whereNotNull('next_attempt_at')
            ->orWhereNotNull('claim_token')
            ->orWhereNotNull('last_dispatched_at')
            ->orWhere('dispatch_count', '>', 0)
            ->orWhereNotNull('dispatch_reserved_until')
            ->exists();
    }
};
