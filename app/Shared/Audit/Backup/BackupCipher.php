<?php

namespace App\Shared\Audit\Backup;

final class BackupCipher
{
    public const string MAGIC = 'C2MEBKUP';

    public const int FORMAT_VERSION = 1;

    public const int MAX_FRAME_SIZE = 67_108_864;

    public const int MAX_PLAINTEXT_BYTES = 1_099_511_627_776;

    public const int MAX_BLOCKS = 1_048_576;

    public const int TAG_LENGTH = 16;

    private readonly int $frameSize;

    private readonly int $maxPlaintextBytes;

    public function __construct(?int $frameSize = null, ?int $maxPlaintextBytes = null)
    {
        $frameSize ??= (int) config('audit.backup.frame_size', self::MAX_FRAME_SIZE);
        $maxPlaintextBytes ??= (int) config('audit.backup.max_plaintext_bytes', self::MAX_PLAINTEXT_BYTES);

        if ($frameSize < 1 || $frameSize > self::MAX_FRAME_SIZE) {
            throw new BackupException('Taille de frame invalide.');
        }

        if ($maxPlaintextBytes < 1 || $maxPlaintextBytes > self::MAX_PLAINTEXT_BYTES) {
            throw new BackupException('Plafond de données en clair invalide.');
        }

        $this->frameSize = $frameSize;
        $this->maxPlaintextBytes = $maxPlaintextBytes;
    }

    /**
     * @return array{
     *     size: int,
     *     sha256: string,
     *     block_count: int,
     *     plaintext_size: int,
     *     key_id: string,
     *     frame_size: int
     * }
     */
    public function encryptFile(
        string $sourcePath,
        string $destinationPath,
        string $backupId,
        string $keyId,
        string $masterKey,
        string $manifestSha256,
    ): array {
        $backupId = strtolower(trim($backupId));
        $backupBinary = $this->backupIdBinary($backupId);

        if (strlen($masterKey) !== 32) {
            throw new BackupException('Clé maîtresse invalide.');
        }

        if (! is_file($sourcePath) || ! is_readable($sourcePath)) {
            throw new BackupException('Source de chiffrement introuvable.');
        }

        $plaintextSize = filesize($sourcePath);

        if ($plaintextSize === false) {
            throw new BackupException('Source de chiffrement introuvable.');
        }

        if ($plaintextSize > $this->maxPlaintextBytes) {
            throw new BackupException('Plafond opérationnel de données en clair dépassé.');
        }

        if (strlen($manifestSha256) !== 32) {
            throw new BackupException('Empreinte de manifeste invalide.');
        }

        $blockCount = $plaintextSize === 0
            ? 0
            : (int) ceil($plaintextSize / $this->frameSize);

        if ($blockCount > self::MAX_BLOCKS) {
            throw new BackupException('Nombre de frames supérieur à la limite autorisée.');
        }

        $salt = random_bytes(32);
        $noncePrefix = random_bytes(8);
        $keyId = trim($keyId);

        if ($keyId === '' || strlen($keyId) > 128) {
            throw new BackupException('Identifiant de clé invalide.');
        }

        $derivedKey = hash_hkdf(
            'sha256',
            $masterKey,
            32,
            "RH-C2ME-BACKUP/v1|{$keyId}|{$backupId}",
            $salt,
        );

        $headerCore = $this->buildHeaderCore(
            $backupBinary,
            $keyId,
            $salt,
            $noncePrefix,
            $blockCount,
            $plaintextSize,
            $manifestSha256,
        );
        $headerTag = '';
        $headerCipher = openssl_encrypt(
            '',
            'aes-256-gcm',
            $derivedKey,
            OPENSSL_RAW_DATA,
            $noncePrefix.pack('N', 0),
            $headerTag,
            $headerCore,
            self::TAG_LENGTH,
        );

        if ($headerCipher === false || $headerCipher !== '' || strlen($headerTag) !== self::TAG_LENGTH) {
            throw new BackupException('Chiffrement de l’en-tête impossible.');
        }

        $source = fopen($sourcePath, 'rb');
        $destination = fopen($destinationPath, 'wb');

        if ($source === false || $destination === false) {
            if (is_resource($source)) {
                fclose($source);
            }
            if (is_resource($destination)) {
                fclose($destination);
            }

            @unlink($destinationPath);

            throw new BackupException('Ouverture des fichiers de chiffrement impossible.');
        }

        try {
            $this->writeAll($destination, $headerCore.$headerTag);

            for ($index = 1; $index <= $blockCount; $index++) {
                $expectedLength = $index < $blockCount
                    ? $this->frameSize
                    : $plaintextSize - (($blockCount - 1) * $this->frameSize);
                $plaintext = $this->readExact($source, $expectedLength);

                if (strlen($plaintext) !== $expectedLength) {
                    throw new BackupException('Lecture incomplète de la source de chiffrement.');
                }

                $ciphertextLength = strlen($plaintext);
                $aad = $this->frameAad($backupBinary, $keyId, $blockCount, $index, $expectedLength, $ciphertextLength);
                $tag = '';
                $ciphertext = openssl_encrypt(
                    $plaintext,
                    'aes-256-gcm',
                    $derivedKey,
                    OPENSSL_RAW_DATA,
                    $noncePrefix.pack('N', $index),
                    $tag,
                    $aad,
                    self::TAG_LENGTH,
                );

                if ($ciphertext === false || strlen($tag) !== self::TAG_LENGTH) {
                    throw new BackupException('Chiffrement de frame impossible.');
                }

                if (strlen($ciphertext) !== $ciphertextLength) {
                    throw new BackupException('Longueur de chiffrement incohérente.');
                }

                $this->writeAll(
                    $destination,
                    pack('NNN', $index, $expectedLength, $ciphertextLength).$ciphertext.$tag,
                );
            }

            $extra = fread($source, 1);

            if ($extra !== '' && $extra !== false) {
                throw new BackupException('Source modifiée pendant le chiffrement.');
            }

            fflush($destination);

            if (function_exists('fsync')) {
                @fsync($destination);
            }
        } catch (\Throwable $exception) {
            fclose($source);
            fclose($destination);
            @unlink($destinationPath);

            if ($exception instanceof BackupException) {
                throw $exception;
            }

            throw new BackupException('Chiffrement de la sauvegarde impossible.', 0, $exception);
        }

        fclose($source);
        fclose($destination);

        $hash = hash_file('sha256', $destinationPath);
        $size = filesize($destinationPath);

        if ($hash === false || $size === false) {
            @unlink($destinationPath);

            throw new BackupException('Calcul d’intégrité du fichier chiffré impossible.');
        }

        return [
            'size' => $size,
            'sha256' => $hash,
            'block_count' => $blockCount,
            'plaintext_size' => $plaintextSize,
            'key_id' => $keyId,
            'frame_size' => $this->frameSize,
        ];
    }

