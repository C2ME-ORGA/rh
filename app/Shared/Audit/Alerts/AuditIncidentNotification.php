<?php

namespace App\Shared\Audit\Alerts;

use App\Shared\Audit\Data\AuditIncident;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class AuditIncidentNotification extends Mailable
{
    public function __construct(
        public readonly AuditIncident $incident,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: sprintf(
                '[%s] Alerte Audit — %s',
                $this->incident->severity->label(),
                $this->incident->code->value,
            ),
        );
    }

    public function content(): Content
    {
        return new Content(
            text: 'emails.audit-incident',
        );
    }
}
