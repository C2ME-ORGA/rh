<?php

namespace App\Shared\Audit\Contracts;

interface BackupStorage
{
    public function assertVersioningEnabled(): void;

    /**
     * @param  array<string, string>  $metadata
     * @return string VersionId S3 de l'objet publié.
     */
    public function upload(string $key, string $sourcePath, array $metadata = []): string;

    public function download(string $key, string $destinationPath, ?string $versionId = null): void;

    public function get(string $key, ?string $versionId = null, int $maxBytes = 16_777_216): ?string;

    /**
     * @return array{size: int, version_id: ?string, sha256_metadata: ?string}
     */
    public function head(string $key, ?string $versionId = null): array;

    /**
     * @return array{size: int, sha256: string}
     */
    public function streamHash(string $key, ?string $versionId = null): array;
}
