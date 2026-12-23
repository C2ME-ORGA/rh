<?php

namespace App\Shared\Audit\Enums;

enum AuditIncidentCode: string
{
    case AuditWriteFailed = 'audit_write_failed';
    case AuditRollbackFailed = 'audit_rollback_failed';
    case AuditFailureEventRecordingFailed = 'audit_failure_event_recording_failed';
    case AuditCorruptionDetected = 'audit_corruption_detected';
    case AlertMailDeliveryFailed = 'audit_alert_mail_delivery_failed';
    case AlertNoRecipient = 'audit_alert_no_recipient';
    case AlertSecondaryChannelUnavailable = 'audit_alert_secondary_channel_unavailable';
    case AlertTest = 'audit_alert_test';
    case AuditBackupFailed = 'audit_backup_failed';
    case AuditBackupVerificationFailed = 'audit_backup_verification_failed';
    case AuditBackupRestoreFailed = 'audit_backup_restore_failed';

    public function severity(): AuditIncidentSeverity
    {
        return match ($this) {
            self::AuditWriteFailed,
            self::AuditRollbackFailed,
            self::AuditFailureEventRecordingFailed,
            self::AuditCorruptionDetected,
            self::AuditBackupFailed,
            self::AuditBackupVerificationFailed,
            self::AuditBackupRestoreFailed => AuditIncidentSeverity::Critical,
            self::AlertMailDeliveryFailed,
            self::AlertNoRecipient,
            self::AlertSecondaryChannelUnavailable,
            self::AlertTest => AuditIncidentSeverity::Warning,
        };
    }

    public function nature(): string
    {
        return match ($this) {
            self::AuditWriteFailed => 'Échec d’écriture Audit',
            self::AuditRollbackFailed => 'Échec de rollback Audit',
            self::AuditFailureEventRecordingFailed => 'Impossible d’enregistrer un événement d’échec Audit',
            self::AuditCorruptionDetected => 'Corruption ou incohérence Audit détectée',
            self::AlertMailDeliveryFailed => 'Échec d’envoi d’un e-mail d’alerte',
            self::AlertNoRecipient => 'Aucun destinataire technical_admin disponible',
            self::AlertSecondaryChannelUnavailable => 'Canal secondaire d’alerte indisponible',
            self::AlertTest => 'Test manuel du circuit d’alerte Audit',
            self::AuditBackupFailed => 'Échec de la sauvegarde Audit',
            self::AuditBackupVerificationFailed => 'Échec de vérification d’une sauvegarde Audit',
            self::AuditBackupRestoreFailed => 'Échec de restauration d’une sauvegarde Audit',
        };
    }
}
