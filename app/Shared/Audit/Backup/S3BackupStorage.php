<?php

namespace App\Shared\Audit\Backup;

use App\Shared\Audit\Contracts\BackupStorage;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\S3\MultipartUploader;
use Aws\S3\S3Client;
use Throwable;

final class S3BackupStorage implements BackupStorage
{
    private const int MULTIPART_THRESHOLD = 16_777_216;

    private const int PART_SIZE = 16_777_216;

    public function __construct(
        private readonly ?S3Client $injectedClient = null,
    ) {}

    public function assertVersioningEnabled(): void
    {
        try {
            $result = $this->client()->getBucketVersioning(['Bucket' => $this->bucket()]);

            if (($result['Status'] ?? null) !== 'Enabled') {
                throw new BackupException('Versioning du bucket de sauvegarde désactivé.');
            }
        } catch (BackupException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new BackupException('Impossible de vérifier le versioning du bucket de sauvegarde.', 0, $exception);
        }
    }

    /**
     * @param  array<string, string>  $metadata
     */
    public function upload(string $key, string $sourcePath, array $metadata = []): string
    {
        $this->assertSafeKey($key);

        if (! is_file($sourcePath) || ! is_readable($sourcePath)) {
            throw new BackupException('Fichier à téléverser introuvable.');
        }

        $size = filesize($sourcePath);

        if ($size === false) {
            throw new BackupException('Fichier à téléverser introuvable.');
        }

        $stream = fopen($sourcePath, 'rb');

        if ($stream === false) {
            throw new BackupException('Fichier à téléverser illisible.');
        }

        $normalizedMetadata = [];

        foreach ($metadata as $name => $value) {
            if ($name === '' || str_contains($value, "\r") || str_contains($value, "\n")) {
                fclose($stream);

                throw new BackupException('Métadonnées S3 invalides.');
            }

            $normalizedMetadata[$name] = $value;
        }

        try {
            if ($size <= self::MULTIPART_THRESHOLD) {
                $result = $this->client()->putObject([
                    'Bucket' => $this->bucket(),
                    'Key' => $key,
                    'Body' => $stream,
                    'ContentType' => 'application/octet-stream',
                    'ContentLength' => $size,
                    'Metadata' => $normalizedMetadata,
                ]);
            } else {
                $uploader = new MultipartUploader($this->client(), $stream, [
                    'bucket' => $this->bucket(),
                    'key' => $key,
                    'part_size' => self::PART_SIZE,
                    'concurrency' => 3,
                    'before_initiate' => static function (CommandInterface $command) use ($normalizedMetadata): void {
                        $command['ContentType'] = 'application/octet-stream';
                        $command['Metadata'] = $normalizedMetadata;
                    },
                ]);

                $result = $uploader->upload();
            }

            $versionId = $result['VersionId'] ?? null;

            if (! is_string($versionId) || trim($versionId) === '') {
                throw new BackupException('VersionId S3 absent après téléversement.');
            }

            return $versionId;
        } catch (BackupException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new BackupException('Téléversement S3 de la sauvegarde impossible.', 0, $exception);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function download(string $key, string $destinationPath, ?string $versionId = null): void
    {
        $this->assertSafeKey($key);
        $params = $this->objectParams($key, $versionId);
        $out = fopen($destinationPath, 'xb');

        if ($out === false) {
            throw new BackupException('Destination de téléchargement S3 impossible.');
        }

        $failed = false;

        try {
            $result = $this->client()->getObject($params);
            $body = $result['Body'] ?? null;

            if (! is_object($body) || ! method_exists($body, 'read') || ! method_exists($body, 'eof')) {
                throw new BackupException('Flux S3 invalide.');
            }

            while (! $body->eof()) {
                $chunk = $body->read(1024 * 1024);

                if ($chunk === '') {
                    break;
                }

                $offset = 0;

                while ($offset < strlen($chunk)) {
                    $count = fwrite($out, substr($chunk, $offset));

                    if ($count === false || $count === 0) {
                        throw new BackupException('Écriture locale du téléchargement S3 impossible.');
                    }

                    $offset += $count;
                }
            }

            fflush($out);

            if (function_exists('fsync')) {
                @fsync($out);
            }
        } catch (BackupException $exception) {
            $failed = true;
            throw $exception;
        } catch (Throwable $exception) {
            $failed = true;

            throw new BackupException('Téléchargement S3 impossible.', 0, $exception);
        } finally {
            fclose($out);

            if ($failed) {
                @unlink($destinationPath);
            }
        }
    }

    public function get(string $key, ?string $versionId = null, int $maxBytes = 16_777_216): ?string
    {
        $this->assertSafeKey($key);

        if ($maxBytes < 1) {
            throw new BackupException('Limite de lecture S3 invalide.');
        }

        try {
            $result = $this->client()->getObject($this->objectParams($key, $versionId));
            $body = $result['Body'] ?? null;

            if (! is_object($body) || ! method_exists($body, 'read') || ! method_exists($body, 'eof')) {
                throw new BackupException('Contenu S3 invalide.');
            }

            $contents = '';
            $size = 0;

            while (! $body->eof()) {
                $chunk = $body->read(min(1024 * 1024, $maxBytes - $size + 1));

                if ($chunk === '') {
                    break;
                }

                $size += strlen($chunk);

                if ($size > $maxBytes) {
                    throw new BackupException('Objet S3 trop volumineux pour une lecture en mémoire.');
                }

                $contents .= $chunk;
            }

            return $contents;
        } catch (AwsException $exception) {
            if (in_array($exception->getAwsErrorCode(), ['NoSuchKey', 'NotFound', '404'], true)) {
                return null;
            }

            throw new BackupException('Lecture de l’objet S3 impossible.', 0, $exception);
        } catch (BackupException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new BackupException('Lecture de l’objet S3 impossible.', 0, $exception);
        }
    }

    public function head(string $key, ?string $versionId = null): array
    {
        $this->assertSafeKey($key);

        try {
            $result = $this->client()->headObject($this->objectParams($key, $versionId));
            $metadata = $result['Metadata'] ?? [];
            $metadata = is_array($metadata) ? $metadata : [];

            return [
                'size' => (int) ($result['ContentLength'] ?? -1),
                'version_id' => isset($result['VersionId']) && is_string($result['VersionId'])
                    ? $result['VersionId']
                    : null,
                'sha256_metadata' => isset($metadata['sha256']) && is_string($metadata['sha256'])
                    ? strtolower($metadata['sha256'])
                    : null,
            ];
        } catch (BackupException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new BackupException('Vérification de l’objet S3 impossible.', 0, $exception);
        }
    }

    public function streamHash(string $key, ?string $versionId = null): array
    {
        $this->assertSafeKey($key);

        try {
            $result = $this->client()->getObject($this->objectParams($key, $versionId));
            $body = $result['Body'] ?? null;

            if (! is_object($body) || ! method_exists($body, 'read') || ! method_exists($body, 'eof')) {
                throw new BackupException('Flux S3 invalide.');
            }

            $context = hash_init('sha256');
            $size = 0;

            while (! $body->eof()) {
                $chunk = $body->read(1024 * 1024);

                if ($chunk === '') {
                    break;
                }

                $size += strlen($chunk);
                hash_update($context, $chunk);
            }

            return [
                'size' => $size,
                'sha256' => hash_final($context),
            ];
        } catch (BackupException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new BackupException('Calcul de l’empreinte distante S3 impossible.', 0, $exception);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function objectParams(string $key, ?string $versionId): array
    {
        $params = [
            'Bucket' => $this->bucket(),
            'Key' => $key,
        ];

        if ($versionId !== null && $versionId !== '') {
            $params['VersionId'] = $versionId;
        }

        return $params;
    }

    private function client(): S3Client
    {
        if ($this->injectedClient instanceof S3Client) {
            return $this->injectedClient;
        }

        $key = config('audit.backup.access_key');
        $secret = config('audit.backup.secret_key');
        $region = config('audit.backup.region');
        $endpoint = config('audit.backup.endpoint');

        if (
            ! is_string($key) || trim($key) === ''
            || ! is_string($secret) || trim($secret) === ''
            || ! is_string($region) || trim($region) === ''
            || ! is_string($endpoint) || trim($endpoint) === ''
        ) {
            throw new BackupException('Configuration S3 de sauvegarde incomplète.');
        }

        $scheme = parse_url(trim($endpoint), PHP_URL_SCHEME);

        if (! is_string($scheme) || strtolower($scheme) !== 'https') {
            throw new BackupException('Le point de terminaison S3 doit utiliser HTTPS.');
        }

        return new S3Client([
            'version' => 'latest',
            'region' => trim($region),
            'endpoint' => trim($endpoint),
            'use_path_style_endpoint' => (bool) config('audit.backup.use_path_style_endpoint', false),
            'credentials' => [
                'key' => trim($key),
                'secret' => trim($secret),
            ],
            'http' => [
                'connect_timeout' => 10,
                'timeout' => 120,
            ],
        ]);
    }

    private function bucket(): string
    {
        $bucket = config('audit.backup.bucket');

        if (! is_string($bucket) || trim($bucket) === '') {
            throw new BackupException('Bucket S3 de sauvegarde non configuré.');
        }

        return trim($bucket);
    }

    private function assertSafeKey(string $key): void
    {
        if (
            $key === ''
            || strlen($key) > 1024
            || str_starts_with($key, '/')
            || str_contains($key, '\\')
            || str_contains($key, "\0")
            || in_array('..', explode('/', $key), true)
        ) {
            throw new BackupException('Clé d’objet S3 invalide.');
        }
    }
}
