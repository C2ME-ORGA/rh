<?php

namespace Tests\Unit\Support\Infrastructure;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Fixtures\Infrastructure\FakeContainerRuntime;
use Tests\Fixtures\Infrastructure\FakeRedisTestClient;
use Tests\Fixtures\Infrastructure\FakeRedisTestClientFactory;
use Tests\Support\Infrastructure\ContainerCommandResult;
use Tests\Support\Infrastructure\RedisIsolationException;
use Tests\Support\Infrastructure\RedisServiceControl;

final class RedisServiceControlTest extends TestCase
{
    private const string RUN_ID = '0123456789abcdef0123456789abcdef01234567';

    public function test_authorized_container_allows_flush_and_validates_matching_run_id(): void
    {
        $runtime = $this->runtimeFor($this->inspectionJson());
        $factory = $this->factoryFor(self::RUN_ID);

        $control = new RedisServiceControl(
            container: 'rc246-redis-e-validation',
            host: '127.0.0.1',
            port: 36379,
            runtime: $runtime,
            redis: $factory,
        );

        $control->flushDatabases();

        $this->assertCount(3, $factory->clients);
        $this->assertSame([0], $factory->clients[1]->flushedDatabases);
        $this->assertSame([1], $factory->clients[2]->flushedDatabases);
        $this->assertSame(1, $factory->clients[0]->closeCount);
        $this->assertSame(['inspect', 'exec'], array_values(array_unique(array_column($runtime->calls, 0))));
        $this->assertNoDestructiveCommands($runtime);
    }

    public function test_stop_and_start_are_guarded_and_work_only_on_matching_runtime(): void
    {
        $running = true;

        $runtime = new FakeContainerRuntime(function (array $arguments) use (&$running): ContainerCommandResult {
            return match ($arguments[0] ?? '') {
                'inspect' => new ContainerCommandResult(true, $this->inspectionJson($running), '', 0),
                'exec' => new ContainerCommandResult(true, 'run_id:'.self::RUN_ID."\r\n", '', 0),
                'stop' => (function () use (&$running): ContainerCommandResult {
                    $running = false;

                    return new ContainerCommandResult(true, '', '', 0);
                })(),
                'start' => (function () use (&$running): ContainerCommandResult {
                    $running = true;

                    return new ContainerCommandResult(true, '', '', 0);
                })(),
                default => new ContainerCommandResult(false, '', '', 1),
            };
        });

        $factory = new FakeRedisTestClientFactory(
            function (string $host, int $port, int $database) use (&$running): FakeRedisTestClient {
                if (! $running) {
                    throw new RuntimeException('Redis arrêté.');
                }

                return new FakeRedisTestClient(self::RUN_ID);
            },
        );

        $control = new RedisServiceControl(
            container: 'rc246-redis-e-validation',
            host: '127.0.0.1',
            port: 36379,
            runtime: $runtime,
            redis: $factory,
        );

        $control->stop();
        $this->assertFalse($running);
        $this->assertContains('stop', array_column($runtime->calls, 0));

        $control->start();
        $this->assertTrue($running);
        $this->assertContains('start', array_column($runtime->calls, 0));
        $this->assertNotEmpty($factory->clients);
    }

    public function test_invalid_container_reference_is_rejected_before_any_command(): void
    {
        $runtime = new FakeContainerRuntime(
            static fn (array $arguments): ContainerCommandResult => new ContainerCommandResult(false),
        );

        try {
            new RedisServiceControl(
                container: '-option-injection',
                host: '127.0.0.1',
                port: 36379,
                runtime: $runtime,
                redis: new FakeRedisTestClientFactory(
                    static fn (): FakeRedisTestClient => new FakeRedisTestClient(self::RUN_ID),
                ),
            );
            $this->fail('Une référence de conteneur invalide doit être refusée.');
        } catch (RedisIsolationException) {
            $this->assertSame([], $runtime->calls);
        }
    }

