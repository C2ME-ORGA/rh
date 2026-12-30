<?php

namespace App\Shared\Notifications\Support;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Exceptions\NotificationChannelUnavailableException;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Détecte les prérequis de configuration de chaque canal public.
 */
final class NotificationChannelAvailability
{
    public function __construct(
        private readonly MailChannelInspector $mailChannelInspector,
    ) {}

    /**
     * @param  list<NotificationChannel>  $channels
     *
     * @throws NotificationChannelUnavailableException
     */
    public function assertAvailable(array $channels): void
    {
        $unavailable = [];

        foreach ($channels as $channel) {
            if (! $this->isChannelAvailable($channel)) {
                $unavailable[] = $channel;
            }
        }

        if ($unavailable !== []) {
            throw NotificationChannelUnavailableException::forChannels($unavailable);
        }
    }

    private function isChannelAvailable(NotificationChannel $channel): bool
    {
        if (! $this->queueIsConfigured()) {
            return false;
        }

        return match ($channel) {
            NotificationChannel::Internal => $this->internalStoreIsAvailable(),
            NotificationChannel::Email => $this->mailChannelInspector->isAvailable(),
        };
    }

    private function internalStoreIsAvailable(): bool
    {
        $connection = config('database.default');

        if (
            ! is_string($connection)
            || trim($connection) === ''
            || ! is_array(config("database.connections.{$connection}"))
        ) {
            return false;
        }

        try {
            return Schema::connection($connection)->hasTable('notifications');
        } catch (Throwable) {
            return false;
        }
    }

    private function queueIsConfigured(): bool
    {
        $connection = config('queue.default');

        if (! is_string($connection) || trim($connection) === '') {
            return false;
        }

        return $this->queueConnectionIsUsable($connection, []);
    }

    /**
     * @param  list<string>  $visited
     */
    private function queueConnectionIsUsable(
        string $name,
        array $visited,
    ): bool {
        if ($name === '' || in_array($name, $visited, true)) {
            return false;
        }

        $configuration = config("queue.connections.{$name}");

        if (! is_array($configuration)) {
            return false;
        }

        $driver = $configuration['driver'] ?? null;

        if (! is_string($driver) || trim($driver) === '') {
            return false;
        }

        if ($driver === 'null') {
            return false;
        }

        if ($driver === 'sync') {
            return app()->environment('testing');
        }

        if ($driver === 'roundrobin') {
            // Laravel Queue n'enregistre pas de connecteur roundrobin
            // (contrairement aux transports mail) : ce driver est inutilisable.
            return false;
        }

        if ($driver === 'failover') {
            return $this->failoverQueueIsAvailable($configuration, $name, $visited);
        }

        if ($driver === 'database') {
            return $this->databaseQueueIsAvailable($configuration);
        }

        return in_array(
            $driver,
            ['beanstalkd', 'sqs', 'redis', 'deferred', 'background'],
            true,
        );
    }

    /**
     * Laravel FailoverQueue essaie ses connexions jusqu'à la première réussie :
     * le failover reste utilisable dès qu'au moins une destination l'est.
     *
     * @param  array<array-key, mixed>  $configuration
     * @param  list<string>  $visited
     */
    private function failoverQueueIsAvailable(
        array $configuration,
        string $name,
        array $visited,
    ): bool {
        $connections = $configuration['connections'] ?? null;

        if (! is_array($connections) || $connections === []) {
            return false;
        }

        foreach ($connections as $nestedConnection) {
            if (
                is_string($nestedConnection)
                && $this->queueConnectionIsUsable(
                    $nestedConnection,
                    [...$visited, $name],
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $configuration
     */
    private function databaseQueueIsAvailable(array $configuration): bool
    {
        $table = $configuration['table'] ?? null;

        if (! is_string($table) || trim($table) === '') {
            return false;
        }

        $queueConnection = $configuration['connection'] ?? null;

        if ($queueConnection === null || $queueConnection === '') {
            $databaseConnection = config('database.default');
        } elseif (is_string($queueConnection)) {
            $databaseConnection = $queueConnection;
        } else {
            return false;
        }

        if (
            ! is_string($databaseConnection)
            || trim($databaseConnection) === ''
            || ! is_array(config("database.connections.{$databaseConnection}"))
        ) {
            return false;
        }

        try {
            return Schema::connection($databaseConnection)->hasTable($table);
        } catch (Throwable) {
            return false;
        }
    }
}
