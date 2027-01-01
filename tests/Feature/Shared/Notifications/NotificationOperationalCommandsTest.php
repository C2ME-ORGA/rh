<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Services\NotificationDistributionClaimer;
use App\Shared\Notifications\Services\NotificationDistributionExecutionGuard;
use App\Shared\Notifications\Services\NotificationDistributionFinalizer;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class NotificationOperationalCommandsTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('o', 32)),
            'app.previous_keys' => [],
            'cache.stores.array' => [
                'driver' => 'array',
                'serialize' => false,
            ],
            'notifications.maintenance.max_batch_size' => 1000,
            'notifications.operations.status_cache_store' => 'array',
            'notifications.operations.schedule_lock_store' => null,
            'notifications.operations.schedule_on_one_server' => false,
            'notifications.operations.schedule_overlap_expires_minutes' => 10,
            'notifications.schedule.enabled' => true,
            'notifications.schedule.maintenance_cron' => '* * * * *',
            'notifications.schedule.status_cron' => '*/15 * * * *',
        ]);

        Carbon::setTestNow('2026-05-01 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{exit: int, payload: array<string, mixed>, raw: string}
     */
    private function callJson(string $command, array $arguments = []): array
    {
        $exit = Artisan::call($command, [...$arguments, '--json' => true]);
        $raw = trim(Artisan::output());
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return [
            'exit' => $exit,
            'payload' => $decoded,
            'raw' => $raw,
        ];
    }

    /**
     * @return array{distributionId: string, recipientId: int}
     */
    private function plannedDistribution(string $email = 'operational@example.test'): array
    {
        $recipient = $this->createRecipient($email);
        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
        ));

        return [
            'distributionId' => $result->distributions[0]->distributionId,
            'recipientId' => $recipient->id,
        ];
    }

    /**
     * @return array{distributionId: string, attemptId: string}
     */
    private function uncertainEmailDistribution(): array
    {
        $recipient = $this->createRecipient('uncertain-operational@example.test');
        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
        ));
        $distributionId = $result->distributions[0]->distributionId;
        $claim = $this->app->make(NotificationDistributionClaimer::class)->claim($distributionId);
        $this->assertNotNull($claim);
        $this->assertTrue(
            $this->app->make(NotificationDistributionExecutionGuard::class)->markExecutionStarted($claim),
        );
        $this->app->make(NotificationDistributionFinalizer::class)->markUncertain(
            $claim,
            'transport_ambiguous',
            'L’issue de l’envoi de la notification est indéterminée.',
        );

        return [
            'distributionId' => $distributionId,
            'attemptId' => $claim->attemptId,
        ];
    }

    public function test_operational_commands_are_registered(): void
    {
        $commands = array_keys(Artisan::all());

        foreach ([
            'notifications:maintenance',
            'notifications:dispatch-due',
            'notifications:expire-retries',
            'notifications:reconcile',
            'notifications:status',
            'notifications:resolve-uncertain',
        ] as $command) {
            $this->assertContains($command, $commands);
        }
    }

    public function test_maintenance_command_executes_complete_cycle_records_status_and_is_idempotent(): void
    {
        Queue::fake();

        $planned = $this->plannedDistribution('maintenance-planned@example.test');
        DB::table('notification_distributions')->where('id', $planned['distributionId'])->update([
            'last_dispatched_at' => null,
            'dispatch_count' => 0,
            'dispatch_reserved_until' => null,
        ]);

        $exhausted = $this->plannedDistribution('maintenance-exhausted@example.test');
        DB::table('notification_distributions')->where('id', $exhausted['distributionId'])->update([
            'status' => NotificationDistributionStatus::RetryPending->value,
            'attempt_count' => 8,
            'next_attempt_at' => Carbon::now()->addHour(),
            'dispatch_reserved_until' => Carbon::now()->addHour(),
            'claim_token' => null,
        ]);

        $stale = $this->plannedDistribution('maintenance-stale@example.test');
        $claim = $this->app->make(NotificationDistributionClaimer::class)->claim($stale['distributionId']);
        $this->assertNotNull($claim);
        $this->assertTrue(
            $this->app->make(NotificationDistributionExecutionGuard::class)->markExecutionStarted($claim),
        );
        $old = Carbon::now()->subHours(2);
        DB::table('notification_attempts')->where('id', $claim->attemptId)->update([
            'started_at' => $old,
            'execution_started_at' => null,
        ]);
        DB::table('notification_distributions')->where('id', $stale['distributionId'])->update([
            'last_attempt_at' => $old,
        ]);

        $first = $this->callJson('notifications:maintenance');
        $this->assertSame(0, $first['exit']);
        $this->assertSame('success', $first['payload']['status']);
        $this->assertSame(1, $first['payload']['expired']);
        $this->assertSame(1, $first['payload']['reconciled']);
        $this->assertSame(1, $first['payload']['dispatched']);

        $plannedAfter = NotificationDistribution::query()->findOrFail($planned['distributionId']);
        $this->assertSame(1, $plannedAfter->dispatch_count);
        $this->assertNotNull($plannedAfter->dispatch_reserved_until);

        $expiredAfter = NotificationDistribution::query()->findOrFail($exhausted['distributionId']);
        $this->assertSame(NotificationDistributionStatus::DefinitiveFailed, $expiredAfter->status);
        $this->assertNull($expiredAfter->dispatch_reserved_until);
        $this->assertNotNull($expiredAfter->processed_at);

        $staleAfter = NotificationDistribution::query()->findOrFail($stale['distributionId']);
        $staleAttempt = NotificationAttempt::query()->findOrFail($claim->attemptId);
        $this->assertSame(NotificationDistributionStatus::RetryPending, $staleAfter->status);
        $this->assertSame('worker_interrupted_before_execution', $staleAttempt->result_code);
        $this->assertDatabaseHas('notification_reconciliations', [
            'distribution_id' => $stale['distributionId'],
            'attempt_id' => $claim->attemptId,
        ]);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 5);

        $status = $this->callJson('notifications:status');
        $this->assertSame(0, $status['exit']);
        $this->assertSame(
            Carbon::now()->toIso8601String(),
            $status['payload']['last_maintenance_at'],
        );

        $second = $this->callJson('notifications:maintenance');
        $this->assertSame(0, $second['exit']);
        $this->assertSame(0, $second['payload']['expired']);
        $this->assertSame(0, $second['payload']['reconciled']);
        $this->assertSame(0, $second['payload']['dispatched']);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 5);
    }

    public function test_dispatch_due_and_expire_retries_commands_call_existing_services(): void
    {
        Queue::fake();
        $state = $this->plannedDistribution('dispatch-command@example.test');
        DB::table('notification_distributions')->where('id', $state['distributionId'])->update([
            'last_dispatched_at' => null,
            'dispatch_count' => 0,
            'dispatch_reserved_until' => null,
        ]);

        $dispatch = $this->callJson('notifications:dispatch-due', ['--limit' => '1']);
        $this->assertSame(0, $dispatch['exit']);
        $this->assertSame('success', $dispatch['payload']['status']);
        $this->assertSame(1, $dispatch['payload']['dispatched']);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);

        $again = $this->callJson('notifications:dispatch-due', ['--limit' => '1']);
        $this->assertSame(0, $again['exit']);
        $this->assertSame(0, $again['payload']['dispatched']);

        $expireState = $this->plannedDistribution('expire-command@example.test');
        $future = Carbon::now()->addHour();
        DB::table('notification_distributions')->where('id', $expireState['distributionId'])->update([
            'status' => NotificationDistributionStatus::RetryPending->value,
            'attempt_count' => 8,
            'next_attempt_at' => $future,
            'dispatch_reserved_until' => $future,
            'claim_token' => null,
        ]);

        $expire = $this->callJson('notifications:expire-retries', ['--limit' => '10']);
        $this->assertSame(0, $expire['exit']);
        $this->assertSame('success', $expire['payload']['status']);
        $this->assertSame(1, $expire['payload']['expired']);

        $distribution = NotificationDistribution::query()->findOrFail($expireState['distributionId']);
        $this->assertSame(NotificationDistributionStatus::DefinitiveFailed, $distribution->status);
        $this->assertNull($distribution->next_attempt_at);
        $this->assertNull($distribution->dispatch_reserved_until);
        $this->assertNotNull($distribution->processed_at);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 3);
    }

    public function test_reconcile_command_never_reemits_uncertain_and_only_processes_stale_processing(): void
    {
        Queue::fake();
        $recipient = $this->createRecipient('reconcile-stale@example.test');
        $staleResult = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
        ));
        $staleDistributionId = $staleResult->distributions[0]->distributionId;
        $claim = $this->app->make(NotificationDistributionClaimer::class)->claim($staleDistributionId);
        $this->assertNotNull($claim);
        $this->assertTrue(
            $this->app->make(NotificationDistributionExecutionGuard::class)->markExecutionStarted($claim),
        );
        $old = Carbon::now()->subHours(2);
        DB::table('notification_attempts')->where('id', $claim->attemptId)->update([
            'started_at' => $old,
            'execution_started_at' => $old,
        ]);
        DB::table('notification_distributions')->where('id', $staleDistributionId)->update([
            'last_attempt_at' => $old,
        ]);

        $uncertain = $this->uncertainEmailDistribution();
        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);

        $result = $this->callJson('notifications:reconcile', ['--limit' => '50']);
        $this->assertSame(0, $result['exit']);
        $this->assertSame('success', $result['payload']['status']);
        $this->assertSame(1, $result['payload']['reconciled']);

        $this->assertSame(
            NotificationDistributionStatus::Uncertain,
            NotificationDistribution::query()->findOrFail($staleDistributionId)->status,
        );
        $this->assertSame(
            NotificationDistributionStatus::Uncertain,
            NotificationDistribution::query()->findOrFail($uncertain['distributionId'])->status,
        );
        $this->assertDatabaseHas('notification_reconciliations', [
            'distribution_id' => $staleDistributionId,
            'attempt_id' => $claim->attemptId,
            'decision' => 'unresolved',
        ]);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);
    }

    public function test_status_command_is_technical_safe_and_does_not_expose_personal_or_content_data(): void
    {
        Queue::fake();
        $recipient = $this->createRecipient('secret-status-recipient@example.test');
        $emailResult = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
            idempotencyKey: 'status-secret-idempotency',
            title: 'Titre secret statut',
            body: 'Corps secret statut',
        ));
        $emailDistributionId = $emailResult->distributions[0]->distributionId;
        DB::table('notification_distributions')->where('id', $emailDistributionId)->update([
            'created_at' => Carbon::now()->subHours(2),
            'dispatch_reserved_until' => null,
        ]);

        $internal = $this->plannedDistribution('secret-status-internal@example.test');
        $claim = $this->app->make(NotificationDistributionClaimer::class)->claim($internal['distributionId']);
        $this->assertNotNull($claim);
        $this->assertTrue(
            $this->app->make(NotificationDistributionExecutionGuard::class)->markExecutionStarted($claim),
        );
        $old = Carbon::now()->subHours(2);
        DB::table('notification_attempts')->where('id', $claim->attemptId)->update([
            'started_at' => $old,
            'execution_started_at' => $old,
        ]);
        DB::table('notification_distributions')->where('id', $internal['distributionId'])->update([
            'last_attempt_at' => $old,
        ]);

        $status = $this->callJson('notifications:status');
        $this->assertSame(0, $status['exit']);
        $this->assertSame('success', $status['payload']['status']);
        $this->assertSame(2, $status['payload']['requests']);
        $this->assertSame(1, $status['payload']['attempts']);
        $this->assertSame(2, $status['payload']['distributions_total']);
        $this->assertSame(1, $status['payload']['distributions']['planned']);
        $this->assertSame(1, $status['payload']['distributions']['processing']);
        $this->assertSame(0, $status['payload']['distributions']['uncertain']);
        $this->assertSame(1, $status['payload']['overdue']);
        $this->assertSame(1, $status['payload']['stale']);
        $this->assertNull($status['payload']['last_maintenance_at']);

        $humanExit = Artisan::call('notifications:status');
        $human = Artisan::output();
        $this->assertSame(0, $humanExit);
        $this->assertStringContainsString('État technique du registre de notifications', $human);
        $this->assertStringContainsString('Distribution planned', $human);
        $this->assertStringContainsString('Distributions stale', $human);
        $this->assertStringContainsString('Dernier cycle de maintenance', $human);
        $this->assertStringContainsString('indisponible', $human);

        foreach ([$status['raw'], $human] as $output) {
            $this->assertStringNotContainsString('secret-status-recipient@example.test', $output);
            $this->assertStringNotContainsString('Titre secret statut', $output);
            $this->assertStringNotContainsString('Corps secret statut', $output);
            $this->assertStringNotContainsString('status-secret-idempotency', $output);
            $this->assertStringNotContainsString('c2me-notification-payload', $output);
        }
    }

    public function test_commands_validate_limit_and_wrap_persistence_errors_generically_without_logging(): void
    {
        Log::spy();

        foreach ([
            'notifications:maintenance',
            'notifications:dispatch-due',
            'notifications:expire-retries',
            'notifications:reconcile',
        ] as $command) {
            foreach ([
                '0',
                '-1',
                'abc',
                '1.5',
                '1000.5',
                '1e3',
                '1001',
                '999999999999999999999999',
            ] as $invalidLimit) {
                $exit = Artisan::call($command, ['--limit' => $invalidLimit]);
                $output = Artisan::output();

                $this->assertSame(2, $exit, $command.' limite '.$invalidLimit);
                $this->assertStringContainsString('Option --limit invalide', $output);
            }
        }

        Schema::drop('notification_distributions');

        foreach ([
            'notifications:maintenance',
            'notifications:dispatch-due',
            'notifications:expire-retries',
            'notifications:reconcile',
            'notifications:status',
        ] as $command) {
            $result = $this->callJson($command);
            $this->assertSame(1, $result['exit'], $command);
            $this->assertSame('error', $result['payload']['status'], $command);
            $this->assertStringNotContainsString('SQLSTATE', $result['raw'], $command);
            $this->assertStringNotContainsString('notification_distributions', $result['raw'], $command);
            $this->assertStringNotContainsString('select', strtolower($result['raw']), $command);
        }

        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('critical');
    }

    public function test_dispatch_command_queue_failure_is_generic_and_keeps_distribution_planned(): void
    {
        Queue::fake();
        $state = $this->plannedDistribution('queue-failure-command@example.test');
        DB::table('notification_distributions')->where('id', $state['distributionId'])->update([
            'last_dispatched_at' => null,
            'dispatch_count' => 0,
            'dispatch_reserved_until' => null,
        ]);
        Queue::beforePushing(static function (): void {
            throw new RuntimeException('queue-secret-command-failure');
        });

        $result = $this->callJson('notifications:dispatch-due');

        $this->assertSame(1, $result['exit']);
        $this->assertSame('error', $result['payload']['status']);
        $this->assertStringNotContainsString('queue-secret', $result['raw']);
        $distribution = NotificationDistribution::query()->findOrFail($state['distributionId']);
        $this->assertSame(NotificationDistributionStatus::Planned, $distribution->status);
        $this->assertNull($distribution->dispatch_reserved_until);
        $this->assertDatabaseCount('notification_attempts', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_status_diagnostic_remains_available_when_optional_status_cache_store_is_invalid(): void
    {
        config()->set('notifications.operations.status_cache_store', 'missing_status_store');

        $status = $this->callJson('notifications:status');

        $this->assertSame(0, $status['exit']);
        $this->assertSame('success', $status['payload']['status']);
        $this->assertNull($status['payload']['last_maintenance_at']);

        Cache::store('array')->put('probe', true);
        $this->assertTrue(Cache::store('array')->get('probe'));
    }

    public function test_limit_accepts_configured_maximum_and_rejects_value_above_bound(): void
    {
        Queue::fake();
        $commands = [
            'notifications:maintenance',
            'notifications:dispatch-due',
            'notifications:expire-retries',
            'notifications:reconcile',
        ];

        foreach ($commands as $command) {
            $accepted = $this->callJson($command, ['--limit' => '1000']);
            $this->assertSame(0, $accepted['exit'], $command);
            $this->assertSame('success', $accepted['payload']['status'], $command);

            $rejected = $this->callJson($command, ['--limit' => '1001']);
            $this->assertSame(2, $rejected['exit'], $command);
            $this->assertSame('error', $rejected['payload']['status'], $command);
        }

        config()->set('notifications.maintenance.max_batch_size', 250);

        foreach ($commands as $command) {
            $accepted = $this->callJson($command, ['--limit' => '250']);
            $this->assertSame(0, $accepted['exit'], $command);

            $rejected = $this->callJson($command, ['--limit' => '251']);
            $this->assertSame(2, $rejected['exit'], $command);
        }

        config()->set('notifications.maintenance.max_batch_size', 'invalid');

        $fallback = $this->callJson('notifications:maintenance', ['--limit' => '1001']);
        $this->assertSame(2, $fallback['exit']);
        $this->assertSame('error', $fallback['payload']['status']);
    }

    public function test_partial_maintenance_failure_preserves_partial_work_does_not_record_success_and_relaunch_is_idempotent(): void
    {
        Queue::fake();

        $initial = $this->callJson('notifications:maintenance');
        $this->assertSame(0, $initial['exit']);
        $initialTimestamp = $this->callJson('notifications:status')['payload']['last_maintenance_at'];
        $this->assertSame(Carbon::now()->toIso8601String(), $initialTimestamp);

        Carbon::setTestNow('2026-05-01 12:05:00');

        $exhausted = $this->plannedDistribution('partial-exhausted@example.test');
        DB::table('notification_distributions')->where('id', $exhausted['distributionId'])->update([
            'status' => NotificationDistributionStatus::RetryPending->value,
            'attempt_count' => 8,
            'next_attempt_at' => Carbon::now()->addHour(),
            'dispatch_reserved_until' => Carbon::now()->addHour(),
            'claim_token' => null,
        ]);

        $stale = $this->plannedDistribution('partial-stale@example.test');
        $claim = $this->app->make(NotificationDistributionClaimer::class)->claim($stale['distributionId']);
        $this->assertNotNull($claim);
        $this->assertTrue(
            $this->app->make(NotificationDistributionExecutionGuard::class)->markExecutionStarted($claim),
        );
        $old = Carbon::now()->subHours(2);
        DB::table('notification_attempts')->where('id', $claim->attemptId)->update([
            'started_at' => $old,
            'execution_started_at' => null,
        ]);
        DB::table('notification_distributions')->where('id', $stale['distributionId'])->update([
            'last_attempt_at' => $old,
        ]);

        DB::unprepared(
            "CREATE TRIGGER notification_attempts_maintenance_failure_guard
            BEFORE UPDATE ON notification_attempts
            BEGIN
                SELECT RAISE(ABORT, 'sql-secret-partial-maintenance');
            END;",
        );

        $failed = $this->callJson('notifications:maintenance');
        $this->assertSame(1, $failed['exit']);
        $this->assertSame('error', $failed['payload']['status']);
        $this->assertStringNotContainsString('sql-secret', $failed['raw']);
        $this->assertStringNotContainsString('notification_attempts', $failed['raw']);

        $this->assertSame(
            NotificationDistributionStatus::DefinitiveFailed,
            NotificationDistribution::query()->findOrFail($exhausted['distributionId'])->status,
        );
        $this->assertSame(
            NotificationDistributionStatus::Processing,
            NotificationDistribution::query()->findOrFail($stale['distributionId'])->status,
        );
        $failedStatus = $this->callJson('notifications:status');
        $this->assertSame($initialTimestamp, $failedStatus['payload']['last_maintenance_at']);

        DB::unprepared('DROP TRIGGER notification_attempts_maintenance_failure_guard');

        $relaunch = $this->callJson('notifications:maintenance');
        $this->assertSame(0, $relaunch['exit']);
        $this->assertSame(0, $relaunch['payload']['expired']);
        $this->assertSame(1, $relaunch['payload']['reconciled']);
        $this->assertSame(0, $relaunch['payload']['dispatched']);
        $this->assertSame(
            NotificationDistributionStatus::RetryPending,
            NotificationDistribution::query()->findOrFail($stale['distributionId'])->status,
        );
        $this->assertSame(
            Carbon::now()->toIso8601String(),
            $this->callJson('notifications:status')['payload']['last_maintenance_at'],
        );

        $repeat = $this->callJson('notifications:maintenance');
        $this->assertSame(0, $repeat['exit']);
        $this->assertSame(0, $repeat['payload']['expired']);
        $this->assertSame(0, $repeat['payload']['reconciled']);
        $this->assertSame(0, $repeat['payload']['dispatched']);
    }

    public function test_status_overdue_uses_a_common_active_reservation_rule_for_planned_and_retry_pending(): void
    {
        Queue::fake();
        $now = Carbon::now();
        $old = $now->copy()->subHours(2);
        $future = $now->copy()->addHour();
        $past = $now->copy()->subHour();

        $make = function (array $update) use ($old): void {
            $state = $this->plannedDistribution('overdue-'.uniqid().'@example.test');
            DB::table('notification_distributions')->where('id', $state['distributionId'])->update([
                'created_at' => $old,
                ...$update,
            ]);
        };

        // Planned : retard si échéance ancienne et réservation absente ou expirée.
        $make(['dispatch_reserved_until' => null]);
        $make(['dispatch_reserved_until' => $future]);
        $make(['dispatch_reserved_until' => $past]);
        $make([
            'dispatch_reserved_until' => null,
            'created_at' => $now,
        ]);

        // Retry pending : retard si échéance passée/nulle et réservation absente ou expirée.
        $make([
            'status' => NotificationDistributionStatus::RetryPending->value,
            'next_attempt_at' => $past,
            'dispatch_reserved_until' => null,
        ]);
        $make([
            'status' => NotificationDistributionStatus::RetryPending->value,
            'next_attempt_at' => $past,
            'dispatch_reserved_until' => $future,
        ]);
        $make([
            'status' => NotificationDistributionStatus::RetryPending->value,
            'next_attempt_at' => $past,
            'dispatch_reserved_until' => $past,
        ]);
        $make([
            'status' => NotificationDistributionStatus::RetryPending->value,
            'next_attempt_at' => $future,
            'dispatch_reserved_until' => null,
        ]);
        $make([
            'status' => NotificationDistributionStatus::RetryPending->value,
            'next_attempt_at' => null,
            'dispatch_reserved_until' => null,
        ]);

        $status = $this->callJson('notifications:status');

        $this->assertSame(0, $status['exit']);
        $this->assertSame(5, $status['payload']['overdue']);
        $this->assertSame(4, $status['payload']['distributions']['planned']);
        $this->assertSame(5, $status['payload']['distributions']['retry_pending']);
    }
}
