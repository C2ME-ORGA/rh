<?php

namespace App\Shared\Storage\Support;

use Illuminate\Support\Str;

final class UuidDocumentIdentifierGenerator implements DocumentIdentifierGenerator
{
    public function newDocumentId(): string
    {
        return strtolower((string) Str::uuid());
    }

    public function newVersionId(): string
    {
        return strtolower((string) Str::uuid());
    }
}
