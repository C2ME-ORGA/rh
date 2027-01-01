<?php

namespace App\Shared\Storage\Exceptions;

use RuntimeException;

final class DocumentDeletedException extends RuntimeException
{
    public function __construct(string $message = 'Document supprimé logiquement.')
    {
        parent::__construct($message);
    }
}
