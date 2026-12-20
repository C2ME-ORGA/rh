<?php

namespace App\Shared\Authorization\Data;

use App\Shared\Authorization\Support\PermissionCode;
use InvalidArgumentException;

final readonly class PermissionDefinition
{
    public function __construct(
        public string $code,
        public string $name,
        public string $domain,
        public ?string $description = null,
        public bool $isSensitive = false,
    ) {
        if (! PermissionCode::isValid($code)) {
            throw new InvalidArgumentException("Code de permission invalide : {$code}.");
        }

        if (! PermissionCode::belongsToDomain($code, $domain)) {
            throw new InvalidArgumentException("La permission {$code} n’appartient pas au domaine {$domain}.");
        }

        if (trim($name) === '') {
            throw new InvalidArgumentException('Le libellé d’une permission ne peut pas être vide.');
        }
    }
}
