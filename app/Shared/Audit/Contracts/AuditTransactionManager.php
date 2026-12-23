<?php

namespace App\Shared\Audit\Contracts;

use App\Shared\Audit\Data\AuditEventData;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * Encadre une opération métier et son événement Audit dans la même
 * transaction et sur la même connexion.
 *
 * Contrat transactionnel :
 * - run() exige qu'aucune transaction ne soit déjà active sur la connexion
 *   Audit (ni sur une autre connexion). Il ouvre et ferme lui-même la
 *   transaction racine.
 * - La closure métier reçoit explicitement la connexion contrôlée et doit
 *   effectuer toutes ses lectures/écritures via celle-ci. Toute requête sur
 *   une autre connexion pendant la transaction est refusée avant exécution.
 * - La closure métier ne peut pas valider ni annuler la transaction racine.
 * - En cas d'échec, la transaction est annulée, puis l'événement d'échec est
 *   écrit dans une nouvelle transaction indépendante.
 * - Si une transaction externe est déjà ouverte, l'appelant doit laisser
 *   échouer et annuler son opération, effectuer lui-même le rollback complet,
 *   puis appeler recordFailure() hors de toute transaction.
 */
interface AuditTransactionManager
{
    /**
     * @template T
     *
     * @param  Closure(ConnectionInterface): T  $operation
     * @param  Closure(T): AuditEventData  $successEvent
     * @param  (Closure(Throwable): AuditEventData)|AuditEventData|null  $failureEvent
     * @return T
     */
    public function run(
        Closure $operation,
        Closure $successEvent,
        Closure|AuditEventData|null $failureEvent = null,
        ConnectionInterface|string|null $connection = null,
    ): mixed;

    /**
     * Enregistre un événement d'échec dans une transaction indépendante après
     * rollback complet de l'opération métier. Refuse explicitement si une
     * transaction est déjà active. En cas d'échec d'écriture, l'erreur est
     * signalée au niveau critical dans les logs Laravel puis propagée.
     */
    public function recordFailure(
        AuditEventData $failureEvent,
        ConnectionInterface|string|null $connection = null,
    ): void;
}
