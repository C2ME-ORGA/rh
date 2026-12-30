<?php

namespace Tests\Unit\Shared\Notifications;

use App\Shared\Notifications\Data\NotificationDistributionData;
use App\Shared\Notifications\Data\NotificationRequestResultData;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Enums\NotificationRequestOutcome;
use DateTimeImmutable;
use Error;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NotificationResultDataTest extends TestCase
{
    private const string VALID_UUID = '550e8400-e29b-41d4-a716-446655440000';

    private function validDistribution(
        string $id = self::VALID_UUID,
        NotificationChannel $channel = NotificationChannel::Internal,
    ): NotificationDistributionData {
        return new NotificationDistributionData(
            distributionId: $id,
            channel: $channel,
            status: NotificationDistributionStatus::Planned,
            attempts: 0,
            createdAt: new DateTimeImmutable('2026-12-30T10:00:00+00:00'),
        );
    }

    public function test_valid_distribution_and_result_are_immutable(): void
    {
        $distribution = $this->validDistribution();
        $result = new NotificationRequestResultData(
            requestId: '550e8400-e29b-41d4-a716-446655440001',
            outcome: NotificationRequestOutcome::Accepted,
            distributions: [$distribution],
        );

        $this->assertSame(
            [
                'distributionId',
                'channel',
                'status',
                'attempts',
                'createdAt',
                'lastAttemptAt',
                'processedAt',
            ],
            array_keys((array) $distribution),
        );
        $this->assertSame(['distributions', 'requestId', 'outcome'], array_keys((array) $result));
        $this->assertSame($distribution, $result->distributions[0]);

        $this->expectException(Error::class);
        $result->requestId = '550e8400-e29b-41d4-a716-446655440002';
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidUuids(): array
    {
        return [
            'vide' => [''],
            'non uuid' => ['distribution-1'],
        ];
    }

    #[DataProvider('invalidUuids')]
    public function test_distribution_identifier_must_be_a_uuid(string $uuid): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->validDistribution(id: $uuid);
    }

    public function test_distribution_attempts_cannot_be_negative(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NotificationDistributionData(
            distributionId: self::VALID_UUID,
            channel: NotificationChannel::Internal,
            status: NotificationDistributionStatus::Planned,
            attempts: -1,
            createdAt: new DateTimeImmutable,
        );
    }

    public function test_result_requires_a_non_empty_list_of_distributions(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NotificationRequestResultData(
            requestId: self::VALID_UUID,
            outcome: NotificationRequestOutcome::Accepted,
            distributions: [],
        );
    }

    public function test_result_rejects_non_list_distributions(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NotificationRequestResultData(
            requestId: self::VALID_UUID,
            outcome: NotificationRequestOutcome::Accepted,
            distributions: ['internal' => $this->validDistribution()],
        );
    }

    public function test_result_rejects_unknown_distribution_items(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NotificationRequestResultData(
            requestId: self::VALID_UUID,
            outcome: NotificationRequestOutcome::Accepted,
            distributions: ['internal'],
        );
    }

    public function test_result_rejects_duplicate_channels(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NotificationRequestResultData(
            requestId: self::VALID_UUID,
            outcome: NotificationRequestOutcome::Accepted,
            distributions: [
                $this->validDistribution(),
                $this->validDistribution('550e8400-e29b-41d4-a716-446655440003'),
            ],
        );
    }
}
