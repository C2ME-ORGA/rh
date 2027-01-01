<?php

namespace App\Shared\Storage\Enums;

enum ChecksumAlgorithm: string
{
    case Sha256 = 'sha256';

    public function hexLength(): int
    {
        return match ($this) {
            self::Sha256 => 64,
        };
    }
}
