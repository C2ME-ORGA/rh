<?php

namespace App\Shared\Notifications\Console\Commands;

use App\Shared\Notifications\Services\NotificationReconciliationService;
use Throwable;

final class NotificationReconcileCommand extends AbstractNotificationCommand
{
    protected $signature = 'notifications:reconcile
                            {--limit= : Nombre maximal de distributions examinées (entier strictement positif)}
                            {--json : Produit une sortie JSON exploitable par un script}';

    protected $description = 'Exécute les contrôles de réconciliation automatique des distributions bloquées';

    public function handle(NotificationReconciliationService $reconciliation): int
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
            $reconciled = $reconciliation->reconcileStaleProcessing($parsedLimit['limit']);
        } catch (Throwable) {
            return $this->executionError($json, 'La réconciliation des notifications est indisponible.');
        }

        if ($json) {
            return $this->writeJson([
                'status' => 'success',
                'reconciled' => $reconciled,
            ]) ? self::SUCCESS : self::INVALID;
        }

        $this->info('Distributions réconciliées : '.$reconciled);

        return self::SUCCESS;
    }
}
