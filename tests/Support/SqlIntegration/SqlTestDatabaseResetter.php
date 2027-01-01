<?php

namespace Tests\Support\SqlIntegration;

use PDO;
use RuntimeException;

final readonly class SqlTestDatabaseResetter
{
    public function __construct(
        private SqlServerGuard $guard,
    ) {}

    /**
     * Refuse toute remise à zéro tant que l'instance et son autorisation ne
     * sont pas vérifiées, puis restaure uniquement le marqueur après succès.
     */
    public function reset(PDO $pdo, callable $reset, ?callable $currentPdo = null): void
    {
        $this->guard->verifyPdo($pdo);

        $reset();

        $postResetPdo = $currentPdo !== null ? $currentPdo() : $pdo;

        if (! $postResetPdo instanceof PDO) {
            throw new RuntimeException(
                'Connexion SQL indisponible après remise à zéro : marqueur d’autorisation non restauré.',
            );
        }

        $this->guard->restoreAuthorizationAfterReset($postResetPdo);
    }
}
