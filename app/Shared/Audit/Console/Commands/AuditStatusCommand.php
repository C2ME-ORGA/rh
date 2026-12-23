<?php

namespace App\Shared\Audit\Console\Commands;

use App\Shared\Audit\Data\AuditDiagnosticCheck;
use App\Shared\Audit\Services\AuditDiagnosticsService;
use Illuminate\Console\Command;
use Throwable;

final class AuditStatusCommand extends Command
{
    protected $signature = 'audit:status';

    protected $description = 'Affiche l’état général du système Audit et des alertes';

    public function handle(AuditDiagnosticsService $diagnostics): int
    {
        try {
            $checks = $diagnostics->inspect();
        } catch (Throwable $exception) {
            $this->error('Diagnostic Audit impossible ('.class_basename($exception).').');

            return 2;
        }

        $byKey = [];

        foreach ($checks as $check) {
            $byKey[$check->key] = $check;
        }

        $storage = $byKey['activity_log'] ?? null;
        $read = $byKey['audit_read'] ?? null;
        $storageOk = $storage?->ok === true && $read?->ok === true;

        $storageStatus = $storageOk
            ? 'OK'
            : (($storage?->ok === false || $read?->ok === false) ? 'ÉCHEC' : 'NON ÉVALUÉ');

        if ($storageOk) {
            $storageSummary = 'Table activity_log et lecture des événements disponibles.';
        } else {
            $storageSummary = trim(
                ($storage === null ? '' : $storage->summary)
                .' '
                .($read === null ? '' : $read->summary),
            );
        }

        $database = $byKey['database'] ?? null;
        $dedup = $byKey['dedup_store'] ?? null;
        $alertConfig = $byKey['alert_config'] ?? null;
        $mailer = $byKey['alert_mailer'] ?? null;
        $recipients = $byKey['alert_recipients'] ?? null;

        $this->table(
            ['Composant', 'État', 'Détail'],
            [
                [
                    'Base de données',
                    $this->statusLabel($database),
                    $this->summary($database),
                ],
                [
                    'Stockage Audit',
                    $storageStatus,
                    $storageSummary !== '' ? $storageSummary : 'Contrôle indisponible.',
                ],
                [
                    'Déduplication',
                    $this->statusLabel($dedup),
                    $this->summary($dedup),
                ],
                [
                    'Configuration des alertes',
                    $this->statusLabel($alertConfig),
                    $this->summary($alertConfig),
                ],
                [
                    'Mailer d’alerte',
                    $this->statusLabel($mailer),
                    $this->summary($mailer),
                ],
                [
                    'Destinataires',
                    $this->statusLabel($recipients),
                    $this->summary($recipients),
                ],
            ],
        );

        $overallStatus = $diagnostics->overallStatus($checks);
        $this->line('État général : '.$overallStatus);

        return $overallStatus === 'opérationnel' ? self::SUCCESS : self::FAILURE;
    }

    private function statusLabel(?AuditDiagnosticCheck $check): string
    {
        return $check === null ? 'NON ÉVALUÉ' : $check->statusLabel();
    }

    private function summary(?AuditDiagnosticCheck $check): string
    {
        return $check === null ? 'Contrôle indisponible.' : $check->summary;
    }
}
