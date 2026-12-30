<?php

namespace App\Shared\Notifications\Data;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Exceptions\InvalidNotificationRequestException;

final readonly class NotificationRequestData
{
    public const int MAX_IDEMPOTENCY_KEY_LENGTH = 191;

    public const int MIN_IDEMPOTENCY_KEY_LENGTH = 8;

    public const int MAX_NOTIFICATION_TYPE_LENGTH = 100;

    /**
     * @var list<NotificationChannel>
     */
    public array $channels;

    /**
     * @param  array<array-key, mixed>  $channels
     */
    public function __construct(
        public NotificationProducerData $producer,
        public string $idempotencyKey,
        public string $notificationType,
        public NotificationRecipientData $recipient,
        array $channels,
        public NotificationContentData $content,
    ) {
        self::assertIdempotencyKey($idempotencyKey);
        self::assertNotificationType($notificationType);

        if ($channels === [] || ! array_is_list($channels)) {
            throw new InvalidNotificationRequestException(
                'Au moins un canal de notification valide doit être demandé.',
            );
        }

        $validatedChannels = [];

        foreach ($channels as $channel) {
            if (! $channel instanceof NotificationChannel) {
                throw new InvalidNotificationRequestException(
                    'Chaque canal demandé doit être une valeur NotificationChannel valide.',
                );
            }

            if (isset($validatedChannels[$channel->value])) {
                throw new InvalidNotificationRequestException(
                    'Un canal de notification ne peut pas être demandé plusieurs fois.',
                );
            }

            $validatedChannels[$channel->value] = $channel;
        }

        $this->channels = array_values($validatedChannels);
    }

    private static function assertIdempotencyKey(string $key): void
    {
        $length = strlen($key);

        if (
            $length < self::MIN_IDEMPOTENCY_KEY_LENGTH
            || $length > self::MAX_IDEMPOTENCY_KEY_LENGTH
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*[A-Za-z0-9]$/D', $key) !== 1
        ) {
            throw new InvalidNotificationRequestException(
                'La clé d\'idempotence doit contenir entre 8 et 191 caractères alphanumériques ASCII, points, deux-points, tirets ou underscores, et commencer et finir par un caractère alphanumérique.',
            );
        }
    }

    private static function assertNotificationType(string $type): void
    {
        if (
            strlen($type) > self::MAX_NOTIFICATION_TYPE_LENGTH
            || preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+$/D', $type) !== 1
        ) {
            throw new InvalidNotificationRequestException(
                'Le type de notification doit respecter la convention technique définie.',
            );
        }
    }
}
