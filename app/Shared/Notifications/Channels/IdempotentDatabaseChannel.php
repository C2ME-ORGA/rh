<?php

namespace App\Shared\Notifications\Channels;

use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Models\EncryptedDatabaseNotification;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use App\Shared\Notifications\Support\NotificationProcessingException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * Canal database idempotent, chiffré par le cast Eloquent natif.
 */
final class IdempotentDatabaseChannel extends DatabaseChannel
{
    /**
     * @return mixed
     */
    public function send($notifiable, Notification $notification)
    {
        if (! $notification instanceof NotificationMessage) {
            return parent::send($notifiable, $notification);
        }

        $id = $notification->id;

        if (! is_string($id) || $id === '' || ! $notifiable instanceof Model) {
            throw NotificationProcessingException::idempotencyConflict();
        }

        $payload = $this->buildPayload($notifiable, $notification);

        return DB::transaction(function () use ($notifiable, $notification, $payload, $id): EncryptedDatabaseNotification {
            $distribution = NotificationDistribution::query()
                ->whereKey($notification->distributionId)
                ->lockForUpdate()
                ->first();

            if (
                ! $distribution instanceof NotificationDistribution
                || $distribution->status !== NotificationDistributionStatus::Processing
                || ! is_string($distribution->claim_token)
                || ! hash_equals($distribution->claim_token, $notification->claimToken)
                || $distribution->attempt_count !== $notification->attemptNumber
            ) {
                throw NotificationProcessingException::executionFenced();
            }

            $attempt = NotificationAttempt::query()
                ->whereKey($notification->attemptId)
                ->lockForUpdate()
                ->first();

            if (
                ! $attempt instanceof NotificationAttempt
                || $attempt->distribution_id !== $distribution->id
                || $attempt->attempt_number !== $notification->attemptNumber
                || ! is_string($attempt->claim_token)
                || ! hash_equals($attempt->claim_token, $notification->claimToken)
                || $attempt->status !== NotificationAttemptStatus::Processing
                || $attempt->result !== null
                || $attempt->execution_started_at === null
            ) {
                throw NotificationProcessingException::executionFenced();
            }

            try {
                return DB::transaction(function () use ($notifiable, $payload, $id): EncryptedDatabaseNotification {
                    return EncryptedDatabaseNotification::query()->create([
                        'id' => $id,
                        'type' => $payload['type'],
                        'notifiable_type' => $notifiable->getMorphClass(),
                        'notifiable_id' => $notifiable->getKey(),
                        'data' => $payload['data'],
                        'read_at' => $payload['read_at'],
                    ]);
                });
            } catch (UniqueConstraintViolationException $exception) {
                if (! $this->isExpectedPrimaryKeyCollision($exception)) {
                    throw $exception;
                }

                $existing = EncryptedDatabaseNotification::query()
                    ->whereKey($id)
                    ->sharedLock()
                    ->first();

                if (! $existing instanceof EncryptedDatabaseNotification) {
                    throw NotificationProcessingException::idempotencyConflict();
                }

                $this->assertExistingMatches($existing, $notifiable, $payload);

                return $existing;
            }
        });
    }

    private function isExpectedPrimaryKeyCollision(UniqueConstraintViolationException $exception): bool
    {
        return match (DB::connection()->getDriverName()) {
            'mysql', 'mariadb' => $exception->index === 'PRIMARY',
            'sqlite' => $exception->columns === ['id'],
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function assertExistingMatches(
        EncryptedDatabaseNotification $existing,
        Model $notifiable,
        array $payload,
    ): void {
        if (
            $existing->type !== $payload['type']
            || $existing->notifiable_type !== $notifiable->getMorphClass()
            || (string) $existing->notifiable_id !== (string) $notifiable->getKey()
            || $existing->data !== $payload['data']
        ) {
            throw NotificationProcessingException::idempotencyConflict();
        }
    }
}
