<?php

namespace App\Shared\Audit\Enums;

enum AuditFailureReason: string
{
    case AuthorizationDenied = 'authorization_denied';
    case AuthenticationFailed = 'authentication_failed';
    case ValidationFailed = 'validation_failed';
    case OperationFailed = 'operation_failed';
    case TechnicalError = 'technical_error';
}
