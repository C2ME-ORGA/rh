Gravité : {{ $incident->severity->label() }}
Code : {{ $incident->code->value }}
Nature : {{ $incident->nature }}
Date et heure (UTC) : {{ $incident->occurredAt->utc()->format('Y-m-d H:i:s') }} UTC
Environnement : {{ $incident->environment }}
Correlation ID : {{ $incident->correlationId ?? 'Non disponible' }}
Action Audit : {{ $incident->action ?? 'Non applicable' }}
État : {{ $incident->state->label() }}
Résumé : {{ $incident->summary }}
