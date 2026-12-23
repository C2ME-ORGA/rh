<?php

namespace Tests\Feature\Shared\Audit;

use App\Models\User;
use App\Shared\Audit\Alerts\AuditIncidentNotification;
use App\Shared\Audit\Enums\AuditIncidentCode;
use App\Shared\Audit\Enums\AuditIncidentSeverity;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Role;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AuditAlertTestCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'audit.alerts.dedup_store' => 'array',
            'audit.alerts.reminder_seconds' => 900,
            'audit.alerts.mailer' => 'array',
            'audit.alerts.fallback_recipients' => ['ops@example.test'],
            'mail.from.address' => 'alerts@example.test',
            'mail.mailers.smtp.password' => 'smtp-secret-must-not-leak',
        ]);

        Mail::fake();
    }

    public function test_command_refuses_without_confirmation(): void
    {
        $this->artisan('audit:alert-test')
            ->expectsOutputToContain('Destinataires')
            ->expectsOutputToContain('ops@example.test')
            ->expectsConfirmation(
                'Confirmer l’envoi du test d’alerte Audit aux destinataires affichés ?',
                'no',
            )
            ->expectsOutputToContain('Test d’alerte annulé.')
            ->assertFailed();

        Mail::assertNothingSent();
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_command_refuses_non_interactive_execution_without_force(): void
    {
        $this->artisan('audit:alert-test', ['--no-interaction' => true])
            ->expectsOutputToContain('--force')
            ->assertFailed();

        Mail::assertNothingSent();
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_command_sends_test_incident_with_force_and_does_not_pollute_dedup_state(): void
    {
        Cache::store('array')->forever('audit-alert:production:audit_write_failed:user.created', [
            'severity' => 'critical',
            'nature' => 'Échec d’écriture Audit',
            'state' => 'degraded',
            'last_notified_at' => 100,
            'last_seen_at' => 100,
        ]);

        $this->artisan('audit:alert-test', ['--force' => true])
            ->expectsOutputToContain('audit_alert_test')
            ->expectsOutputToContain('ops@example.test')
            ->expectsOutputToContain('Test d’alerte envoyé avec succès à 1 destinataire(s).')
            ->assertSuccessful();

        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->hasTo('ops@example.test')
                && $mail->incident->code === AuditIncidentCode::AlertTest
                && $mail->incident->severity === AuditIncidentSeverity::Warning
                && $mail->incident->action === 'audit.alert_test',
        );

        $this->assertDatabaseCount('activity_log', 0);

        $this->assertSame([
            'severity' => 'critical',
            'nature' => 'Échec d’écriture Audit',
            'state' => 'degraded',
            'last_notified_at' => 100,
            'last_seen_at' => 100,
        ], Cache::store('array')->get('audit-alert:production:audit_write_failed:user.created'));

        $this->assertNull(
            Cache::store('array')->get('audit-alert:testing:audit_alert_test:audit.alert_test'),
        );
        $this->assertNull(
            Cache::store('array')->get('audit-alert:testing:audit_alert_test:audit.alert_test:lock'),
        );
    }

    public function test_command_sends_to_technical_admin_recipients_when_available(): void
    {
        $this->seed(AuthorizationSeeder::class);

        $admin = User::factory()->create(['email' => 'admin@example.test']);
        $role = Role::query()->where('code', SystemRole::TechnicalAdmin->value)->firstOrFail();
        $admin->role()->associate($role);
        $admin->save();

        $this->artisan('audit:alert-test', ['--force' => true])
            ->expectsOutputToContain('Source des destinataires : technical_admin')
            ->expectsOutputToContain('admin@example.test')
            ->expectsOutputToContain('Test d’alerte envoyé avec succès')
            ->assertSuccessful();

        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->hasTo('admin@example.test'),
        );
        Mail::assertNotSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->hasTo('ops@example.test'),
        );
    }

    public function test_command_returns_failure_on_real_send_error(): void
    {
        config()->set('audit.alerts.mailer', 'log');

        $this->artisan('audit:alert-test', ['--force' => true])
            ->expectsOutputToContain('Échec du test d’alerte')
            ->expectsOutputToContain('ops@example.test')
            ->assertFailed();

        Mail::assertNothingSent();
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_command_fails_when_no_recipient_is_available(): void
    {
        config()->set('audit.alerts.fallback_recipients', []);

        $this->artisan('audit:alert-test', ['--force' => true])
            ->expectsOutputToContain('Aucun destinataire d’alerte disponible.')
            ->assertFailed();

        Mail::assertNothingSent();
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_command_never_prints_configuration_secrets(): void
    {
        config()->set([
            'database.connections.sqlite.password' => 'database-secret-must-not-leak',
            'mail.mailers.smtp.password' => 'smtp-secret-must-not-leak',
        ]);

        $exitCode = Artisan::call('audit:alert-test', ['--force' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringNotContainsString('database-secret-must-not-leak', $output);
        $this->assertStringNotContainsString('smtp-secret-must-not-leak', $output);
    }
}