    public function test_missing_container_refuses_all_destructive_operations(): void
    {
        $runtime = $this->runtimeFor('', inspectSuccessful: false, execSuccessful: false);
        $factory = $this->factoryFor(self::RUN_ID);
        $control = $this->control($runtime, $factory);

        $this->assertDestructiveOperationsRefused($control);
        $this->assertSame([], $factory->connections);
        $this->assertOnlyInspectCommands($runtime);
    }

    public function test_unlabelled_container_refuses_all_destructive_operations(): void
    {
        $runtime = $this->runtimeFor($this->inspectionJson(includeLabel: false));
        $factory = $this->factoryFor(self::RUN_ID);
        $control = $this->control($runtime, $factory);

        $this->assertDestructiveOperationsRefused($control);
        $this->assertSame([], $factory->connections);
        $this->assertOnlyInspectCommands($runtime);
    }

    public function test_unexpected_label_value_refuses_all_destructive_operations(): void
    {
        $runtime = $this->runtimeFor($this->inspectionJson(labelValue: 'another-purpose'));
        $factory = $this->factoryFor(self::RUN_ID);
        $control = $this->control($runtime, $factory);

        $this->assertDestructiveOperationsRefused($control);
        $this->assertSame([], $factory->connections);
        $this->assertOnlyInspectCommands($runtime);
    }

    public function test_mismatched_port_or_host_binding_refuses_all_destructive_operations(): void
    {
        foreach ([
            $this->inspectionJson(hostPort: '36380'),
            $this->inspectionJson(hostIp: '192.0.2.10'),
        ] as $inspection) {
            $runtime = $this->runtimeFor($inspection);
            $factory = $this->factoryFor(self::RUN_ID);
            $control = $this->control($runtime, $factory);

            $this->assertDestructiveOperationsRefused($control);
            $this->assertSame([], $factory->connections);
            $this->assertOnlyInspectCommands($runtime);
        }
    }

    public function test_stopped_container_refuses_flush_without_connecting_or_executing(): void
    {
        $runtime = $this->runtimeFor($this->inspectionJson(running: false));
        $factory = $this->factoryFor(self::RUN_ID);
        $control = $this->control($runtime, $factory);

        try {
            $control->flushDatabases();
            $this->fail('FLUSHDB doit être refusé lorsque le conteneur est arrêté.');
        } catch (RedisIsolationException $exception) {
            $this->assertStringContainsString('arrêté', $exception->getMessage());
        }

        $this->assertSame([], $factory->connections);
        $this->assertOnlyInspectCommands($runtime);
    }

    public function test_run_id_mismatch_refuses_flush_and_stop_without_destructive_command(): void
    {
        $runtime = $this->runtimeFor($this->inspectionJson());
        $factory = $this->factoryFor(str_repeat('f', 40));
        $control = $this->control($runtime, $factory);

        $this->assertDestructiveOperationsRefused($control);
        $this->assertNoDestructiveCommands($runtime);
        $this->assertNoClientFlushed($factory->clients);
    }

    public function test_unreadable_container_identity_or_docker_exec_failure_refuses_destructive_operations(): void
    {
        foreach ([
            $this->runtimeFor($this->inspectionJson(), execSuccessful: false),
            $this->runtimeFor($this->inspectionJson(), execOutput: "redis_version:8.10.3\r\n"),
        ] as $runtime) {
            $factory = $this->factoryFor(self::RUN_ID);
            $control = $this->control($runtime, $factory);

            $this->assertDestructiveOperationsRefused($control);
            $this->assertNoDestructiveCommands($runtime);
        }
    }

