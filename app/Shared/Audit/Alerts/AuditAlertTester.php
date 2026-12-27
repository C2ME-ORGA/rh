<?php

namespace App\Shared\Audit\Alerts;

use App\Shared\Audit\Data\AuditIncident;
use App\Shared\Audit\Enums\AuditIncidentCode;
use App\Shared\Audit\Support\AuditUuid;
use Throwable;

final class AuditAlertTester
{
    public function __construct(
        private readonly AuditAlertRecipientResolver $recipients,
        private readonly AuditAlertMailer $mailer,
    ) {}

    public function incident(): AuditIncident
    {
        return AuditIncident::warning(
            code: AuditIncidentCode::AlertTest,
            action: 'audit.alert_test',
            summary: 'Test manuel du circuit d’alerte Audit — aucun événement métier.',
            correlationId: AuditUuid::generate(),
        );
    }

    /**
     * @return array{recipients: list<string>, source: string, database_available: bool}
     */
    public function resolveRecipients(): array
    {
        return $this->recipients->resolveDetails(false);
    }

    /**
     * @param  list<string>  $recipients
     * @return array{sent: list<string>, failed: list<string>, errors: array<string, string>}
     */
    public function send(AuditIncident $incident, array $recipients): array
    {
        $sent = [];
        $failed = [];
        $errors = [];

        foreach ($recipients as $recipient) {
            try {
                $this->mailer->send($incident, $recipient);
                $sent[] = $recipient;
            } catch (Throwable $exception) {
                $failed[] = $recipient;
                $errors[$recipient] = class_basename($exception);
            }
        }

        return [
            'sent' => $sent,
            'failed' => $failed,
            'errors' => $errors,
        ];
    }
}