    /**
     * @return array{
     *     size: int,
     *     sha256: string,
     *     key_id: string,
     *     backup_id: string,
     *     manifest_sha256: string,
     *     plaintext_size: int,
     *     block_count: int,
     *     frame_size: int
     * }
     */
    public function decryptFile(
        string $sourcePath,
        string $destinationPath,
        string $masterKey,
    ): array {
        if (strlen($masterKey) !== 32) {
            throw new BackupException('Clé maîtresse invalide.');
        }

        if (! is_file($sourcePath) || ! is_readable($sourcePath)) {
            throw new BackupException('Source de déchiffrement introuvable.');
        }

        $tempPath = $destinationPath.'.tmp-'.bin2hex(random_bytes(6));
        $source = fopen($sourcePath, 'rb');
        $destination = fopen($tempPath, 'xb');

        if ($source === false || $destination === false) {
            if (is_resource($source)) {
                fclose($source);
            }
            if (is_resource($destination)) {
                fclose($destination);
            }
            @unlink($tempPath);

            throw new BackupException('Ouverture des fichiers de déchiffrement impossible.');
        }

        try {
            $header = $this->readHeaderFromHandle($source);
            $backupBinary = $header['backup_id_binary'];
            $keyId = $header['key_id'];
            $salt = $header['salt'];
            $noncePrefix = $header['nonce_prefix'];
            $blockCount = $header['block_count'];
            $plaintextSize = $header['plaintext_size'];
            $frameSize = $header['block_size'];
            $derivedKey = hash_hkdf(
                'sha256',
                $masterKey,
                32,
                "RH-C2ME-BACKUP/v1|{$keyId}|{$header['backup_id']}",
                $salt,
            );

            $headerTag = $this->readExact($source, self::TAG_LENGTH);

            if (strlen($headerTag) !== self::TAG_LENGTH) {
                throw new BackupException('En-tête chiffré tronqué.');
            }

            $headerPlaintext = openssl_decrypt(
                '',
                'aes-256-gcm',
                $derivedKey,
                OPENSSL_RAW_DATA,
                $noncePrefix.pack('N', 0),
                $headerTag,
                $header['header_core'],
            );

            if ($headerPlaintext !== '') {
                throw new BackupException('Authentification de l’en-tête échouée.');
            }

            $written = 0;

            for ($index = 1; $index <= $blockCount; $index++) {
                $frameHeader = $this->readExact($source, 12);

                if (strlen($frameHeader) !== 12) {
                    throw new BackupException('Flux chiffré tronqué.');
                }

                $decoded = unpack('Nindex/Nplain/Ncipher', $frameHeader);

                if (! is_array($decoded)) {
                    throw new BackupException('En-tête de frame invalide.');
                }

                $frameIndex = (int) $decoded['index'];
                $plainLength = (int) $decoded['plain'];
                $cipherLength = (int) $decoded['cipher'];

                if ($frameIndex !== $index) {
                    throw new BackupException('Ordre des frames invalide.');
                }

                if ($plainLength < 1 || $plainLength > $frameSize || $cipherLength !== $plainLength) {
                    throw new BackupException('Longueur de frame invalide.');
                }

                $expectedLength = $index < $blockCount
                    ? $frameSize
                    : $plaintextSize - (($blockCount - 1) * $frameSize);

                if ($plainLength !== $expectedLength) {
                    throw new BackupException('Longueur de frame inattendue.');
                }

                $ciphertext = $this->readExact($source, $cipherLength);
                $tag = $this->readExact($source, self::TAG_LENGTH);

                if (strlen($ciphertext) !== $cipherLength || strlen($tag) !== self::TAG_LENGTH) {
                    throw new BackupException('Frame chiffrée tronquée.');
                }

                $aad = $this->frameAad($backupBinary, $keyId, $blockCount, $index, $plainLength, $cipherLength);
                $plaintext = openssl_decrypt(
                    $ciphertext,
                    'aes-256-gcm',
                    $derivedKey,
                    OPENSSL_RAW_DATA,
                    $noncePrefix.pack('N', $index),
                    $tag,
                    $aad,
                );

                if ($plaintext === false) {
                    throw new BackupException('Authentification de frame échouée.');
                }

                $this->writeAll($destination, $plaintext);
                $written += strlen($plaintext);
            }

            $extra = fread($source, 1);

            if ($extra !== '' && $extra !== false) {
                throw new BackupException('Octets supplémentaires détectés après le flux chiffré.');
            }

            if ($written !== $plaintextSize) {
                throw new BackupException('Taille déchiffrée incohérente.');
            }

            fflush($destination);

            if (function_exists('fsync')) {
                @fsync($destination);
            }
        } catch (\Throwable $exception) {
            fclose($source);
            fclose($destination);
            @unlink($tempPath);

            if ($exception instanceof BackupException) {
                throw $exception;
            }

            throw new BackupException('Déchiffrement de la sauvegarde impossible.', 0, $exception);
        }

        fclose($source);
        fclose($destination);

        if (! @rename($tempPath, $destinationPath)) {
            @unlink($tempPath);

            throw new BackupException('Finalisation du fichier déchiffré impossible.');
        }

        $hash = hash_file('sha256', $destinationPath);
        $size = filesize($destinationPath);

        if ($hash === false || $size === false) {
            @unlink($destinationPath);

            throw new BackupException('Calcul d’intégrité du fichier déchiffré impossible.');
        }

        return [
            'size' => $size,
            'sha256' => $hash,
            'key_id' => $header['key_id'],
            'backup_id' => $header['backup_id'],
            'manifest_sha256' => bin2hex($header['manifest_sha256']),
            'plaintext_size' => $header['plaintext_size'],
            'block_count' => $header['block_count'],
            'frame_size' => $header['block_size'],
        ];
    }

