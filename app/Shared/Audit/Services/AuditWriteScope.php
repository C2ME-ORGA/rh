<?php

namespace App\Shared\Audit\Services;

use App\Shared\Audit\Models\AuditActivity;
use LogicException;

/**
 * Capacité interne d'écriture Audit.
 *
 * La classe est finale, non instanciable publiquement et n'est jamais
 * enregistrée dans le conteneur Laravel. Aucune méthode publique n'est exposée :
 * l'ouverture de la capacité est réalisée exclusivement par SpatieAuditLogger
 * via une closure liée à cette portée, pour une instance précise
 * d'AuditActivity et pour une seule insertion. Les modèles et builders ne
 * peuvent que vérifier/consommer cette autorisation via des closures liées à
 * la portée protégée de cette classe.
 *
 * Frontière de sécurité PHP : du code PHP malveillant exécuté dans le même
 * processus pourrait toujours utiliser Reflection ou Closure::bind pour
 * atteindre des membres protégés/privés. Cette classe supprime toute API
 * publique et toute résolution par conteneur permettant d'ouvrir une écriture
 * Audit.
 *
 * @internal
 */
final class AuditWriteScope
{
    private static ?AuditActivity $authorizedActivity = null;

    private static bool $queryInsertAllowed = false;

    private static bool $insertConsumed = false;

    private function __construct() {}

    /**
     * Ouverture réservée au logger via la closure liée à cette portée.
     */
    protected static function begin(AuditActivity $activity): void
    {
        if (self::$authorizedActivity !== null) {
            throw new LogicException(
                'Une autorisation d’écriture Audit est déjà active : les insertions imbriquées sont interdites.',
            );
        }

        self::$authorizedActivity = $activity;
        self::$queryInsertAllowed = false;
        self::$insertConsumed = false;
    }

    protected static function end(): void
    {
        self::$authorizedActivity = null;
        self::$queryInsertAllowed = false;
        self::$insertConsumed = false;
    }

    protected static function isSaveAuthorized(AuditActivity $activity): bool
    {
        return self::$authorizedActivity === $activity && ! self::$insertConsumed;
    }

    protected static function allowBuilderInsert(AuditActivity $activity): bool
    {
        if (! self::isSaveAuthorized($activity) || self::$queryInsertAllowed) {
            return false;
        }

        self::$queryInsertAllowed = true;

        return true;
    }

    protected static function consumeQueryInsert(): bool
    {
        if (! self::$queryInsertAllowed || self::$insertConsumed) {
            return false;
        }

        self::$queryInsertAllowed = false;
        self::$insertConsumed = true;

        return true;
    }
}
