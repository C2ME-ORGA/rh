<?php

namespace App\Shared\Notifications\Console\Commands;

use App\Shared\Notifications\Services\NotificationDistributionScheduler;
use Throwable;

final class NotificationDispatchDueCommand extends AbstractNotificationCommand
{
    protected $signature = 'notifications:dispatch-due
                            {--limit= : Nombre maximal de distributions examinées (entier strictement positif)}
                            {--json : Produit une sortie JSON exploitable par un script}';

    protected $description = 'Réexpédie les distributions dont le dispatch doit être repris';

    public function handle(NotificationDistributionScheduler $scheduler): int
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
            $dispatched = $scheduler->dispatchDue($parsedLimit['limit']);
        } catch (Throwable) {
            return $this->executionError($json, 'Le dispatch des notifications est indisponible.');
        }

        if ($json) {
            return $this->writeJson([
                'status' => 'success',
                'dispatched' => $dispatched,
            ]) ? self::SUCCESS : self::INVALID;
        }

        $this->info('Distributions dispatchées : '.$dispatched);

        return self::SUCCESS;
    }
}
