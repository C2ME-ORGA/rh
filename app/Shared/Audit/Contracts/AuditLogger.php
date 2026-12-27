<?php

namespace App\Shared\Audit\Contracts;

use App\Shared\Audit\Data\AuditEventData;

interface AuditLogger
{
    /**
     * Record an audit event.
     *
     * Persistence failures must not be swallowed: the exception is propagated
     * so the caller can roll back its business transaction or escalate it.
     */
    public function record(AuditEventData $event): void;
}
