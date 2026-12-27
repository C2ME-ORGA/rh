<?php

namespace Tests\Unit\Shared\Audit;

use App\Shared\Audit\Data\AuditIncident;
use App\Shared\Audit\Enums\AuditAlertState;
use App\Shared\Audit\Enums\AuditIncidentCode;
use App\Shared\Audit\Enums\AuditIncidentSeverity;
use App\Shared\Audit\Support\AuditUuid;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuditIncidentTest extends TestCase
{
    public function test_critical_incident_uses_stable_code_nature_and_severity(): void
    {
        $now = CarbonImmutable::now()->subMinute();
        $incident = AuditIncident::critical(
            code: AuditIncidentCode::AuditWriteFailed,
            action: 'user.created',
            summary: 'Exception technique : QueryException.',
            correlationId: $correlationId = (string) Str::uuid(),
            environment: 'production',
            occurredAt: $now,
        );

        $this->assertSame(AuditIncidentCode::AuditWriteFailed, $incident->code);
        $this->assertSame('audit_write_failed', $incident->code->value);
        $this->assertSame(AuditIncidentSeverity::Critical, $incident->severity);
        $this->assertSame('Échec d’écriture Audit', $incident->nature);
        $this->assertSame(AuditAlertState::Degraded, $incident->state);
        $this->assertSame('user.created', $incident->action);
        $this->assertSame('production', $incident->environment);
        $this->assertSame($correlationId, $incident->correlationId);
        $this->assertSame($now->getTimestamp(), $incident->occurredAt->getTimestamp());
        $this->assertSame('Exception technique : QueryException.', $incident->summary);
    }

    public function test_warning_and_restored_factories_set_expected_state(): void
    {
        $warning = AuditIncident::warning(
            code: AuditIncidentCode::AlertMailDeliveryFailed,
            action: 'audit.alerts',
            environment: 'production',
        );
        $restored = AuditIncident::restored(
            code: AuditIncidentCode::AuditWriteFailed,
            action: 'user.created',
            environment: 'production',
        );

        $this->assertSame(AuditIncidentSeverity::Warning, $warning->severity);
        $this->assertSame(AuditAlertState::Degraded, $warning->state);
        $this->assertSame(AuditAlertState::Restored, $restored->state);
    }

    public function test_sensitive_data_is_removed_from_summary(): void
    {
        $summary = 'Frais Alice Martin IBAN FR76 3000 6000 0112 3456 7890 189 BIC AGRIFRPP '
            .'email alice@example.test login=john.doe password=Secret123 token=abc123 '
            .'SELECT * FROM users #0 /app/file.php(12)';

        $incident = AuditIncident::critical(
            code: AuditIncidentCode::AuditCorruptionDetected,
            action: 'user.updated',
            summary: $summary,
            environment: 'production',
        );

        foreach ([
            'Alice Martin',
            'FR76 3000 6000 0112 3456 7890 189',
            'AGRIFRPP',
            'alice@example.test',
            'john.doe',
            'Secret123',
            'abc123',
            'SELECT * FROM users',
            '/app/file.php',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $incident->summary);
        }

        $this->assertNotSame('', $incident->summary);
    }

    public function test_invalid_action_correlation_and_environment_are_not_preserved(): void
    {
        $incident = AuditIncident::critical(
            code: AuditIncidentCode::AuditWriteFailed,
            action: 'Invalid Action!',
            correlationId: 'not-a-uuid',
            environment: 'bad environment',
        );

        $this->assertNull($incident->action);
        $this->assertNull($incident->correlationId);
        $this->assertSame('unknown', $incident->environment);
        $this->assertSame('Incident Audit : Échec d’écriture Audit.', $incident->summary);
    }

    public function test_with_correlation_id_and_state_return_new_immutable_incidents(): void
    {
        $correlationId = (string) Str::uuid();
        $incident = AuditIncident::critical(
            code: AuditIncidentCode::AuditWriteFailed,
            action: 'user.created',
            environment: 'production',
        );

        $withCorrelation = $incident->withCorrelationId($correlationId);
        $restored = $withCorrelation->withState(AuditAlertState::Restored);

        $this->assertNull($incident->correlationId);
        $this->assertSame($correlationId, $withCorrelation->correlationId);
        $this->assertTrue(AuditUuid::isValid($withCorrelation->correlationId));
        $this->assertSame(AuditAlertState::Restored, $restored->state);
        $this->assertSame($correlationId, $restored->correlationId);
    }
}
