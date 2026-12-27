<?php

namespace App\Shared\Audit\Backup;

use JsonException;
use ZipArchive;

final class BackupArchiveService
{
    public function __construct(
        private readonly BackupManifestService $manifests = new BackupManifestService,
    ) {}

    /**
     * @param  list<array{relative: string, source: string, size: int, sha256: string}>  $files
     */
    public function create(
        string $archivePath,
        string $manifestBytes,
        string $dumpPath,
        array $files,
    ): void {
        $zip = new ZipArchive;

        if ($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new BackupException('Création de l’archive source impossible.');
        }

        try {
            if (! $zip->addFromString('manifest.json', $manifestBytes)) {
                throw new BackupException('Ajout du manifeste à l’archive impossible.');
            }

            if (! $zip->addFile($dumpPath, 'database/dump.sql')) {
                throw new BackupException('Ajout du dump SQL à l’archive impossible.');
            }

            foreach ($files as $file) {
                if (! $zip->addFile($file['source'], 'files/'.$file['relative'])) {
                    throw new BackupException('Ajout d’un fichier à l’archive impossible.');
                }
            }

            if (! $zip->close()) {
                throw new BackupException('Finalisation de l’archive source impossible.');
            }
        } catch (\Throwable $exception) {
            @$zip->close();
            @unlink($archivePath);

            throw $exception;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function verify(string $archivePath, ?string $expectedManifestSha256 = null): array
    {
        $zip = new ZipArchive;

        if ($zip->open($archivePath, ZipArchive::RDONLY) !== true) {
            throw new BackupException('Ouverture de l’archive impossible.');
        }

        try {
            $names = [];

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = $zip->getNameIndex($index);

                if (! is_string($name) || ! $this->isSafeEntryName($name)) {
                    throw new BackupException('Chemin d’archive dangereux.');
                }

                if (isset($names[$name])) {
                    throw new BackupException('Entrée d’archive dupliquée.');
                }

                $names[$name] = true;
            }

            $manifestBytes = $zip->getFromName('manifest.json');

            if (! is_string($manifestBytes) || strlen($manifestBytes) > BackupSignedDocument::MAX_BYTES) {
                throw new BackupException('Manifeste absent ou trop volumineux dans l’archive.');
            }

            $manifestHash = hash('sha256', $manifestBytes);

            if ($expectedManifestSha256 !== null && ! hash_equals(strtolower($expectedManifestSha256), $manifestHash)) {
                throw new BackupException('Empreinte du manifeste incohérente.');
            }

            try {
                $manifest = json_decode($manifestBytes, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new BackupException('Manifeste invalide.');
            }

            if (! is_array($manifest)) {
                throw new BackupException('Structure du manifeste invalide.');
            }

            $this->manifests->validate($manifest);

            $expectedEntries = [
                'manifest.json',
                'database/dump.sql',
            ];

            /** @var list<array{path: string, size: int, sha256: string}> $manifestFiles */
            $manifestFiles = $manifest['files'];

            foreach ($manifestFiles as $file) {
                $expectedEntries[] = 'files/'.$file['path'];
            }

            $actualEntries = array_keys($names);
            sort($actualEntries, SORT_STRING);
            sort($expectedEntries, SORT_STRING);

            if ($actualEntries !== $expectedEntries) {
                throw new BackupException('Entrées inattendues ou manquantes dans l’archive.');
            }

            $database = $manifest['database'];

            $this->verifyEntry(
                $zip,
                'database/dump.sql',
                (int) $database['size'],
                (string) $database['sha256'],
            );

            foreach ($manifestFiles as $file) {
                $this->verifyEntry(
                    $zip,
                    'files/'.$file['path'],
                    (int) $file['size'],
                    (string) $file['sha256'],
                );
            }

            return $manifest;
        } finally {
            $zip->close();
        }
    }

    public function extractDump(
        string $archivePath,
        string $destinationPath,
        int $expectedSize,
        string $expectedSha256,
    ): void {
        if (file_exists($destinationPath) || is_link($destinationPath)) {
            throw new BackupException('Le fichier de dump cible existe déjà.');
        }

        $zip = new ZipArchive;

        if ($zip->open($archivePath, ZipArchive::RDONLY) !== true) {
            throw new BackupException('Ouverture de l’archive impossible.');
        }

        try {
            try {
                $stream = $zip->getStream('database/dump.sql');
                $out = fopen($destinationPath, 'xb');

                if (! is_resource($stream) || $out === false) {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                    if (is_resource($out)) {
                        fclose($out);
                    }

                    throw new BackupException('Extraction du dump impossible.');
                }

                try {
                    $written = $this->copyStreamLimited($stream, $out, $expectedSize);
                } finally {
                    fclose($stream);
                    fclose($out);
                }

                $hash = hash_file('sha256', $destinationPath);
                $size = filesize($destinationPath);

                if (
                    $written !== $expectedSize
                    || $size !== $expectedSize
                    || $hash === false
                    || ! hash_equals(strtolower($expectedSha256), $hash)
                ) {
                    throw new BackupException('Dump extrait incohérent.');
                }

                @chmod($destinationPath, 0600);
            } catch (\Throwable $exception) {
                @unlink($destinationPath);

                throw $exception;
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    public function extractFiles(string $archivePath, array $manifest, string $targetDirectory): void
    {
        $this->manifests->validate($manifest);

        if (is_link($targetDirectory)) {
            throw new BackupException('Le répertoire de fichiers cible ne doit pas être un lien symbolique.');
        }

        if (file_exists($targetDirectory)) {
            if (! is_dir($targetDirectory)) {
                throw new BackupException('Le répertoire de fichiers cible n’est pas un répertoire.');
            }

            $entries = scandir($targetDirectory);

            if ($entries === false || count($entries) > 2) {
                throw new BackupException('Répertoire de fichiers cible non vide.');
            }
        } elseif (! @mkdir($targetDirectory, 0700, true) && ! is_dir($targetDirectory)) {
            throw new BackupException('Création du répertoire de fichiers cible impossible.');
        }

        @chmod($targetDirectory, 0700);

        $zip = new ZipArchive;

        if ($zip->open($archivePath, ZipArchive::RDONLY) !== true) {
            throw new BackupException('Ouverture de l’archive impossible.');
        }

        try {
            /** @var list<array{path: string, size: int, sha256: string}> $files */
            $files = $manifest['files'];

            foreach ($files as $file) {
                $relative = $file['path'];
                $entry = 'files/'.$relative;

                if (! $this->isSafeEntryName($entry)) {
                    throw new BackupException('Chemin d’extraction dangereux.');
                }

                $targetPath = $targetDirectory.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
                $parent = dirname($targetPath);

                if (! is_dir($parent) && ! @mkdir($parent, 0700, true) && ! is_dir($parent)) {
                    throw new BackupException('Création du répertoire d’extraction impossible.');
                }

                if (file_exists($targetPath) || is_link($targetPath)) {
                    throw new BackupException('Un fichier cible existe déjà.');
                }

                $stream = $zip->getStream($entry);
                $out = fopen($targetPath, 'xb');

                if (! is_resource($stream) || $out === false) {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                    if (is_resource($out)) {
                        fclose($out);
                    }

                    throw new BackupException('Extraction d’un fichier impossible.');
                }

                try {
                    $written = $this->copyStreamLimited($stream, $out, $file['size']);
                } finally {
                    fclose($stream);
                    fclose($out);
                }

                $hash = hash_file('sha256', $targetPath);
                $size = filesize($targetPath);

                if (
                    $written !== $file['size']
                    || $size !== $file['size']
                    || $hash === false
                    || ! hash_equals(strtolower($file['sha256']), $hash)
                ) {
                    @unlink($targetPath);

                    throw new BackupException('Fichier extrait incohérent.');
                }

                @chmod($targetPath, 0600);
            }
        } finally {
            $zip->close();
        }
    }

    private function verifyEntry(ZipArchive $zip, string $entry, int $expectedSize, string $expectedSha256): void
    {
        if ($expectedSize < 0 || ! BackupManifestService::isSha256($expectedSha256)) {
            throw new BackupException('Empreinte de fichier attendue invalide.');
        }

        $stat = $zip->statName($entry);

        if (! is_array($stat) || (int) $stat['size'] !== $expectedSize) {
            throw new BackupException("Taille d’entrée d’archive incohérente : {$entry}.");
        }

        $stream = $zip->getStream($entry);

        if (! is_resource($stream)) {
            throw new BackupException("Lecture d’entrée d’archive impossible : {$entry}.");
        }

        $context = hash_init('sha256');
        $read = 0;

        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 1024 * 1024);

                if ($chunk === false) {
                    throw new BackupException("Lecture d’entrée d’archive impossible : {$entry}.");
                }

                if ($chunk === '') {
                    continue;
                }

                $read += strlen($chunk);

                if ($read > $expectedSize) {
                    throw new BackupException("Taille d’entrée d’archive incohérente : {$entry}.");
                }

                hash_update($context, $chunk);
            }
        } finally {
            fclose($stream);
        }

        if ($read !== $expectedSize) {
            throw new BackupException("Taille d’entrée d’archive incohérente : {$entry}.");
        }

        if (! hash_equals(strtolower($expectedSha256), hash_final($context))) {
            throw new BackupException("Empreinte d’entrée d’archive incohérente : {$entry}.");
        }
    }

    /**
     * @param  resource  $stream
     * @param  resource  $out
     */
    private function copyStreamLimited($stream, $out, int $expectedSize): int
    {
        $written = 0;

        while (! feof($stream)) {
            $chunk = fread($stream, 1024 * 1024);

            if ($chunk === false) {
                throw new BackupException('Lecture d’archive impossible.');
            }

            if ($chunk === '') {
                continue;
            }

            $written += strlen($chunk);

            if ($written > $expectedSize) {
                throw new BackupException('Entrée d’archive plus volumineuse qu’annoncé.');
            }

            $offset = 0;

            while ($offset < strlen($chunk)) {
                $count = fwrite($out, substr($chunk, $offset));

                if ($count === false || $count === 0) {
                    throw new BackupException('Écriture locale impossible.');
                }

                $offset += $count;
            }
        }

        return $written;
    }

    private function isSafeEntryName(string $name): bool
    {
        if (
            $name === ''
            || str_starts_with($name, '/')
            || str_contains($name, '\\')
            || str_contains($name, "\0")
            || preg_match('/^[A-Za-z]:/', $name) === 1
        ) {
            return false;
        }

        $segments = explode('/', $name);

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }
}
