<?php

namespace Tests\Feature\Shared\Audit;

use App\Shared\Audit\Alerts\AuditAlertDeduplicator;
use App\Shared\Audit\Alerts\AuditIncidentNotification;
use App\Shared\Audit\Alerts\AuditIncidentReporter;
use App\Shared\Audit\Data\AuditIncident;
use App\Shared\Audit\Enums\AuditAlertState;
use App\Shared\Audit\Enums\AuditIncidentCode;
use App\Shared\Audit\Enums\AuditIncidentSeverity;
use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AuditAlertDeduplicationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'audit.alerts.dedup_store' => 'array',
            'audit.alerts.reminder_seconds' => 900,
            'audit.alerts.mailer' => 'array',
            'audit.alerts.fallback_recipients' => ['ops@example.test'],
        ]);

        Mail::fake();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-23 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    private function incident(
        AuditIncidentCode $code = AuditIncidentCode::AuditWriteFailed,
        ?AuditIncidentSeverity $severity = null,
        string $environment = 'production',
    ): AuditIncident {
        return new AuditIncident(
            code: $code,
            severity: $severity,
            action: 'user.created',
            summary: 'Exception technique : QueryException.',
            environment: $environment,
            occurredAt: CarbonImmutable::now(),
        );
    }

    private function report(AuditIncident $incident): void
    {
        $this->app->make(AuditIncidentReporter::class)->report($incident);
    }

    public function test_logical_key_matches_the_specification(): void
    {
        $deduplicator = $this->app->make(AuditAlertDeduplicator::class);

        $this->assertSame(
            'audit-alert:production:audit_write_failed:user.created',
            $deduplicator->logicalKey($this->incident()),
        );

        $withoutAction = new AuditIncident(
            code: AuditIncidentCode::AlertNoRecipient,
            environment: 'production',
        );

        $this->assertSame(
            'audit-alert:production:audit_alert_no_recipient:system',
            $deduplicator->logicalKey($withoutAction),
        );
    }

    public function test_first_occurrence_is_sent_immediately_and_duplicate_before_15_minutes_is_suppressed(): void
    {
        $this->report($this->incident());
        Mail::assertSentCount(1);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(14));
        $this->report($this->incident());

        Mail::assertSentCount(1);
    }

    public function test_reminder_is_sent_after_15_minutes(): void
    {
        $this->report($this->incident());
        Mail::assertSentCount(1);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(15));
        $this->report($this->incident());

        Mail::assertSentCount(2);
    }

    public function test_severity_change_triggers_an_immediate_alert(): void
    {
        $this->report($this->incident(severity: AuditIncidentSeverity::Critical));
        Mail::assertSentCount(1);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
        $this->report($this->incident(severity: AuditIncidentSeverity::Warning));

        Mail::assertSentCount(2);
        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->incident->severity === AuditIncidentSeverity::Warning,
        );
    }

    public function test_nature_change_triggers_an_immediate_alert(): void
    {
        $this->report($this->incident(AuditIncidentCode::AuditWriteFailed));
        Mail::assertSentCount(1);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
        $this->report($this->incident(AuditIncidentCode::AuditRollbackFailed));

        Mail::assertSentCount(2);
        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->incident->code === AuditIncidentCode::AuditRollbackFailed,
        );
    }

    public function test_confirmed_recovery_sends_one_alert_and_recurrence_alerts_immediately(): void
    {
        $this->report($this->incident());
        $this->report($this->incidentWithState(AuditAlertState::Restored));

        Mail::assertSentCount(2);
        Mail::assertSent(
            AuditIncidentNotification::class,
            fn (AuditIncidentNotification $mail): bool => $mail->incident->state === AuditAlertState::Restored,
        );

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(1));
        $this->report($this->incidentWithState(AuditAlertState::Restored));
        Mail::assertSentCount(2);

        $this->report($this->incident());
        Mail::assertSentCount(3);
    }

    public function test_deduplication_decision_and_update_run_inside_an_atomic_lock(): void
    {
        $store = new class extends ArrayStore
        {
            public int $lockRequests = 0;

            public function lock($name, $seconds = 0, $owner = null)
            {
                $this->lockRequests++;

                return parent::lock($name, $seconds, $owner);
            }
        };

        Cache::extend('audit-lock-test', fn () => new Repository($store));
        config()->set('cache.stores.audit-lock-test', ['driver' => 'audit-lock-test']);
        config()->set('audit.alerts.dedup_store', 'audit-lock-test');

        $this->report($this->incident());
        $this->report($this->incident());

        $this->assertSame(2, $store->lockRequests);
    }

    private function incidentWithState(AuditAlertState $state): AuditIncident
    {
        return $this->incident()->withState($state);
    }
}
