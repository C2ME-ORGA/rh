<?php

namespace App\Shared\Storage\Exceptions;

use RuntimeException;

final class DocumentVersionNotFoundException extends RuntimeException
{
    public function __construct(string $message = 'Version du document introuvable.')
    {
        parent::__construct($message);
    }
}