    public function test_flush_refuses_when_any_database_connection_cannot_be_bound_before_any_flush(): void
    {
        $runtime = $this->runtimeFor($this->inspectionJson());
        $factory = new FakeRedisTestClientFactory(
            static function (string $host, int $port, int $database): FakeRedisTestClient {
                return new FakeRedisTestClient(
                    $database === 0 ? self::RUN_ID : str_repeat('f', 40),
                );
            },
        );
        $control = $this->control($runtime, $factory);

        try {
            $control->flushDatabases();
            $this->fail('FLUSHDB doit être refusé si une connexion ne peut pas être rattachée au conteneur.');
        } catch (RedisIsolationException) {
            $this->assertNoClientFlushed($factory->clients);
        }
    }

    public function test_ci_style_container_id_and_wildcard_binding_are_supported(): void
    {
        $containerId = str_repeat('a', 64);
        $runtime = $this->runtimeFor($this->inspectionJson(hostIp: '0.0.0.0', containerId: $containerId));
        $factory = $this->factoryFor(self::RUN_ID);
        $control = new RedisServiceControl(
            container: $containerId,
            host: '127.0.0.1',
            port: 36379,
            runtime: $runtime,
            redis: $factory,
        );

        $control->flushDatabases();

        $this->assertCount(2, array_filter(
            $factory->clients,
            static fn (FakeRedisTestClient $client): bool => $client->flushedDatabases !== [],
        ));
    }

    public function test_running_container_port_mapping_variants_are_recognized(): void
    {
        foreach ([
            ['hostIp' => '127.0.0.1', 'host' => '127.0.0.1'],
            ['hostIp' => '', 'host' => '127.0.0.1'],
            ['hostIp' => '0.0.0.0', 'host' => '127.0.0.1'],
            ['hostIp' => '::', 'host' => '127.0.0.1'],
            ['hostIp' => '', 'host' => 'localhost'],
        ] as $case) {
            $runtime = $this->runtimeFor($this->inspectionJson(hostIp: $case['hostIp']));
            $factory = $this->factoryFor(self::RUN_ID);
            $control = new RedisServiceControl(
                container: 'rc246-redis-e-validation',
                host: $case['host'],
                port: 36379,
                runtime: $runtime,
                redis: $factory,
            );

            $control->flushDatabases();

            $this->assertCount(2, array_filter(
                $factory->clients,
                static fn (FakeRedisTestClient $client): bool => $client->flushedDatabases !== [],
            ));
        }
    }

    public function test_stopped_container_uses_host_config_binding_and_restarts_cleanly(): void
    {
        $running = false;
        $runtime = new FakeContainerRuntime(function (array $arguments) use (&$running): ContainerCommandResult {
            return match ($arguments[0] ?? '') {
                'inspect' => new ContainerCommandResult(true, $this->inspectionJson($running), '', 0),
                'exec' => new ContainerCommandResult(true, 'run_id:'.self::RUN_ID."\r\n", '', 0),
                'start' => (function () use (&$running): ContainerCommandResult {
                    $running = true;

                    return new ContainerCommandResult(true, '', '', 0);
                })(),
                default => new ContainerCommandResult(false, '', '', 1),
            };
        });
        $factory = new FakeRedisTestClientFactory(
            static fn (): FakeRedisTestClient => new FakeRedisTestClient(self::RUN_ID),
        );
        $control = $this->control($runtime, $factory);

        $control->start();

        $this->assertTrue($running);
        $this->assertSame(['inspect', 'start', 'inspect', 'exec'], array_column($runtime->calls, 0));
    }

    public function test_missing_port_mapping_refuses_all_destructive_operations(): void
    {
        foreach ([
            $this->inspectionJson(includeNetworkBindings: false),
            $this->inspectionJson(running: false, includeHostBindings: false),
            $this->inspectionJson(running: false, hostConfigHostPort: '36380'),
        ] as $inspection) {
            $runtime = $this->runtimeFor($inspection);
            $factory = $this->factoryFor(self::RUN_ID);
            $control = $this->control($runtime, $factory);

            $this->assertDestructiveOperationsRefused($control);
            $this->assertSame([], $factory->connections);
            $this->assertOnlyInspectCommands($runtime);
        }
    }

