<?php

namespace App\Shared\Notifications\Console\Commands;

use App\Shared\Notifications\Services\NotificationMaintenanceService;
use Throwable;

final class NotificationMaintenanceCommand extends AbstractNotificationCommand
{
    protected $signature = 'notifications:maintenance
                            {--limit= : Nombre maximal d’éléments traités par phase (entier strictement positif)}
                            {--json : Produit une sortie JSON exploitable par un script}';

    protected $description = 'Exécute un cycle complet de maintenance des notifications';

    public function handle(NotificationMaintenanceService $maintenance): int
    {
        $json = (bool) $this->option('json');

        if (($error = $this->ensureCli($json)) !== null) {
            return $error;
        }

        $parsedLimit = $this->parseLimitOption();

        if (! $parsedLimit['valid']) {
            return $this->executionError(
                $json,
                'Option --limit invalide : entier strictement positif attendu.',
                self::INVALID,
            );
        }

        try {
            $counts = $maintenance->run($parsedLimit['limit']);
        } catch (Throwable) {
            return $this->executionError($json, 'La maintenance des notifications est indisponible.');
        }

        if ($json) {
            return $this->writeJson([
                'status' => 'success',
                'expired' => $counts['expired'],
                'reconciled' => $counts['reconciled'],
                'dispatched' => $counts['dispatched'],
            ]) ? self::SUCCESS : self::INVALID;
        }

        $this->info('Maintenance des notifications terminée.');
        $this->line('Retries expirés : '.$counts['expired']);
        $this->line('Distributions réconciliées : '.$counts['reconciled']);
        $this->line('Distributions dispatchées : '.$counts['dispatched']);

        return self::SUCCESS;
    }
}
