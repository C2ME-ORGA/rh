<?php

namespace Tests\Feature\Shared\Audit;

use App\Models\User;
use App\Shared\Audit\Alerts\AuditAlertRecipientResolver;
use App\Shared\Audit\Alerts\AuditIncidentNotification;
use App\Shared\Audit\Alerts\AuditIncidentReporter;
use App\Shared\Audit\Alerts\AuditIncidentSecondaryNotifier;
use App\Shared\Audit\Data\AuditIncident;
use App\Shared\Audit\Enums\AuditIncidentCode;
use App\Shared\Audit\Filament\AuditFilamentIncidentNotifier;
use App\Shared\Authorization\Contracts\AuthorizationService;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Role;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class AuditIncidentAlertTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'audit.alerts.dedup_store' => 'array',
            'audit.alerts.reminder_seconds' => 900,
            'audit.alerts.mailer' => 'array',
            'audit.alerts.fallback_recipients' => [],
        ]);
    }

    private function userWithRole(SystemRole $role, string $email): User
    {
        $user = User::factory()->create(['email' => $email]);
        $roleModel = Role::query()->where('code', $role->value)->firstOrFail();
        $user->role()->associate($roleModel);
        $user->save();

        return $user;
    }

    private function incident(
        AuditIncidentCode $code = AuditIncidentCode::AuditWriteFailed,
        string $action = 'user.created',
        string $environment = 'production',
    ): AuditIncident {
        return AuditIncident::critical(
            code: $code,
            action: $action,
            summary: 'Exception technique : QueryException.',
            environment: $environment,
        );
    }

    public function test_warning_incident_is_delivered_with_warning_severity(): void
    {
        config()->set('audit.alerts.fallback_recipients', ['fallback@example.test']);
        Mail::fake();

        $incident = AuditIncident::warning(
            code: AuditIncidentCode::AlertSecondaryChannelUnavailable,
            action: 'audit.alerts',
            summary: 'Canal secondaire indisponible.',
            environment: 'production',
        );

        $this->app->make(AuditIncidentReporter::class)->report($incident);

        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->hasTo('fallback@example.test')
                && $mail->incident->severity->label() === 'WARNING'
                && $mail->incident->code === AuditIncidentCode::AlertSecondaryChannelUnavailable,
        );
    }

    public function test_recipients_are_resolved_dynamically_from_technical_admin_users(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $firstAdmin = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin1@example.test');
        $this->userWithRole(SystemRole::TechnicalAdmin, 'admin2@example.test');
        $this->userWithRole(SystemRole::Management, 'manager@example.test');
        $this->userWithRole(SystemRole::Employee, 'employee@example.test');

        config()->set('audit.alerts.fallback_recipients', ['fallback@example.test']);

        $resolver = $this->app->make(AuditAlertRecipientResolver::class);

        $this->assertSame(
            ['admin1@example.test', 'admin2@example.test'],
            $resolver->resolve(),
        );

        $managementRole = Role::query()->where('code', SystemRole::Management->value)->firstOrFail();
        $firstAdmin->role()->associate($managementRole);
        $firstAdmin->save();

        $this->userWithRole(SystemRole::TechnicalAdmin, 'admin3@example.test');

        $this->assertSame(
            ['admin2@example.test', 'admin3@example.test'],
            $resolver->resolve(),
        );
    }

    public function test_fallback_recipients_are_used_when_no_technical_admin_is_available(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $this->userWithRole(SystemRole::Management, 'manager@example.test');
        $this->userWithRole(SystemRole::Employee, 'employee@example.test');

        config()->set('audit.alerts.fallback_recipients', [
            'ops1@example.test',
            'invalid-email',
            'ops2@example.test',
            'OPS1@example.test',
        ]);

        $resolver = $this->app->make(AuditAlertRecipientResolver::class);

        $this->assertSame(
            ['ops1@example.test', 'ops2@example.test'],
            $resolver->resolve(),
        );
    }

    public function test_missing_recipients_are_logged_without_writing_audit_or_sending_mail(): void
    {
        $this->seed(AuthorizationSeeder::class);

        Mail::fake();
        Log::spy();

        $this->app->make(AuditIncidentReporter::class)->report($this->incident());

        Mail::assertNothingSent();
        $this->assertDatabaseCount('activity_log', 0);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context): bool => $message === 'audit_alert_no_recipient'
                && $context['incident_code'] === 'audit_write_failed')
            ->once();
    }

    public function test_recipients_fall_back_to_environment_list_when_database_is_unavailable(): void
    {
        $this->seed(AuthorizationSeeder::class);

        config()->set('audit.alerts.fallback_recipients', ['fallback@example.test']);
        Log::spy();

        $previousDefault = config('database.default');
        config()->set('database.default', 'missing_audit_database');

        try {
            $recipients = $this->app->make(AuditAlertRecipientResolver::class)->resolve();
        } finally {
            config()->set('database.default', $previousDefault);
        }

        $this->assertSame(['fallback@example.test'], $recipients);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context): bool => $message === 'audit_alert_recipient_resolution_unavailable')
            ->once();
    }

    public function test_reporter_sends_alert_to_technical_admin_only(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $admin = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $this->userWithRole(SystemRole::Management, 'manager@example.test');
        $this->userWithRole(SystemRole::Employee, 'employee@example.test');

        Mail::fake();

        $this->app->make(AuditIncidentReporter::class)->report($this->incident());

        Mail::assertSentCount(1);
        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->hasTo($admin->email)
                && $mail->incident->code === AuditIncidentCode::AuditWriteFailed
                && $mail->incident->severity->label() === 'CRITICAL',
        );
    }

    public function test_reporter_sends_fallback_alert_when_mysql_is_unavailable(): void
    {
        $this->seed(AuthorizationSeeder::class);

        config()->set('audit.alerts.fallback_recipients', ['fallback@example.test']);
        Mail::fake();
        Log::spy();

        $previousDefault = config('database.default');
        config()->set('database.default', 'missing_audit_database');

        try {
            $this->app->make(AuditIncidentReporter::class)->report($this->incident());
        } finally {
            config()->set('database.default', $previousDefault);
        }

        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->hasTo('fallback@example.test'),
        );

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => $message === 'audit_alert_recipient_resolution_unavailable')
            ->once();
    }

    public function test_reporter_sends_fallback_alert_when_redis_is_unavailable(): void
    {
        config()->set([
            'audit.alerts.dedup_store' => 'missing_audit_cache_store',
            'audit.alerts.fallback_recipients' => ['fallback@example.test'],
        ]);
        Mail::fake();
        Log::spy();

        $this->app->make(AuditIncidentReporter::class)->report($this->incident());

        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->hasTo('fallback@example.test'),
        );

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => $message === 'audit_alert_deduplication_unavailable')
            ->once();
    }

    public function test_reporter_uses_fallback_when_mysql_and_redis_are_unavailable(): void
    {
        config()->set('audit.alerts.fallback_recipients', ['fallback@example.test']);
        config()->set('audit.alerts.dedup_store', 'missing_audit_cache_store');
        Mail::fake();
        Log::spy();

        $secondaryNotifier = Mockery::mock(AuditIncidentSecondaryNotifier::class);
        $secondaryNotifier->shouldNotReceive('notify');
        $this->app->instance(AuditIncidentSecondaryNotifier::class, $secondaryNotifier);

        $previousDefault = config('database.default');
        config()->set('database.default', 'missing_audit_database');

        try {
            $this->app->make(AuditIncidentReporter::class)->report($this->incident());
        } finally {
            config()->set('database.default', $previousDefault);
        }

        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->hasTo('fallback@example.test'),
        );

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => $message === 'audit_alert_deduplication_unavailable')
            ->once();
    }

    public function test_smtp_failure_is_reported_technically_without_recursion(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        config()->set('audit.alerts.mailer', 'log');

        Mail::fake();
        Log::spy();

        $this->app->make(AuditIncidentReporter::class)->report($this->incident());

        Mail::assertNothingSent();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => $message === 'audit_alert_mail_delivery_failed')
            ->once();
    }

    public function test_filament_failure_does_not_prevent_smtp_alert(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $admin = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $this->actingAs($admin);

        $authorization = Mockery::mock(AuthorizationService::class);
        $authorization->shouldReceive('hasRole')
            ->andThrow(new RuntimeException('Filament indisponible'));
        $this->app->instance(AuthorizationService::class, $authorization);

        Mail::fake();
        Log::spy();

        $this->app->make(AuditIncidentReporter::class)->report($this->incident());

        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->hasTo($admin->email),
        );

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => $message === 'audit_alert_secondary_channel_unavailable')
            ->once();
    }

    public function test_filament_notifications_are_reserved_to_technical_admin_users(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $admin = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $management = $this->userWithRole(SystemRole::Management, 'manager@example.test');
        $employee = $this->userWithRole(SystemRole::Employee, 'employee@example.test');

        $notifier = $this->app->make(AuditFilamentIncidentNotifier::class);
        $mailbox = $this->app->make(NotificationMailbox::class);
        $incident = $this->incident();

        $this->assertFalse($notifier->notify($incident));

        $this->actingAs($management);
        $this->assertFalse($notifier->notify($incident));

        $this->actingAs($employee);
        $this->assertFalse($notifier->notify($incident));

        $this->assertFalse($mailbox->hasPendingNotifications());

        $this->actingAs($admin);
        $this->assertTrue($notifier->notify($incident));
        $this->assertTrue($mailbox->hasPendingNotifications());
    }

    public function test_alert_email_contains_only_allowed_sanitized_fields(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        Mail::fake();

        $correlationId = (string) Str::uuid();
        $incident = AuditIncident::critical(
            code: AuditIncidentCode::AuditWriteFailed,
            action: 'user.created',
            summary: 'IBAN FR76 3000 6000 0112 3456 7890 189 BIC AGRIFRPP '
                .'email alice@example.test login=john.doe password=Secret123 '
                .'SELECT * FROM users',
            correlationId: $correlationId,
            environment: 'production',
        );

        $this->app->make(AuditIncidentReporter::class)->report($incident);

        $mail = Mail::sent(AuditIncidentNotification::class)->first();
        $this->assertInstanceOf(AuditIncidentNotification::class, $mail);

        $rendered = $mail->render();

        foreach ([
            'FR76 3000 6000 0112 3456 7890 189',
            'AGRIFRPP',
            'alice@example.test',
            'john.doe',
            'Secret123',
            'SELECT * FROM users',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $rendered);
        }

        $this->assertStringContainsString('CRITICAL', $rendered);
        $this->assertStringContainsString('audit_write_failed', $rendered);
        $this->assertStringContainsString('production', $rendered);
        $this->assertStringContainsString($correlationId, $rendered);
        $this->assertStringContainsString('user.created', $rendered);
        $this->assertStringContainsString('Dégradé', $rendered);
    }
}