    public function test_invalid_docker_inspect_response_refuses_all_destructive_operations(): void
    {
        foreach ([
            '{not-json',
            '{"Id":"invalid"}',
            'null',
        ] as $inspection) {
            $runtime = $this->runtimeFor($inspection);
            $factory = $this->factoryFor(self::RUN_ID);
            $control = $this->control($runtime, $factory);

            $this->assertDestructiveOperationsRefused($control);
            $this->assertSame([], $factory->connections);
            $this->assertOnlyInspectCommands($runtime);
        }
    }

    public function test_start_refuses_container_replaced_after_start_command(): void
    {
        $inspectCalls = 0;
        $firstId = str_repeat('a', 64);
        $replacementId = str_repeat('b', 64);

        $runtime = new FakeContainerRuntime(
            function (array $arguments) use (&$inspectCalls, $firstId, $replacementId): ContainerCommandResult {
                if (($arguments[0] ?? '') === 'inspect') {
                    $inspectCalls++;

                    return new ContainerCommandResult(
                        true,
                        $this->inspectionJson(
                            running: $inspectCalls > 1,
                            containerId: $inspectCalls > 1 ? $replacementId : $firstId,
                        ),
                        '',
                        0,
                    );
                }

                return match ($arguments[0] ?? '') {
                    'start' => new ContainerCommandResult(true, '', '', 0),
                    default => new ContainerCommandResult(false, '', '', 1),
                };
            },
        );
        $factory = $this->factoryFor(self::RUN_ID);
        $control = new RedisServiceControl(
            container: $firstId,
            host: '127.0.0.1',
            port: 36379,
            runtime: $runtime,
            redis: $factory,
        );

        try {
            $control->start();
            $this->fail('Un conteneur remplacé après start doit être refusé.');
        } catch (RedisIsolationException $exception) {
            $this->assertStringContainsString('pas actif après démarrage', $exception->getMessage());
        }

        $this->assertSame(2, $inspectCalls);
        $this->assertSame(['inspect', 'start', 'inspect'], array_column($runtime->calls, 0));
    }

    public function test_unavailable_temporary_redis_is_rejected_without_flush(): void
    {
        $runtime = $this->runtimeFor($this->inspectionJson());
        $factory = new FakeRedisTestClientFactory(
            static function (): FakeRedisTestClient {
                throw new RuntimeException('Redis indisponible.');
            },
        );
        $control = $this->control($runtime, $factory);

        $this->assertFalse($control->isAvailable());

        try {
            $control->assertIsolatedTestInstance();
            $this->fail('Un Redis temporaire indisponible ne doit pas pouvoir être rattaché.');
        } catch (RedisIsolationException $exception) {
            $this->assertStringContainsString('Connexion à l’instance Redis de test impossible', $exception->getMessage());
        }

        $this->assertSame(['inspect', 'exec'], array_column($runtime->calls, 0));
        $this->assertNoDestructiveCommands($runtime);
        $this->assertSame([], $factory->clients);
    }

    public function test_assert_isolated_test_instance_rejects_mismatch_without_destructive_command(): void
    {
        $runtime = $this->runtimeFor($this->inspectionJson());
        $factory = $this->factoryFor(str_repeat('f', 40));
        $control = $this->control($runtime, $factory);

        try {
            $control->assertIsolatedTestInstance();
            $this->fail('La vérification d’isolation doit refuser une connexion non rattachée au conteneur.');
        } catch (RedisIsolationException) {
            $this->assertSame(['inspect', 'exec'], array_column($runtime->calls, 0));
            $this->assertNoClientFlushed($factory->clients);
        }
    }

    private function control(
        FakeContainerRuntime $runtime,
        FakeRedisTestClientFactory $factory,
    ): RedisServiceControl {
        return new RedisServiceControl(
            container: 'rc246-redis-e-validation',
            host: '127.0.0.1',
            port: 36379,
            runtime: $runtime,
            redis: $factory,
        );
    }

