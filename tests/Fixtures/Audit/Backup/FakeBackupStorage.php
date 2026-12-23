<?php

namespace Tests\Fixtures\Audit\Backup;

use App\Shared\Audit\Backup\BackupException;
use App\Shared\Audit\Contracts\BackupStorage;

final class FakeBackupStorage implements BackupStorage
{
    /** @var list<array{0: string, 1?: string, 2?: string}> */
    public array $calls = [];

    /** @var array<string, list<array{version_id: string, contents: string, metadata: array<string, string>}>> */
    private array $objects = [];

    private int $versionCounter = 0;

    public bool $versioningEnabled = true;

    public ?string $failAssertVersioning = null;

    public ?string $failUploadKind = null;

    public ?string $failGetKeyPart = null;

    public ?string $failHeadKeyPart = null;

    public ?string $failStreamHashKeyPart = null;

    public ?string $failDownloadKeyPart = null;

    public bool $omitUploadVersionId = false;

    /** @var (callable(string, string, string): void)|null */
    public $afterUpload = null;

    public function assertVersioningEnabled(): void
    {
        $this->calls[] = ['assertVersioningEnabled'];

        if ($this->failAssertVersioning !== null) {
            throw new BackupException($this->failAssertVersioning);
        }

        if (! $this->versioningEnabled) {
            throw new BackupException('Versioning du bucket de sauvegarde désactivé.');
        }
    }

    public function upload(string $key, string $sourcePath, array $metadata = []): string
    {
        $kind = $metadata['kind'] ?? null;

        if ($this->failUploadKind !== null && ($kind === $this->failUploadKind || str_contains($key, $this->failUploadKind))) {
            $this->calls[] = ['upload-failed', $key];

            throw new BackupException('Téléversement S3 simulé en échec.');
        }

        $contents = file_get_contents($sourcePath);

        if ($contents === false) {
            throw new BackupException('Fichier source de test illisible.');
        }

        $versionId = $this->omitUploadVersionId ? '' : 'v'.sprintf('%08d', ++$this->versionCounter);
        $this->objects[$key][] = [
            'version_id' => $versionId,
            'contents' => $contents,
            'metadata' => $metadata,
        ];
        $this->calls[] = ['upload', $key, $versionId];

        if (is_callable($this->afterUpload)) {
            ($this->afterUpload)($key, $versionId, $kind ?? '');
        }

        return $versionId;
    }

    public function download(string $key, string $destinationPath, ?string $versionId = null): void
    {
        $this->calls[] = ['download', $key, $versionId ?? ''];

        if ($this->failDownloadKeyPart !== null && str_contains($key, $this->failDownloadKeyPart)) {
            throw new BackupException('Téléchargement S3 simulé en échec.');
        }

        $object = $this->findObject($key, $versionId);

        if ($object === null) {
            throw new BackupException('Objet S3 de test introuvable.');
        }

        if (file_put_contents($destinationPath, $object['contents']) === false) {
            throw new BackupException('Écriture du téléchargement de test impossible.');
        }
    }

    public function get(string $key, ?string $versionId = null, int $maxBytes = 16_777_216): ?string
    {
        $this->calls[] = ['get', $key, $versionId ?? ''];

        if ($this->failGetKeyPart !== null && str_contains($key, $this->failGetKeyPart)) {
            throw new BackupException('Lecture S3 simulée en échec.');
        }

        $object = $this->findObject($key, $versionId);

        if ($object === null) {
            return null;
        }

        if (strlen($object['contents']) > $maxBytes) {
            throw new BackupException('Objet S3 de test trop volumineux.');
        }

        return $object['contents'];
    }

    public function head(string $key, ?string $versionId = null): array
    {
        $this->calls[] = ['head', $key, $versionId ?? ''];

        if ($this->failHeadKeyPart !== null && str_contains($key, $this->failHeadKeyPart)) {
            throw new BackupException('Vérification S3 simulée en échec.');
        }

        $object = $this->findObject($key, $versionId);

        if ($object === null) {
            throw new BackupException('Objet S3 de test introuvable.');
        }

        return [
            'size' => strlen($object['contents']),
            'version_id' => $object['version_id'] === '' ? null : $object['version_id'],
            'sha256_metadata' => isset($object['metadata']['sha256']) ? strtolower($object['metadata']['sha256']) : null,
        ];
    }

    public function streamHash(string $key, ?string $versionId = null): array
    {
        $this->calls[] = ['streamHash', $key, $versionId ?? ''];

        if ($this->failStreamHashKeyPart !== null && str_contains($key, $this->failStreamHashKeyPart)) {
            throw new BackupException('Calcul d’empreinte S3 simulé en échec.');
        }

        $object = $this->findObject($key, $versionId);

        if ($object === null) {
            throw new BackupException('Objet S3 de test introuvable.');
        }

        return [
            'size' => strlen($object['contents']),
            'sha256' => hash('sha256', $object['contents']),
        ];
    }

    /**
     * @return list<array{version_id: string, contents: string, metadata: array<string, string>}>
     */
    public function versions(string $key): array
    {
        return $this->objects[$key] ?? [];
    }

    /**
     * @return array{version_id: string, contents: string, metadata: array<string, string>}|null
     */
    public function latest(string $key): ?array
    {
        $versions = $this->objects[$key] ?? [];

        return $versions === [] ? null : $versions[array_key_last($versions)];
    }

    public function latestContents(string $key): ?string
    {
        return $this->latest($key)['contents'] ?? null;
    }

    public function tamperLatest(string $key, string $contents, bool $updateMetadata = false): void
    {
        $index = array_key_last($this->objects[$key] ?? []);

        if ($index === null) {
            throw new BackupException('Objet S3 de test introuvable pour altération.');
        }

        $this->objects[$key][$index]['contents'] = $contents;

        if ($updateMetadata) {
            $this->objects[$key][$index]['metadata']['sha256'] = hash('sha256', $contents);
        }
    }

    /**
     * @return array{version_id: string, contents: string, metadata: array<string, string>}|null
     */
    private function findObject(string $key, ?string $versionId): ?array
    {
        $versions = $this->objects[$key] ?? [];

        if ($versions === []) {
            return null;
        }

        if ($versionId !== null && $versionId !== '') {
            foreach ($versions as $version) {
                if ($version['version_id'] === $versionId) {
                    return $version;
                }
            }

            return null;
        }

        return $versions[array_key_last($versions)];
    }

    /**
     * @return list<string>
     */
    public function uploadedKinds(): array
    {
        $kinds = [];

        foreach ($this->calls as $call) {
            if (($call[0] ?? null) === 'upload' && isset($call[1])) {
                $object = $this->latest($call[1]);
                $kinds[] = $object['metadata']['kind'] ?? $call[1];
            }
        }

        return $kinds;
    }

    public function callPosition(string $name, ?string $keyPart = null): int|false
    {
        foreach ($this->calls as $index => $call) {
            if (($call[0] ?? null) !== $name) {
                continue;
            }

            if ($keyPart === null || str_contains((string) ($call[1] ?? ''), $keyPart)) {
                return $index;
            }
        }

        return false;
    }
}
