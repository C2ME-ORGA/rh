<?php

use Tests\Support\SqlIntegration\SqlServerGuard;

require dirname(__DIR__, 3).'/vendor/autoload.php';

try {
    $guard = SqlServerGuard::fromEnvironment();
    $pdo = SqlServerGuard::connectFromEnvironment();
    $identity = $guard->verifyPdo($pdo);

    fwrite(
        STDOUT,
        sprintf(
            "Préflight SQL réussi : %s %s (version serveur : %s, base : %s).\n",
            $identity['engine'],
            $identity['version'],
            $identity['raw_version'],
            $identity['database'],
        ),
    );

    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Préflight SQL échoué : '.$exception->getMessage().PHP_EOL);

    exit(1);
}