    private function runtimeFor(
        string $inspection,
        string $execOutput = 'run_id:'.self::RUN_ID."\r\n",
        bool $inspectSuccessful = true,
        bool $execSuccessful = true,
    ): FakeContainerRuntime {
        return new FakeContainerRuntime(
            static function (array $arguments) use (
                $inspection,
                $execOutput,
                $inspectSuccessful,
                $execSuccessful,
            ): ContainerCommandResult {
                return match ($arguments[0] ?? '') {
                    'inspect' => new ContainerCommandResult(
                        $inspectSuccessful,
                        $inspectSuccessful ? $inspection : '',
                        '',
                        $inspectSuccessful ? 0 : 1,
                    ),
                    'exec' => new ContainerCommandResult(
                        $execSuccessful,
                        $execSuccessful ? $execOutput : '',
                        '',
                        $execSuccessful ? 0 : 1,
                    ),
                    'stop', 'start' => new ContainerCommandResult(true, '', '', 0),
                    default => new ContainerCommandResult(false, '', '', 1),
                };
            },
        );
    }

    private function factoryFor(string $runId): FakeRedisTestClientFactory
    {
        return new FakeRedisTestClientFactory(
            static fn (): FakeRedisTestClient => new FakeRedisTestClient($runId),
        );
    }

    private function inspectionJson(
        bool $running = true,
        bool $includeLabel = true,
        string $labelValue = RedisServiceControl::ROLE_VALUE,
        string $hostIp = '127.0.0.1',
        string $hostPort = '36379',
        string $containerId = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
        ?bool $includeNetworkBindings = null,
        bool $includeHostBindings = true,
        string $hostConfigHostIp = '',
        ?string $hostConfigHostPort = null,
    ): string {
        $labels = $includeLabel ? [RedisServiceControl::ROLE_LABEL => $labelValue] : [];
        $networkPorts = ($includeNetworkBindings ?? $running)
            ? [
                '6379/tcp' => [[
                    'HostIp' => $hostIp,
                    'HostPort' => $hostPort,
                ]],
            ]
            : [];
        $portBindings = $includeHostBindings
            ? [
                '6379/tcp' => [[
                    'HostIp' => $hostConfigHostIp,
                    'HostPort' => $hostConfigHostPort ?? $hostPort,
                ]],
            ]
            : [];

        return json_encode([
            'Id' => $containerId,
            'Name' => '/rc246-redis-e-validation',
            'State' => ['Running' => $running],
            'Config' => ['Labels' => $labels],
            'NetworkSettings' => [
                'Ports' => $networkPorts,
            ],
            'HostConfig' => [
                'PortBindings' => $portBindings,
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private function assertDestructiveOperationsRefused(RedisServiceControl $control): void
    {
        foreach ([
            static fn () => $control->flushDatabases(),
            static fn () => $control->stop(),
            static fn () => $control->start(),
            static fn () => $control->restart(),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Une opération destructive Redis devait être refusée.');
            } catch (RedisIsolationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function assertOnlyInspectCommands(FakeContainerRuntime $runtime): void
    {
        $this->assertNotSame([], $runtime->calls);
        $this->assertSame(
            [$runtime->calls[0][0]],
            array_values(array_unique(array_column($runtime->calls, 0))),
            'Seule l’inspection read-only doit être exécutée.',
        );
        $this->assertSame('inspect', $runtime->calls[0][0]);
    }

    private function assertNoDestructiveCommands(FakeContainerRuntime $runtime): void
    {
        $commands = array_column($runtime->calls, 0);

        $this->assertNotContains('stop', $commands);
        $this->assertNotContains('start', $commands);
    }

    /**
     * @param  list<FakeRedisTestClient>  $clients
     */
    private function assertNoClientFlushed(array $clients): void
    {
        foreach ($clients as $client) {
            $this->assertSame([], $client->flushedDatabases);
        }
    }
}
