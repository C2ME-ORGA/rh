<?php

namespace App\Shared\Authentication\Data;

use InvalidArgumentException;

final readonly class AccessStateData
{
    public function __construct(
        public int $userId,
        public bool $credentialsAvailable,
    ) {
        if ($userId < 1) {
            throw new InvalidArgumentException('L’identifiant utilisateur doit être un entier positif.');
        }
    }
}
