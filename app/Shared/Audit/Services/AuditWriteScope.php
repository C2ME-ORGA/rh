<?php

namespace App\Shared\Audit\Services;

use App\Shared\Audit\Models\AuditActivity;
use Closure;
use LogicException;

/**
 * Capacité interne d'écriture Audit.
 *
 * Toutes les méthodes sont privées et la classe n'est ni enregistrée dans le
 * conteneur Laravel ni instanciable publiquement. Seul SpatieAuditLogger ouvre
 * la capacité, pour une instance précise d'AuditActivity et pour une seule
 * insertion. Les modèles et builders ne peuvent que vérifier/consommer cette
 * autorisation via des closures liées à la portée privée de cette classe.
 *
 * Frontière de sécurité PHP : du code PHP malveillant exécuté dans le même
 * processus pourrait toujours utiliser Reflection ou Closure::bind pour
 * atteindre des membres privés. Cette classe supprime toute API publique et
 * toute résolution par conteneur permettant d'ouvrir une écriture Audit.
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
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private static function execute(AuditActivity $activity, Closure $callback): mixed
    {
        if (self::$authorizedActivity !== null) {
            throw new LogicException(
                'Une autorisation d’écriture Audit est déjà active : les insertions imbriquées sont interdites.',
            );
        }

        self::$authorizedActivity = $activity;
        self::$queryInsertAllowed = false;
        self::$insertConsumed = false;

        try {
            return $callback();
        } finally {
            self::$authorizedActivity = null;
            self::$queryInsertAllowed = false;
            self::$insertConsumed = false;
        }
    }

    private static function isSaveAuthorized(AuditActivity $activity): bool
    {
        return self::$authorizedActivity === $activity && ! self::$insertConsumed;
    }

    private static function allowBuilderInsert(AuditActivity $activity): bool
    {
        if (! self::isSaveAuthorized($activity) || self::$queryInsertAllowed) {
            return false;
        }

        self::$queryInsertAllowed = true;

        return true;
    }

    private static function consumeQueryInsert(): bool
    {
        if (! self::$queryInsertAllowed || self::$insertConsumed) {
            return false;
        }

        self::$queryInsertAllowed = false;
        self::$insertConsumed = true;

        return true;
    }
}
