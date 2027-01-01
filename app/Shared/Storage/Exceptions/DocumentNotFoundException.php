<?php

namespace App\Shared\Storage\Exceptions;

use RuntimeException;

final class DocumentNotFoundException extends RuntimeException
{
    public function __construct(string $message = 'Document introuvable.')
    {
        parent::__construct($message);
    }
}
