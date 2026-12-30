<?php

namespace Tests\Unit\Shared\Notifications;

use App\Shared\Notifications\Data\NotificationProducerData;
use App\Shared\Notifications\Exceptions\InvalidNotificationRequestException;
use Error;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NotificationProducerDataTest extends TestCase
{
    public function test_valid_producer_code_exposes_only_its_identifier(): void
    {
        $producer = new NotificationProducerData('social_rules');

        $this->assertSame('social_rules', $producer->code);
        $this->assertSame(['code'], array_keys((array) $producer));
    }

    public function test_producer_is_immutable(): void
    {
        $producer = new NotificationProducerData('employees');

        $this->expectException(Error::class);

        $producer->code = 'documents';
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validProducerCodes(): array
    {
        return [
            'simple' => ['employees'],
            'underscore' => ['social_rules'],
            'tiret' => ['payroll-preparation'],
            'point' => ['time.tracking'],
        ];
    }

    #[DataProvider('validProducerCodes')]
    public function test_valid_producer_codes_are_accepted(string $code): void
    {
        $producer = new NotificationProducerData($code);

        $this->assertSame($code, $producer->code);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidProducerCodes(): array
    {
        return [
            'vide' => [''],
            'commence par un chiffre' => ['1employees'],
            'majuscule' => ['Employees'],
            'espace' => ['social rules'],
            'segment vide' => ['social__rules'],
            'tiret final' => ['employees-'],
            'caractere interdit' => ['employees/admin'],
            'controle' => ["employees\n"],
            'trop long' => [str_repeat('a', NotificationProducerData::MAX_LENGTH + 1)],
        ];
    }

    #[DataProvider('invalidProducerCodes')]
    public function test_invalid_producer_codes_are_rejected(string $code): void
    {
        $this->expectException(InvalidNotificationRequestException::class);

        new NotificationProducerData($code);
    }
}
