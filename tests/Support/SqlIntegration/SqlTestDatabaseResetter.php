<?php

namespace Tests\Support\SqlIntegration;

use Illuminate\Database\Connection;
use PDO;
use ReflectionProperty;
use RuntimeException;
use Throwable;

final readonly class SqlTestDatabaseResetter
{
    public function __construct(
        private SqlServerGuard $guard,
    ) {}

    /**
     * Refuse toute remise à zéro tant que l'instance et son autorisation ne
     * sont pas vérifiées sur la connexion réellement utilisée, puis restaure
     * uniquement le marqueur après succès sur la même instance.
     */
    public function reset(Connection $connection, callable $reset): void
    {
        if ($connection->hasDirectConnection()) {
            throw new RuntimeException(
                'Connexion SQL directe interdite pendant la remise à zéro des tests.',
            );
        }

        $pdo = $this->currentPdo($connection);
        $expectedIdentity = $this->guard->verifyPdo($pdo);
        $expectedFingerprint = $expectedIdentity['server_fingerprint'];

        $originalReadPdo = $connection->getRawReadPdo();
        $originalReconnector = self::reconnectorOf($connection);

        $connection->setPdo($pdo)->setReadPdo($pdo);
        $connection->setReconnector(function (Connection $target) use ($expectedFingerprint): void {
            $freshPdo = $this->guard->reconnectVerifiedInstance($expectedFingerprint);
            $target->setPdo($freshPdo)->setReadPdo($freshPdo);
        });

        try {
            $currentPdo = $this->currentPdo($connection);

            if ($currentPdo !== $pdo) {
                throw new RuntimeException(
                    'Connexion SQL modifiée avant la remise à zéro : opération destructive refusée.',
                );
            }

            $this->guard->verifySameAuthorizedInstance($currentPdo, $expectedFingerprint);
            $reset();
            $postResetPdo = $this->currentPdo($connection);
            $this->guard->restoreAuthorizationAfterReset($postResetPdo, $expectedFingerprint);
        } finally {
            self::restoreReconnector($connection, $originalReconnector);
            $connection->setReadPdo($originalReadPdo);
        }
    }

    private function currentPdo(Connection $connection): PDO
    {
        try {
            $pdo = $connection->getPdo();
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Connexion SQL de test indisponible pendant la remise à zéro.',
                0,
                $exception,
            );
        }

        if (! $pdo instanceof PDO) {
            throw new RuntimeException(
                'Connexion SQL de test indisponible pendant la remise à zéro.',
            );
        }

        return $pdo;
    }

    private static function reconnectorOf(Connection $connection): mixed
    {
        return (new ReflectionProperty(Connection::class, 'reconnector'))->getValue($connection);
    }

    private static function restoreReconnector(Connection $connection, mixed $reconnector): void
    {
        (new ReflectionProperty(Connection::class, 'reconnector'))->setValue($connection, $reconnector);
    }
}
