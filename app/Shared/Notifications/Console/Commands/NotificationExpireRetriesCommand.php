<?php

namespace App\Shared\Notifications\Console\Commands;

use App\Shared\Notifications\Services\NotificationMaintenanceService;
use Throwable;

final class NotificationExpireRetriesCommand extends AbstractNotificationCommand
{
    protected $signature = 'notifications:expire-retries
                            {--limit= : Nombre maximal de distributions examinées (entier strictement positif)}
                            {--json : Produit une sortie JSON exploitable par un script}';

    protected $description = 'Expire les distributions ayant dépassé leurs limites de retry';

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
            $expired = $maintenance->expireExhaustedRetries($parsedLimit['limit']);
        } catch (Throwable) {
            return $this->executionError(
                $json,
                'L’expiration des reprises de notification est indisponible.',
            );
        }

        if ($json) {
            return $this->writeJson([
                'status' => 'success',
                'expired' => $expired,
            ]) ? self::SUCCESS : self::INVALID;
        }

        $this->info('Retries expirés : '.$expired);

        return self::SUCCESS;
    }
}
