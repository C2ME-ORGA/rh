<?php

namespace Tests\Support\Concurrency;

use PDO;
use PDOException;
use PDOStatement;

/**
 * Sonde de test installée uniquement sur la connexion dédiée d’un worker D-*.
 *
 * Elle enregistre les codes SQLSTATE et natifs des erreurs de statement avant
 * qu’un service applicatif ne masque l’exception PDO sous une erreur générique.
 * Aucun message brut, binding ou contenu de requête n’est conservé.
 */
final class SqlStatementProbe extends PDOStatement
{
    /**
     * @var list<array{sqlstate: string|null, native_code: int|null, driver_code: string|null}>
     */
    private static array $errors = [];

    protected function __construct() {}

    public static function install(PDO $pdo): void
    {
        self::$errors = [];
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [self::class, []]);
    }

    /**
     * @return list<array{sqlstate: string|null, native_code: int|null, driver_code: string|null}>
     */
    public static function snapshot(): array
    {
        return self::$errors;
    }

    public function execute(?array $params = null): bool
    {
        try {
            return parent::execute($params);
        } catch (PDOException $exception) {
            $errorInfo = is_array($exception->errorInfo) ? $exception->errorInfo : [];
            $driverCode = $exception->getCode();
            $sqlstate = isset($errorInfo[0]) && is_string($errorInfo[0]) && $errorInfo[0] !== ''
                ? $errorInfo[0]
                : (is_string($driverCode) && preg_match('/^[0-9A-Z]{5}$/D', $driverCode) === 1
                    ? $driverCode
                    : null);
            $nativeCode = isset($errorInfo[1]) && is_numeric($errorInfo[1])
                ? (int) $errorInfo[1]
                : (is_int($driverCode) ? $driverCode : null);

            self::$errors[] = [
                'sqlstate' => $sqlstate,
                'native_code' => $nativeCode,
                'driver_code' => is_scalar($driverCode) ? (string) $driverCode : null,
            ];

            throw $exception;
        }
    }
}
