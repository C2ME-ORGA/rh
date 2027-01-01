<?php

namespace Tests\Unit\Shared\Storage;

use App\Shared\Storage\Data\FileSecurityStatusData;
use App\Shared\Storage\Enums\FileSecurityStatus;
use App\Shared\Storage\Exceptions\InvalidStorageRequestException;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FileSecurityStatusDataTest extends TestCase
{
    public function test_unchecked_status_has_no_check_timestamp(): void
    {
        $status = new FileSecurityStatusData(FileSecurityStatus::NotScanned);

        $this->assertSame(FileSecurityStatus::NotScanned, $status->status);
        $this->assertNull($status->checkedAt);
    }

    public function test_pending_status_has_no_check_timestamp(): void
    {
        $status = new FileSecurityStatusData(FileSecurityStatus::Pending);

        $this->assertSame(FileSecurityStatus::Pending, $status->status);
        $this->assertNull($status->checkedAt);
    }

    /**
     * @return array<string, array{FileSecurityStatus}>
     */
    public static function checkedStatuses(): array
    {
        return [
            'sain' => [FileSecurityStatus::Clean],
            'rejete' => [FileSecurityStatus::Rejected],
            'erreur' => [FileSecurityStatus::Error],
        ];
    }

    #[DataProvider('checkedStatuses')]
    public function test_effective_status_requires_check_timestamp(FileSecurityStatus $fileStatus): void
    {
        $checkedAt = new DateTimeImmutable('2027-01-01T10:00:00+01:00');
        $status = new FileSecurityStatusData($fileStatus, $checkedAt);

        $this->assertSame($fileStatus, $status->status);
        $this->assertSame($checkedAt, $status->checkedAt);
    }

    #[DataProvider('checkedStatuses')]
    public function test_effective_status_without_timestamp_is_rejected(FileSecurityStatus $fileStatus): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new FileSecurityStatusData($fileStatus);
    }

    /**
     * @return array<string, array{FileSecurityStatus}>
     */
    public static function uncheckedStatuses(): array
    {
        return [
            'non controle' => [FileSecurityStatus::NotScanned],
            'en attente' => [FileSecurityStatus::Pending],
        ];
    }

    #[DataProvider('uncheckedStatuses')]
    public function test_unchecked_status_with_timestamp_is_rejected(FileSecurityStatus $fileStatus): void
    {
        $this->expectException(InvalidStorageRequestException::class);

        new FileSecurityStatusData($fileStatus, new DateTimeImmutable);
    }
}
