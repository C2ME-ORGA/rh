<?php

namespace App\Shared\Audit\Support;

use App\Shared\Audit\Exceptions\AuditTransactionException;
use Illuminate\Database\Connection;

/**
 * État partagé, pendant une transaction racine gérée par
 * AuditTransactionManager, qui rend explicite la connexion contrôlée et
 * interdit les opérations hors de cette connexion ou la fermeture prématurée
 * de la transaction racine.
 */
final class AuditTransactionContext
{
    private ?string $controlledConnectionName = null;

    private bool $managerControl = false;

    public function isActive(): bool
    {
        return $this->controlledConnectionName !== null;
    }

    public function begin(string $connectionName): void
    {
        if ($this->isActive()) {
            throw new AuditTransactionException(
                "Une transaction Audit contrôlée est déjà active sur la connexion {$this->controlledConnectionName}. "
                .'Les transactions imbriquées ne sont pas supportées par AuditTransactionManager::run().',
            );
        }

        $this->controlledConnectionName = $connectionName;
        $this->managerControl = false;
    }

    public function end(): void
    {
        $this->controlledConnectionName = null;
        $this->managerControl = false;
    }

    public function controlledConnectionName(): ?string
    {
        return $this->controlledConnectionName;
    }

    public function assertConnectionAllowed(Connection $connection): void
    {
        if (! $this->isActive()) {
            return;
        }

        if ($connection->getName() !== $this->controlledConnectionName) {
            throw new AuditTransactionException(
                'Opération multi-connexions refusée : la transaction Audit contrôlée utilise la connexion '
                ."{$this->controlledConnectionName}, mais une requête a été tentée sur la connexion "
                ."{$connection->getName()}. Toutes les écritures et lectures métier doivent utiliser la connexion "
                .'transmise par AuditTransactionManager::run().',
            );
        }
    }

    public function assertMayCloseRootTransaction(Connection $connection): void
    {
        if (! $this->isActive() || $this->managerControl) {
            return;
        }

        if ($connection->getName() !== $this->controlledConnectionName) {
            return;
        }

        if ($connection->transactionLevel() <= 1) {
            throw new AuditTransactionException(
                'L’opération métier ne peut pas valider ni annuler la transaction racine contrôlée par '
                .'AuditTransactionManager. Elle doit utiliser la connexion transmise sans fermer la transaction.',
            );
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function runManagerAction(callable $callback): mixed
    {
        $previous = $this->managerControl;
        $this->managerControl = true;

        try {
            return $callback();
        } finally {
            $this->managerControl = $previous;
        }
    }
}