    /**
     * @param  resource  $handle
     * @return array{
     *     backup_id: string,
     *     backup_id_binary: string,
     *     key_id: string,
     *     salt: string,
     *     nonce_prefix: string,
     *     block_size: int,
     *     block_count: int,
     *     plaintext_size: int,
     *     manifest_sha256: string,
     *     header_core: string
     * }
     */
    private function readHeaderFromHandle($handle): array
    {
        $prefix = $this->readExact($handle, 16);

        if (strlen($prefix) !== 16) {
            throw new BackupException('En-tête chiffré tronqué.');
        }

        $magic = substr($prefix, 0, 8);
        $decoded = unpack('nversion/nflags/Nlength', substr($prefix, 8, 8));

        if (! is_array($decoded)) {
            throw new BackupException('En-tête chiffré invalide.');
        }

        $version = (int) $decoded['version'];
        $flags = (int) $decoded['flags'];
        $headerCoreLength = (int) $decoded['length'];

        if ($magic !== self::MAGIC || $version !== self::FORMAT_VERSION || $flags !== 0) {
            throw new BackupException('Format d’archive invalide.');
        }

        if ($headerCoreLength < 122 || $headerCoreLength > 250) {
            throw new BackupException('Longueur d’en-tête invalide.');
        }

        $rest = $this->readExact($handle, $headerCoreLength - 16);

        if (strlen($rest) !== $headerCoreLength - 16) {
            throw new BackupException('En-tête chiffré tronqué.');
        }

        $headerCore = $prefix.$rest;

        if (strlen($headerCore) !== $headerCoreLength) {
            throw new BackupException('En-tête chiffré incohérent.');
        }

        $backupBinary = substr($headerCore, 16, 16);
        $keyLengthData = unpack('n', substr($headerCore, 32, 2));
        $keyLength = is_array($keyLengthData) ? (int) $keyLengthData[1] : 0;

        if ($keyLength < 1 || $keyLength > 128) {
            throw new BackupException('Identifiant de clé invalide.');
        }

        $keyId = substr($headerCore, 34, $keyLength);
        $offset = 34 + $keyLength;
        $salt = substr($headerCore, $offset, 32);
        $noncePrefix = substr($headerCore, $offset + 32, 8);
        $sizes = unpack('Nblock_size/Nblock_count/Jplaintext_size', substr($headerCore, $offset + 40, 16));

        if (! is_array($sizes)) {
            throw new BackupException('Dimensions d’en-tête invalides.');
        }

        $blockSize = (int) $sizes['block_size'];
        $blockCount = (int) $sizes['block_count'];
        $plaintextSize = (int) $sizes['plaintext_size'];
        $manifestHash = substr($headerCore, $offset + 56, 32);

        if (
            strlen($salt) !== 32
            || strlen($noncePrefix) !== 8
            || strlen($manifestHash) !== 32
            || $blockSize < 1
            || $blockSize > self::MAX_FRAME_SIZE
            || $plaintextSize < 0
            || $plaintextSize > $this->maxPlaintextBytes
            || $blockCount > self::MAX_BLOCKS
        ) {
            throw new BackupException('Paramètres d’en-tête invalides.');
        }

        $expectedBlocks = $plaintextSize === 0 ? 0 : (int) ceil($plaintextSize / $blockSize);

        if ($blockCount !== $expectedBlocks) {
            throw new BackupException('Nombre de frames incohérent avec la taille.');
        }

        $uuid = bin2hex($backupBinary);
        $backupId = sprintf(
            '%s-%s-%s-%s-%s',
            substr($uuid, 0, 8),
            substr($uuid, 8, 4),
            substr($uuid, 12, 4),
            substr($uuid, 16, 4),
            substr($uuid, 20, 12),
        );

        return [
            'backup_id' => $backupId,
            'backup_id_binary' => $backupBinary,
            'key_id' => $keyId,
            'salt' => $salt,
            'nonce_prefix' => $noncePrefix,
            'block_size' => $blockSize,
            'block_count' => $blockCount,
            'plaintext_size' => $plaintextSize,
            'manifest_sha256' => $manifestHash,
            'header_core' => $headerCore,
        ];
    }

