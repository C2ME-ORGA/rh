<?php

namespace Tests\Unit\Shared\Authentication;

use App\Shared\Authentication\Data\AccessStateData;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AccessStateDataTest extends TestCase
{
    public function test_valid_state_exposes_identifier_and_credential_availability(): void
    {
        $state = new AccessStateData(42, true);

        $this->assertSame(42, $state->userId);
        $this->assertTrue($state->credentialsAvailable);

        $unavailable = new AccessStateData(7, false);

        $this->assertSame(7, $unavailable->userId);
        $this->assertFalse($unavailable->credentialsAvailable);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function invalidUserIds(): array
    {
        return [
            'zéro' => [0],
            'négatif' => [-1],
        ];
    }

    #[DataProvider('invalidUserIds')]
    public function test_non_positive_user_identifier_is_rejected(int $userId): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AccessStateData($userId, true);
    }
}
