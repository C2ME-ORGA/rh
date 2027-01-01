<?php

namespace Tests\Feature\Shared\Notifications;

use App\Models\User;
use App\Shared\Authorization\Contracts\AuthorizationService;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Role;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Models\NotificationReconciliation;
use App\Shared\Notifications\Services\NotificationDistributionClaimer;
use App\Shared\Notifications\Services\NotificationDistributionExecutionGuard;
use App\Shared\Notifications\Services\NotificationDistributionFinalizer;
use App\Shared\Notifications\Support\NotificationAttemptResult;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use App\Shared\Notifications\Support\NotificationFailureCategory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

class NotificationResolutionCommandTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('r', 32)),
            'app.previous_keys' => [],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array{distributionId: string, attemptId: string, recipient: User}
     */
    private function uncertainEmailDistribution(
        string $recipientEmail = 'resolve-secret-recipient@example.test',
    ): array {
        Queue::fake();
        $recipient = $this->createRecipient($recipientEmail);
        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
            title: 'Titre secret résolution',
            body: 'Corps secret résolution',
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
            'recipient' => $recipient,
        ];
    }

    private function technicalAdmin(string $email = 'admin-resolve@example.test'): User
    {
        $role = Role::query()->firstOrCreate(
            ['code' => SystemRole::TechnicalAdmin->value],
            [
                'name' => SystemRole::TechnicalAdmin->label(),
                'description' => SystemRole::TechnicalAdmin->description(),
                'is_system' => true,
            ],
        );
        $user = User::factory()->create(['email' => $email]);
        $user->role_id = (int) $role->getKey();
        $user->save();

        return $user;
    }

    private function managementUser(string $email = 'manager-resolve@example.test'): User
    {
        $role = Role::query()->firstOrCreate(
            ['code' => SystemRole::Management->value],
            [
                'name' => SystemRole::Management->label(),
                'description' => SystemRole::Management->description(),
                'is_system' => true,
            ],
        );
        $user = User::factory()->create(['email' => $email]);
        $user->role_id = (int) $role->getKey();
        $user->save();

        return $user;
    }

    public function test_command_rejects_unauthorized_actor_invalid_inputs_and_missing_confirmation(): void
    {
        $state = $this->uncertainEmailDistribution();
        $admin = $this->technicalAdmin();
        $manager = $this->managementUser();
        $base = [
            'distribution' => $state['distributionId'],
            '--actor' => $admin->email,
            '--decision' => 'confirmed_succeeded',
            '--justification' => 'Justification secrète opérateur.',
            '--evidence-reference' => 'provider:ticket-secret',
            '--force' => true,
            '--json' => true,
        ];

        $unauthorized = Artisan::call('notifications:resolve-uncertain', [
            ...$base,
            '--actor' => $manager->email,
        ]);
        $this->assertSame(1, $unauthorized);
        $this->assertStringContainsString('Acteur non autorisé', Artisan::output());
        $this->assertSame(
            NotificationDistributionStatus::Uncertain,
            $this->distributionStatus($state['distributionId']),
        );

        $unknown = Artisan::call('notifications:resolve-uncertain', [
            ...$base,
            '--actor' => 'unknown@example.test',
        ]);
        $this->assertSame(1, $unknown);
        $this->assertStringContainsString('Acteur non autorisé', Artisan::output());

        $invalidUuid = Artisan::call('notifications:resolve-uncertain', [
            ...$base,
            'distribution' => 'not-a-uuid',
        ]);
        $this->assertSame(2, $invalidUuid);

        $invalidDecision = Artisan::call('notifications:resolve-uncertain', [
            ...$base,
            '--decision' => 'unresolved',
        ]);
        $this->assertSame(2, $invalidDecision);

        $missingJustification = Artisan::call('notifications:resolve-uncertain', [
            ...$base,
            '--justification' => '   ',
        ]);
        $this->assertSame(2, $missingJustification);

        $invalidDate = Artisan::call('notifications:resolve-uncertain', [
            ...$base,
            '--decision' => 'confirmed_not_sent_retry',
            '--worker-quiescence-reference' => 'supervisor:stop:1',
            '--worker-quiescence-confirmed-at' => 'date-invalide',
        ]);
        $this->assertSame(2, $invalidDate);

        $noInteraction = Artisan::call('notifications:resolve-uncertain', [
            ...$base,
            '--force' => false,
            '--no-interaction' => true,
        ]);
        $this->assertSame(1, $noInteraction);
        $this->assertStringContainsString('Confirmation requise', Artisan::output());
        $this->assertDatabaseCount('notification_reconciliations', 0);
        $this->assertSame(
            NotificationDistributionStatus::Uncertain,
            $this->distributionStatus($state['distributionId']),
        );
    }

    public function test_interactive_resolution_requires_confirmation_and_cancelled_prompt_changes_nothing(): void
    {
        $state = $this->uncertainEmailDistribution();
        $admin = $this->technicalAdmin();

        $this->artisan('notifications:resolve-uncertain', [
            'distribution' => $state['distributionId'],
            '--actor' => $admin->email,
            '--decision' => 'keep_uncertain',
            '--justification' => 'Aucune preuve disponible.',
        ])
            ->expectsConfirmation(
                sprintf(
                    'Confirmer la résolution keep_uncertain pour la distribution %s ?',
                    $state['distributionId'],
                ),
                'no',
            )
            ->expectsOutput('Résolution annulée.')
            ->assertFailed();

        $this->assertDatabaseCount('notification_reconciliations', 0);
        $this->assertSame(
            NotificationDistributionStatus::Uncertain,
            $this->distributionStatus($state['distributionId']),
        );
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_role_revoked_after_confirmation_prevents_execution(): void
    {
        $state = $this->uncertainEmailDistribution();
        $admin = $this->technicalAdmin();
        $this->bindAuthorizationThatChangesActorAfterFirstCheck(
            $admin,
            static function (User $actor): void {
                User::query()->whereKey($actor->getKey())->update(['role_id' => null]);
            },
        );

        $this->artisan('notifications:resolve-uncertain', [
            'distribution' => $state['distributionId'],
            '--actor' => $admin->email,
            '--decision' => 'keep_uncertain',
            '--justification' => 'Aucune preuve disponible.',
        ])
            ->expectsConfirmation(
                sprintf(
                    'Confirmer la résolution keep_uncertain pour la distribution %s ?',
                    $state['distributionId'],
                ),
                'yes',
            )
            ->expectsOutputToContain('Acteur non autorisé')
            ->assertFailed();

        $this->assertDatabaseCount('notification_reconciliations', 0);
        $this->assertSame(
            NotificationDistributionStatus::Uncertain,
            $this->distributionStatus($state['distributionId']),
        );
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_actor_deleted_before_execution_is_rejected_even_with_force(): void
    {
        $state = $this->uncertainEmailDistribution();
        $admin = $this->technicalAdmin();
        $adminId = $admin->getKey();
        $this->bindAuthorizationThatChangesActorAfterFirstCheck(
            $admin,
            static function (User $actor): void {
                User::query()->whereKey($actor->getKey())->delete();
            },
        );

        $exit = Artisan::call('notifications:resolve-uncertain', [
            'distribution' => $state['distributionId'],
            '--actor' => $admin->email,
            '--decision' => 'keep_uncertain',
            '--justification' => 'Aucune preuve disponible.',
            '--force' => true,
            '--json' => true,
        ]);
        $output = trim(Artisan::output());

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Acteur non autorisé', $output);
        $this->assertDatabaseMissing('users', ['id' => $adminId]);
        $this->assertDatabaseCount('notification_reconciliations', 0);
        $this->assertSame(
            NotificationDistributionStatus::Uncertain,
            $this->distributionStatus($state['distributionId']),
        );
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_quiescence_date_requires_strict_past_iso_8601_and_normalizes_timezone(): void
    {
        $state = $this->uncertainEmailDistribution();
        $admin = $this->technicalAdmin();
        $base = [
            'distribution' => $state['distributionId'],
            '--actor' => $admin->email,
            '--decision' => 'confirmed_not_sent_retry',
            '--justification' => 'Non-envoi confirmé.',
            '--evidence-reference' => 'provider:ticket-date',
            '--worker-quiescence-reference' => 'supervisor:stop:123',
            '--force' => true,
            '--json' => true,
        ];

        foreach ([
            'tomorrow',
            'now',
            'now + 1 year',
            '2026/04/01 12:30:00',
            '2026-04-01 12:30:00',
            '2026-04-01T12:30:00',
            '2026-04-01T12:30:00+00:00extra',
            '2026-02-30T12:30:00+00:00',
            '2026-02-30T10:30:00Z',
            '2026-04-01T10:30Z',
            now()->addDay()->format(DATE_ATOM),
            now()->addYear()->format(DATE_ATOM),
        ] as $invalidDate) {
            $exit = Artisan::call('notifications:resolve-uncertain', [
                ...$base,
                '--worker-quiescence-confirmed-at' => $invalidDate,
            ]);
            $this->assertSame(2, $exit, $invalidDate);
            $this->assertStringContainsString(
                'Option --worker-quiescence-confirmed-at invalide.',
                Artisan::output(),
                $invalidDate,
            );
            $this->assertSame(
                NotificationDistributionStatus::Uncertain,
                $this->distributionStatus($state['distributionId']),
                $invalidDate,
            );
            $this->assertDatabaseCount('notification_reconciliations', 0);
        }

        $valid = Artisan::call('notifications:resolve-uncertain', [
            ...$base,
            '--worker-quiescence-confirmed-at' => '2026-04-01T10:30:00+00:00',
        ]);
        $this->assertSame(0, $valid);

        $reconciliation = NotificationReconciliation::query()->firstOrFail();
        $this->assertSame(
            '2026-04-01 12:30:00',
            $reconciliation->worker_quiescence_confirmed_at?->format('Y-m-d H:i:s'),
        );
        $this->assertSame(
            (string) config('app.timezone'),
            $reconciliation->worker_quiescence_confirmed_at?->timezoneName,
        );
    }

    public function test_quiescence_date_accepts_z_as_utc_and_normalizes_without_changing_instant(): void
    {
        Carbon::setTestNow('2026-04-01T12:00:00Z');
        $state = $this->uncertainEmailDistribution();
        $admin = $this->technicalAdmin();

        $exit = Artisan::call('notifications:resolve-uncertain', [
            'distribution' => $state['distributionId'],
            '--actor' => $admin->email,
            '--decision' => 'confirmed_not_sent_retry',
            '--justification' => 'Non-envoi confirmé.',
            '--evidence-reference' => 'provider:ticket-z',
            '--worker-quiescence-reference' => 'supervisor:stop:z',
            '--worker-quiescence-confirmed-at' => '2026-04-01T10:30:00Z',
            '--force' => true,
            '--json' => true,
        ]);

        $this->assertSame(0, $exit, Artisan::output());
        $reconciliation = NotificationReconciliation::query()
            ->where('attempt_id', $state['attemptId'])
            ->firstOrFail();
        $confirmedAt = $reconciliation->worker_quiescence_confirmed_at;
        $this->assertNotNull($confirmedAt);
        $this->assertSame('2026-04-01 12:30:00', $confirmedAt->format('Y-m-d H:i:s'));
        $this->assertSame((string) config('app.timezone'), $confirmedAt->timezoneName);
        $this->assertSame('2026-04-01 10:30:00', $confirmedAt->copy()->utc()->format('Y-m-d H:i:s'));
    }

    public function test_quiescence_date_rejects_future_z_date(): void
    {
        Carbon::setTestNow('2026-04-01T10:00:00Z');
        $state = $this->uncertainEmailDistribution();
        $admin = $this->technicalAdmin();

        $exit = Artisan::call('notifications:resolve-uncertain', [
            'distribution' => $state['distributionId'],
            '--actor' => $admin->email,
            '--decision' => 'confirmed_not_sent_retry',
            '--justification' => 'Non-envoi confirmé.',
            '--evidence-reference' => 'provider:ticket-z-future',
            '--worker-quiescence-reference' => 'supervisor:stop:z-future',
            '--worker-quiescence-confirmed-at' => '2026-04-01T11:30:00Z',
            '--force' => true,
            '--json' => true,
        ]);
        $output = trim(Artisan::output());

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('Option --worker-quiescence-confirmed-at invalide.', $output);
        $this->assertSame(
            NotificationDistributionStatus::Uncertain,
            $this->distributionStatus($state['distributionId']),
        );
        $this->assertDatabaseCount('notification_reconciliations', 0);
    }

    public function test_quiescence_date_accepts_positive_and_negative_offsets_without_changing_instant(): void
    {
        Carbon::setTestNow('2026-04-02T12:00:00Z');
        $admin = $this->technicalAdmin();

        $index = 0;

        foreach ([
            '2026-04-01T12:30:00+02:00' => '2026-04-01 12:30:00',
            '2026-04-01T05:30:00-05:00' => '2026-04-01 12:30:00',
        ] as $input => $expectedLocal) {
            $state = $this->uncertainEmailDistribution('resolve-offset-'.(++$index).'@example.test');

            $exit = Artisan::call('notifications:resolve-uncertain', [
                'distribution' => $state['distributionId'],
                '--actor' => $admin->email,
                '--decision' => 'confirmed_not_sent_retry',
                '--justification' => 'Non-envoi confirmé.',
                '--evidence-reference' => 'provider:ticket-offset',
                '--worker-quiescence-reference' => 'supervisor:stop:offset',
                '--worker-quiescence-confirmed-at' => $input,
                '--force' => true,
                '--json' => true,
            ]);

            $this->assertSame(0, $exit, $input.' : '.Artisan::output());
            $reconciliation = NotificationReconciliation::query()
                ->where('attempt_id', $state['attemptId'])
                ->firstOrFail();
            $confirmedAt = $reconciliation->worker_quiescence_confirmed_at;
            $this->assertNotNull($confirmedAt, $input);
            $this->assertSame($expectedLocal, $confirmedAt->format('Y-m-d H:i:s'), $input);
            $this->assertSame((string) config('app.timezone'), $confirmedAt->timezoneName, $input);
            $this->assertSame('2026-04-01 10:30:00', $confirmedAt->copy()->utc()->format('Y-m-d H:i:s'), $input);
        }
    }

    public function test_confirmed_success_records_actor_and_proof_without_requeue_or_leaking_sensitive_data(): void
    {
        $state = $this->uncertainEmailDistribution();
        $admin = $this->technicalAdmin();

        $exit = Artisan::call('notifications:resolve-uncertain', [
            'distribution' => $state['distributionId'],
            '--actor' => $admin->email,
            '--decision' => 'confirmed_succeeded',
            '--justification' => 'Justification secrète opérateur.',
            '--evidence-reference' => 'provider:ticket-secret',
            '--force' => true,
            '--json' => true,
        ]);
        $output = trim(Artisan::output());

        $this->assertSame(0, $exit);
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertSame('success', $payload['status']);
        $this->assertSame($state['distributionId'], $payload['distribution_id']);
        $this->assertSame('confirmed_succeeded', $payload['decision']);
        $this->assertStringNotContainsString('Justification secrète', $output);
        $this->assertStringNotContainsString('provider:ticket-secret', $output);
        $this->assertStringNotContainsString($admin->email, $output);
        $this->assertStringNotContainsString('resolve-secret-recipient@example.test', $output);

        $distribution = NotificationDistribution::query()->findOrFail($state['distributionId']);
        $attempt = NotificationAttempt::query()->findOrFail($state['attemptId']);
        $reconciliation = NotificationReconciliation::query()->firstOrFail();

        $this->assertSame(NotificationDistributionStatus::Succeeded, $distribution->status);
        $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
        $this->assertSame(NotificationAttemptResult::Uncertain, $attempt->result);
        $this->assertSame(NotificationFailureCategory::Uncertain, $attempt->failure_category);
        $this->assertSame('user', $reconciliation->actor_type);
        $this->assertSame((string) $admin->getKey(), $reconciliation->actor_id);
        $this->assertSame('Justification secrète opérateur.', $reconciliation->justification);
        $this->assertSame('provider:ticket-secret', $reconciliation->evidence_reference);
        $this->assertSame('confirmed_succeeded', $reconciliation->decision->value);
        $this->assertSame('succeeded', $reconciliation->after_status);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_confirmed_not_sent_retry_requires_quiescence_then_schedules_explicit_retry(): void
    {
        $state = $this->uncertainEmailDistribution();
        $admin = $this->technicalAdmin();
        $base = [
            'distribution' => $state['distributionId'],
            '--actor' => $admin->email,
            '--decision' => 'confirmed_not_sent_retry',
            '--justification' => 'Non-envoi confirmé.',
            '--evidence-reference' => 'provider:ticket-retry',
            '--force' => true,
            '--json' => true,
        ];

        $withoutQuiescence = Artisan::call('notifications:resolve-uncertain', $base);
        $this->assertSame(1, $withoutQuiescence);
        $error = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($error);
        $this->assertSame('error', $error['status']);
        $this->assertSame('La résolution de réconciliation est invalide.', $error['error']);
        $this->assertSame(
            NotificationDistributionStatus::Uncertain,
            $this->distributionStatus($state['distributionId']),
        );
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);

        $withQuiescence = Artisan::call('notifications:resolve-uncertain', [
            ...$base,
            '--worker-quiescence-reference' => 'supervisor:stop:123',
            '--worker-quiescence-confirmed-at' => '2026-04-01T12:30:00+00:00',
        ]);
        $this->assertSame(0, $withQuiescence);

        $distribution = NotificationDistribution::query()->findOrFail($state['distributionId']);
        $reconciliation = NotificationReconciliation::query()->firstOrFail();
        $this->assertSame(NotificationDistributionStatus::RetryPending, $distribution->status);
        $this->assertNotNull($distribution->next_attempt_at);
        $this->assertSame('confirmed_not_sent_retry', $reconciliation->decision->value);
        $this->assertSame('supervisor:stop:123', $reconciliation->worker_quiescence_reference);
        $this->assertNotNull($reconciliation->worker_quiescence_confirmed_at);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);
    }

    public function test_keep_uncertain_command_records_decision_without_reemission(): void
    {
        $state = $this->uncertainEmailDistribution();
        $admin = $this->technicalAdmin();

        $exit = Artisan::call('notifications:resolve-uncertain', [
            'distribution' => $state['distributionId'],
            '--actor' => $admin->email,
            '--decision' => 'keep_uncertain',
            '--justification' => 'Aucune preuve disponible.',
            '--force' => true,
        ]);

        $this->assertSame(0, $exit);
        $output = Artisan::output();
        $this->assertStringContainsString('keep_uncertain', $output);
        $this->assertStringContainsString($state['distributionId'], $output);
        $this->assertSame(
            NotificationDistributionStatus::Uncertain,
            $this->distributionStatus($state['distributionId']),
        );
        $this->assertSame(
            'keep_uncertain',
            NotificationReconciliation::query()->firstOrFail()->decision->value,
        );
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_command_wraps_persistence_errors_without_leaking_operator_input_or_sql(): void
    {
        $state = $this->uncertainEmailDistribution();
        $admin = $this->technicalAdmin();
        Schema::drop('notification_reconciliations');

        $exit = Artisan::call('notifications:resolve-uncertain', [
            'distribution' => $state['distributionId'],
            '--actor' => $admin->email,
            '--decision' => 'confirmed_succeeded',
            '--justification' => 'Justification secrète opérateur.',
            '--evidence-reference' => 'provider:ticket-secret',
            '--force' => true,
            '--json' => true,
        ]);
        $output = trim(Artisan::output());

        $this->assertSame(1, $exit);
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertSame('error', $payload['status']);
        $this->assertStringContainsString('La réconciliation des notifications est indisponible.', $output);
        $this->assertStringNotContainsString('SQLSTATE', $output);
        $this->assertStringNotContainsString('notification_reconciliations', $output);
        $this->assertStringNotContainsString('Justification secrète', $output);
        $this->assertStringNotContainsString('provider:ticket-secret', $output);
        $this->assertStringNotContainsString($admin->email, $output);
        $this->assertSame(
            NotificationDistributionStatus::Uncertain,
            $this->distributionStatus($state['distributionId']),
        );
    }

    private function bindAuthorizationThatChangesActorAfterFirstCheck(User $actor, callable $mutation): void
    {
        $inner = $this->app->make(AuthorizationService::class);
        $closure = \Closure::fromCallable($mutation);

        $this->app->instance(
            AuthorizationService::class,
            new class($inner, $actor, $closure) implements AuthorizationService
            {
                private int $roleChecks = 0;

                public function __construct(
                    private readonly AuthorizationService $inner,
                    private readonly User $actor,
                    private readonly \Closure $mutation,
                ) {}

                public function hasPermission(User $user, string $permission): bool
                {
                    return $this->inner->hasPermission($user, $permission);
                }

                public function authorize(User $user, string $permission): void
                {
                    $this->inner->authorize($user, $permission);
                }

                public function hasRole(User $user, string $roleCode): bool
                {
                    $allowed = $this->inner->hasRole($user, $roleCode);
                    $this->roleChecks++;

                    if ($this->roleChecks === 1 && $allowed) {
                        ($this->mutation)($this->actor);
                    }

                    return $allowed;
                }
            },
        );
    }

    private function distributionStatus(string $distributionId): NotificationDistributionStatus
    {
        return NotificationDistribution::query()->findOrFail($distributionId)->status;
    }
}
