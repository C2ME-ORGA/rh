<?php

namespace App\Shared\Notifications\Console\Commands;

use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Services\NotificationOperationalStatusService;
use Throwable;

final class NotificationStatusCommand extends AbstractNotificationCommand
{
    protected $signature = 'notifications:status
                            {--json : Produit une sortie JSON exploitable par un script}';

    protected $description = 'Affiche une synthèse technique du registre de notifications';

    public function handle(NotificationOperationalStatusService $status): int
    {
        $json = (bool) $this->option('json');

        if (($error = $this->ensureCli($json)) !== null) {
            return $error;
        }

        try {
            $snapshot = $status->snapshot();
        } catch (Throwable) {
            return $this->executionError($json, 'Le diagnostic des notifications est indisponible.');
        }

        if ($json) {
            return $this->writeJson([
                'status' => 'success',
                'requests' => $snapshot['requests'],
                'attempts' => $snapshot['attempts'],
                'distributions_total' => $snapshot['distributions_total'],
                'distributions' => $snapshot['distributions'],
                'overdue' => $snapshot['overdue'],
                'stale' => $snapshot['stale'],
                'uncertain' => $snapshot['uncertain'],
                'last_maintenance_at' => $snapshot['last_maintenance_at'],
            ]) ? self::SUCCESS : self::INVALID;
        }

        $rows = [
            ['Demandes', (string) $snapshot['requests']],
            ['Tentatives', (string) $snapshot['attempts']],
            ['Distributions', (string) $snapshot['distributions_total']],
        ];

        foreach (NotificationDistributionStatus::cases() as $distributionStatus) {
            $rows[] = [
                'Distribution '.$distributionStatus->value,
                (string) ($snapshot['distributions'][$distributionStatus->value] ?? 0),
            ];
        }

        $rows[] = ['Distributions en retard', (string) $snapshot['overdue']];
        $rows[] = ['Distributions stale', (string) $snapshot['stale']];
        $rows[] = ['Distributions uncertain', (string) $snapshot['uncertain']];
        $rows[] = ['Dernier cycle de maintenance', $snapshot['last_maintenance_at'] ?? 'indisponible'];

        $this->line('État technique du registre de notifications');
        $this->table(['Indicateur', 'Valeur'], $rows);

        return self::SUCCESS;
    }
}
