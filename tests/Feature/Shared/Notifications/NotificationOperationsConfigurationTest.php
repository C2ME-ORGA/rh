<?php

namespace Tests\Feature\Shared\Notifications;

use Illuminate\Support\Env;
use InvalidArgumentException;
use Tests\TestCase;

class NotificationOperationsConfigurationTest extends TestCase
{
    public function test_max_batch_size_environment_value_is_validated_when_configuration_loads(): void
    {
        $this->withEnvironment(
            [
                'NOTIFICATIONS_MAINTENANCE_MAX_BATCH_SIZE' => '2500',
                'NOTIFICATIONS_SCHEDULE_OVERLAP_EXPIRES_MINUTES' => '25',
            ],
            function (): void {
                $config = require config_path('notifications.php');

                $this->assertSame(100, $config['reconciliation']['batch_size']);
                $this->assertSame(2500, $config['maintenance']['max_batch_size']);
                $this->assertSame(25, $config['operations']['schedule_overlap_expires_minutes']);
            },
        );

        foreach (['0', '-1', '50', 'abc', '1000.5', '999999999999999999999999'] as $invalid) {
            $this->withEnvironment(
                ['NOTIFICATIONS_MAINTENANCE_MAX_BATCH_SIZE' => $invalid],
                function () use ($invalid): void {
                    try {
                        require config_path('notifications.php');
                        $this->fail('Une borne invalide doit être refusée au chargement : '.$invalid);
                    } catch (InvalidArgumentException $exception) {
                        $this->assertStringContainsString('max_batch_size', $exception->getMessage());
                    }
                },
            );
        }
    }

    public function test_schedule_overlap_expiration_environment_value_is_validated_when_configuration_loads(): void
    {
        foreach (['0', '-1', 'abc', '10.5'] as $invalid) {
            $this->withEnvironment(
                ['NOTIFICATIONS_SCHEDULE_OVERLAP_EXPIRES_MINUTES' => $invalid],
                function () use ($invalid): void {
                    try {
                        require config_path('notifications.php');
                        $this->fail('Une expiration invalide doit être refusée au chargement : '.$invalid);
                    } catch (InvalidArgumentException $exception) {
                        $this->assertStringContainsString('schedule_overlap_expires_minutes', $exception->getMessage());
                    }
                },
            );
        }
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function withEnvironment(array $variables, callable $callback): void
    {
        $previous = [];

        foreach ($variables as $key => $value) {
            $previous[$key] = [
                'env' => getenv($key),
                'server' => $_SERVER[$key] ?? null,
                'env_array' => $_ENV[$key] ?? null,
            ];
            putenv($key.'='.$value);
            $_SERVER[$key] = $value;
            $_ENV[$key] = $value;
        }

        Env::enablePutenv();

        try {
            $callback();
        } finally {
            foreach ($previous as $key => $values) {
                if ($values['env'] === false) {
                    putenv($key);
                } else {
                    putenv($key.'='.$values['env']);
                }

                if ($values['server'] === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $values['server'];
                }

                if ($values['env_array'] === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $values['env_array'];
                }
            }

            Env::enablePutenv();
        }
    }
}
