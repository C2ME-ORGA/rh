<?php

namespace App\Shared\Audit\Backup;

enum BackupState: string
{
    case Initialized = 'INITIALIZED';
    case SourceReady = 'SOURCE_READY';
    case ApplicationResumed = 'APPLICATION_RESUMED';
    case Encrypted = 'ENCRYPTED';
    case Uploaded = 'UPLOADED';
    case Verified = 'VERIFIED';
    case Completed = 'COMPLETED';

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Initialized => $next === self::SourceReady,
            self::SourceReady => $next === self::ApplicationResumed,
            self::ApplicationResumed => $next === self::Encrypted,
            self::Encrypted => $next === self::Uploaded,
            self::Uploaded => $next === self::Verified,
            self::Verified => $next === self::Completed,
            self::Completed => false,
        };
    }
}
