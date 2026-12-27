<?php

namespace App\Shared\Audit\Backup;

use Throwable;

final class BackupFailureMessage
{
    public static function reason(Throwable $exception): string
    {
        if ($exception instanceof BackupException) {
            $message = trim($exception->getMessage());

            if ($message !== '' && preg_match('//u', $message) === 1) {
                $message = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $message) ?? $message;
                $message = trim($message);

                if (mb_strlen($message) > 240) {
                    $message = mb_substr($message, 0, 239).'…';
                }

                if ($message !== '') {
                    return $message;
                }
            }
        }

        return 'Erreur technique ('.class_basename($exception).').';
    }
}
