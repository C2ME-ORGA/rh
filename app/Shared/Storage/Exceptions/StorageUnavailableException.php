<?php

namespace App\Shared\Storage\Exceptions;

use RuntimeException;

final class StorageUnavailableException extends RuntimeException
{
    public function __construct(string $message = 'Le service de stockage documentaire est indisponible.')
    {
        parent::__construct($message);
    }
}
