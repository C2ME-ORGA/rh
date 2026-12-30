<?php

namespace Tests\Unit\Shared\Notifications;

use App\Shared\Notifications\Data\NotificationRecipientData;
use App\Shared\Notifications\Exceptions\InvalidNotificationRequestException;
use Error;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NotificationRecipientDataTest extends TestCase
{
    public function test_logical_recipient_contains_only_positive_user_identifier(): void
    {
        $recipient = new NotificationRecipientData(42);

        $this->assertSame(42, $recipient->userId);
        $this->assertSame(['userId'], array_keys((array) $recipient));
    }

    public function test_recipient_is_immutable(): void
    {
        $recipient = new NotificationRecipientData(42);

        $this->expectException(Error::class);

        $recipient->userId = 43;
    }

    /**
     * @return array<string, array{int}>
     */
    public static function invalidUserIds(): array
    {
        return [
            'zero' => [0],
            'negatif' => [-1],
        ];
    }

    #[DataProvider('invalidUserIds')]
    public function test_non_positive_recipient_is_rejected(int $userId): void
    {
        $this->expectException(InvalidNotificationRequestException::class);

        new NotificationRecipientData($userId);
    }
}
