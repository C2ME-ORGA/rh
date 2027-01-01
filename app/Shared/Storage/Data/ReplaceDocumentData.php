<?php

namespace App\Shared\Storage\Data;

final readonly class ReplaceDocumentData
{
    public function __construct(
        public DocumentIdentifierData $document,
        public DocumentUploadData $newVersion,
    ) {}
}
