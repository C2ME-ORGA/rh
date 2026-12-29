<?php

namespace Tests\Unit\Shared\Authentication;

use App\Shared\Authentication\Data\IdentityData;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IdentityDataTest extends TestCase
{
    public function test_valid_identity_exposes_only_user_identifier(): void
    {
        $identity = new IdentityData(42);

        $this->assertSame(42, $identity->userId);
        $this->assertSame(['userId'], array_keys((array) $identity));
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

        new IdentityData($userId);
    }
}
