<?php

namespace Tests\Unit\Shared\Notifications;

use App\Shared\Notifications\Contracts\NotificationDispatcher;
use App\Shared\Notifications\Data\NotificationContentData;
use App\Shared\Notifications\Data\NotificationProducerData;
use App\Shared\Notifications\Data\NotificationRecipientData;
use App\Shared\Notifications\Data\NotificationRequestData;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Exceptions\InvalidNotificationRequestException;
use Error;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NotificationRequestDataTest extends TestCase
{
    private function validRequest(
        string $idempotencyKey = 'request-0001',
        string $notificationType = 'employees.contract_expiring',
        array $channels = [NotificationChannel::Internal, NotificationChannel::Email],
        string $producer = 'employees',
    ): NotificationRequestData {
        return new NotificationRequestData(
            producer: new NotificationProducerData($producer),
            idempotencyKey: $idempotencyKey,
            notificationType: $notificationType,
            recipient: new NotificationRecipientData(42),
            channels: $channels,
            content: new NotificationContentData('Titre', 'Corps'),
        );
    }

    public function test_valid_request_exposes_expected_controlled_properties(): void
    {
        $request = $this->validRequest();

        $this->assertSame(
            ['channels', 'producer', 'idempotencyKey', 'notificationType', 'recipient', 'content'],
            array_keys((array) $request),
        );
        $this->assertSame('employees', $request->producer->code);
        $this->assertSame('request-0001', $request->idempotencyKey);
        $this->assertSame('employees.contract_expiring', $request->notificationType);
        $this->assertSame(42, $request->recipient->userId);
        $this->assertSame(
            [NotificationChannel::Internal, NotificationChannel::Email],
            $request->channels,
        );
    }

    public function test_request_is_immutable(): void
    {
        $request = $this->validRequest();

        $this->expectException(Error::class);

        $request->idempotencyKey = 'request-0002';
    }

    public function test_arbitrary_metadata_cannot_be_added_to_request(): void
    {
        $this->expectException(Error::class);

        /** @phpstan-ignore-next-line */
        new NotificationRequestData(
            producer: new NotificationProducerData('employees'),
            idempotencyKey: 'request-0001',
            notificationType: 'employees.contract_expiring',
            recipient: new NotificationRecipientData(42),
            channels: [NotificationChannel::Internal],
            content: new NotificationContentData('Titre', 'Corps'),
            metadata: ['attachments' => ['secret.pdf']],
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validIdempotencyKeys(): array
    {
        return [
            'minimale' => ['abcd1234'],
            'uuid' => ['550e8400-e29b-41d4-a716-446655440000'],
            'segmentee' => ['employees:event-2026.0001'],
            'maximale' => ['a'.str_repeat('b', NotificationRequestData::MAX_IDEMPOTENCY_KEY_LENGTH - 2).'z'],
        ];
    }

    #[DataProvider('validIdempotencyKeys')]
    public function test_valid_idempotency_keys_are_accepted(string $key): void
    {
        $request = $this->validRequest(idempotencyKey: $key);

        $this->assertSame($key, $request->idempotencyKey);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidIdempotencyKeys(): array
    {
        return [
            'vide' => [''],
            'trop courte' => ['abc1234'],
            'trop longue' => ['a'.str_repeat('b', NotificationRequestData::MAX_IDEMPOTENCY_KEY_LENGTH)],
            'espace' => ['request 0001'],
            'controle' => ["request-0001\n"],
            'debut non alphanumerique' => ['_request-0001'],
            'fin non alphanumerique' => ['request-0001.'],
            'caractere interdit' => ['request/0001'],
        ];
    }

    #[DataProvider('invalidIdempotencyKeys')]
    public function test_invalid_idempotency_keys_are_rejected(string $key): void
    {
        $this->expectException(InvalidNotificationRequestException::class);

        $this->validRequest(idempotencyKey: $key);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validNotificationTypes(): array
    {
        return [
            'simple' => ['employees.contract_expiring'],
            'trois segments' => ['employees.account.attached'],
            'avec chiffres' => ['payroll_preparation.payslip_2026_ready'],
        ];
    }

    #[DataProvider('validNotificationTypes')]
    public function test_valid_notification_types_are_accepted(string $type): void
    {
        $request = $this->validRequest(notificationType: $type);

        $this->assertSame($type, $request->notificationType);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidNotificationTypes(): array
    {
        return [
            'vide' => [''],
            'sans segment' => ['contract_expiring'],
            'majuscule' => ['Employees.contract_expiring'],
            'segment majuscule' => ['employees.Contract'],
            'segment vide' => ['employees..contract'],
            'tiret interdit' => ['employees.contract-expiring'],
            'espace' => ['employees.contract expiring'],
            'trop long' => ['employees.'.str_repeat('a', NotificationRequestData::MAX_NOTIFICATION_TYPE_LENGTH)],
        ];
    }

    #[DataProvider('invalidNotificationTypes')]
    public function test_invalid_notification_types_are_rejected(string $type): void
    {
        $this->expectException(InvalidNotificationRequestException::class);

        $this->validRequest(notificationType: $type);
    }

    public function test_channels_cannot_be_empty(): void
    {
        $this->expectException(InvalidNotificationRequestException::class);

        $this->validRequest(channels: []);
    }

    public function test_channels_must_be_a_list(): void
    {
        $this->expectException(InvalidNotificationRequestException::class);

        $this->validRequest(channels: ['internal' => NotificationChannel::Internal]);
    }

    public function test_channels_cannot_contain_duplicates(): void
    {
        $this->expectException(InvalidNotificationRequestException::class);

        $this->validRequest(channels: [NotificationChannel::Email, NotificationChannel::Email]);
    }

    public function test_channels_must_be_notification_channel_enums(): void
    {
        $this->expectException(InvalidNotificationRequestException::class);

        /** @phpstan-ignore-next-line */
        $this->validRequest(channels: ['database']);
    }

    public function test_only_one_public_entry_contract_method_is_declared(): void
    {
        $reflection = new \ReflectionClass(NotificationDispatcher::class);

        $this->assertTrue($reflection->isInterface());
        $this->assertSame(['dispatch'], array_map(
            static fn (\ReflectionMethod $method): string => $method->getName(),
            $reflection->getMethods(),
        ));
    }
}