    private function buildHeaderCore(
        string $backupBinary,
        string $keyId,
        string $salt,
        string $noncePrefix,
        int $blockCount,
        int $plaintextSize,
        string $manifestSha256,
    ): string {
        $headerLength = 122 + strlen($keyId);

        return self::MAGIC
            .pack('nnN', self::FORMAT_VERSION, 0, $headerLength)
            .$backupBinary
            .pack('n', strlen($keyId))
            .$keyId
            .$salt
            .$noncePrefix
            .pack('N', $this->frameSize)
            .pack('N', $blockCount)
            .pack('J', $plaintextSize)
            .$manifestSha256;
    }

    private function frameAad(
        string $backupBinary,
        string $keyId,
        int $blockCount,
        int $index,
        int $plaintextLength,
        int $ciphertextLength,
    ): string {
        return self::MAGIC
            .pack('n', self::FORMAT_VERSION)
            .$backupBinary
            .pack('n', strlen($keyId))
            .$keyId
            .pack('N', $blockCount)
            .pack('N', $index)
            .pack('N', $plaintextLength)
            .pack('N', $ciphertextLength);
    }

    private function backupIdBinary(string $backupId): string
    {
        if (! BackupObjectLayout::isValidBackupId($backupId)) {
            throw new BackupException('Identifiant de sauvegarde invalide.');
        }

        $binary = hex2bin(str_replace('-', '', strtolower($backupId)));

        if ($binary === false) {
            throw new BackupException('Identifiant de sauvegarde invalide.');
        }

        return $binary;
    }

    /**
     * @param  resource  $handle
     */
    private function readExact($handle, int $length): string
    {
        $data = '';

        while (strlen($data) < $length && ! feof($handle)) {
            $remaining = $length - strlen($data);

            if ($remaining < 1) {
                break;
            }

            $chunk = fread($handle, $remaining);

            if ($chunk === false || $chunk === '') {
                break;
            }

            $data .= $chunk;
        }

        return $data;
    }

    /**
     * @param  resource  $handle
     */
    private function writeAll($handle, string $data): void
    {
        $written = 0;

        while ($written < strlen($data)) {
            $count = fwrite($handle, substr($data, $written));

            if ($count === false || $count === 0) {
                throw new BackupException('Écriture du fichier chiffré impossible.');
            }

            $written += $count;
        }
    }
}
