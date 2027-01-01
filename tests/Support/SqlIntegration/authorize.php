<?php

use Tests\Support\SqlIntegration\SqlServerGuard;

require dirname(__DIR__, 3).'/vendor/autoload.php';

try {
    $guard = SqlServerGuard::fromEnvironment();
    $pdo = SqlServerGuard::connectFromEnvironment();
    $identity = $guard->authorizePdo($pdo);

    fwrite(
        STDOUT,
        sprintf(
            "Autorisation SQL de test enregistrée : %s %s (base : %s, empreinte instance : %s).\n",
            $identity['engine'],
            $identity['version'],
            $identity['database'],
            $identity['server_fingerprint'],
        ),
    );

    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Autorisation SQL de test refusée : '.$exception->getMessage().PHP_EOL);

    exit(1);
}
