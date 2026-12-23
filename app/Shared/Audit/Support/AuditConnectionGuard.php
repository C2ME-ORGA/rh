<?php

namespace App\Shared\Audit\Support;

use App\Shared\Audit\Exceptions\AuditConfigurationException;
use App\Shared\Audit\Exceptions\AuditTransactionException;
use App\Shared\Audit\Models\AuditActivity;
use Illuminate\Support\Facades\DB;

/**
 * Vérifie que les écritures Audit et les opérations métier partagent la même
 * connexion et qu'aucune transaction concurrente sur une autre connexion ne
 * rend l'atomicité incertaine.
 */
final class AuditConnectionGuard
{
    public function auditConnectionName(): string
    {
        return (new AuditActivity)->getConnection()->getName();
    }

    public function assertAuditConnection(?string $connection = null): string
    {
        $auditConnection = $this->auditConnectionName();

        if ($connection !== null && $connection !== $auditConnection) {
            throw new AuditConfigurationException(
                "Configuration Audit dangereuse : l’opération métier utilise la connexion {$connection} "
                ."alors que les écritures Audit utilisent la connexion {$auditConnection}. "
                .'Les deux doivent partager la même connexion pour garantir l’atomicité.',
            );
        }

        return $auditConnection;
    }

    /**
     * Refuse dès qu'une transaction active existe sur une autre connexion que
     * la connexion Audit, ou lorsque plusieurs connexions sont engagées dans
     * des transactions simultanées : il est alors impossible de garantir que
     * l'événement Audit sera validé ou annulé avec l'opération métier.
     */
    public function assertNoConflictingActiveTransactions(?string $connection = null): void
    {
        $auditConnection = $this->assertAuditConnection($connection);
        $activeConnections = $this->activeConnectionNames();

        if ($activeConnections === []) {
            return;
        }

        if (! in_array($auditConnection, $activeConnections, true)) {
            throw new AuditConfigurationException(
                "Configuration Audit dangereuse : une transaction est active sur la connexion {$activeConnections[0]} "
                ."alors que l’écriture Audit utiliserait la connexion {$auditConnection}. "
                .'Refus de prétendre garantir l’atomicité entre des connexions différentes.',
            );
        }

        if (count($activeConnections) > 1) {
            throw new AuditConfigurationException(
                'Configuration Audit dangereuse : plusieurs connexions ('
                .implode(', ', $activeConnections)
                .') ont des transactions actives simultanément. L’atomicité métier/Audit ne peut pas être garantie.',
            );
        }
    }

    /**
     * Exige l'absence totale de transaction active, y compris sur la
     * connexion Audit, avant de démarrer une transaction racine indépendante
     * (run() ou recordFailure()). Une transaction externe ne peut pas garantir
     * qu'un rollback ultérieur n'annulera pas l'événement d'échec.
     */
    public function assertNoActiveTransactions(?string $connection = null, string $operation = 'opération Audit'): void
    {
        $auditConnection = $this->assertAuditConnection($connection);
        $activeConnections = $this->activeConnectionNames();

        if ($activeConnections === []) {
            return;
        }

        throw new AuditTransactionException(
            'Transaction externe active sur la connexion '.implode(', ', $activeConnections).' : '
            ."{$operation} exige une transaction racine sans transaction préalable sur la connexion Audit "
            ."{$auditConnection} ni sur aucune autre connexion. "
            .'Effectuez le rollback complet puis appelez recordFailure() si un événement d’échec doit être conservé.',
        );
    }

    /**
     * Vérifie, pendant une transaction contrôlée, qu'aucune autre connexion
     * n'a ouvert de transaction concurrente.
     */
    public function assertOnlyConnectionHasActiveTransaction(string $connectionName): void
    {
        $unexpected = array_values(array_diff($this->activeConnectionNames(), [$connectionName]));

        if ($unexpected === []) {
            return;
        }

        throw new AuditTransactionException(
            'Opération multi-connexions refusée : une transaction est active sur la connexion '
            .implode(', ', $unexpected)." alors que la transaction Audit contrôlée utilise la connexion {$connectionName}.",
        );
    }

    /**
     * @return list<string>
     */
    public function activeConnectionNames(): array
    {
        $activeConnections = [];

        foreach (DB::getConnections() as $name => $databaseConnection) {
            if ($databaseConnection->transactionLevel() > 0) {
                $activeConnections[] = (string) $name;
            }
        }

        return $activeConnections;
    }
}
