<?php

namespace App\Shared\Storage\Support;

interface DocumentIdentifierGenerator
{
    public function newDocumentId(): string;

    public function newVersionId(): string;
}
