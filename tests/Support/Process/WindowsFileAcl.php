<?php

namespace Tests\Support\Process;

use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class WindowsFileAcl
{
    private const int FULL_CONTROL = 2032127;

    private static ?string $currentUserSid = null;

    public static function isSupported(): bool
    {
        return DIRECTORY_SEPARATOR === '\\';
    }

    public static function restrict(string $path, bool $isDirectory): void
    {
        if (! self::isSupported()) {
            throw new RuntimeException('Les ACL Windows ne sont pas disponibles sur cette plateforme.');
        }

        $resolved = realpath($path);

        if (
            ! is_string($resolved)
            || is_link($path)
            || ($isDirectory && ! is_dir($resolved))
            || (! $isDirectory && ! is_file($resolved))
        ) {
            throw new RuntimeException('Chemin invalide pour une ACL Windows restrictive.');
        }

        $sid = self::currentUserSid();
        $grant = '*'.$sid.':'.($isDirectory ? '(OI)(CI)F' : 'F');

        try {
            $process = new Process(
                ['icacls.exe', $resolved, '/inheritance:r', '/grant:r', $grant],
                null,
                null,
                null,
                15,
            );
            $process->run();
        } catch (Throwable) {
            throw new RuntimeException('Application des ACL Windows restrictives impossible.');
        }

        if (! $process->isSuccessful()) {
            throw new RuntimeException('Application des ACL Windows restrictives impossible.');
        }

        self::assertRestricted($resolved, $isDirectory);
    }

    public static function assertRestricted(string $path, bool $isDirectory): void
    {
        if (! self::isSupported()) {
            throw new RuntimeException('Les ACL Windows ne sont pas disponibles sur cette plateforme.');
        }

        $resolved = realpath($path);

        if (
            ! is_string($resolved)
            || is_link($path)
            || ($isDirectory && ! is_dir($resolved))
            || (! $isDirectory && ! is_file($resolved))
        ) {
            throw new RuntimeException('Chemin invalide pour la vérification des ACL Windows.');
        }

        $sid = self::currentUserSid();
        $rules = self::readRules($resolved);

        if (count($rules) !== 1) {
            throw new RuntimeException('ACL Windows non restrictives sur le canal temporaire protégé.');
        }

        $rule = $rules[0];

        if (
            $rule['sid'] !== $sid
            || $rule['inherited'] !== false
            || $rule['access'] !== 'Allow'
            || $rule['rights'] !== self::FULL_CONTROL
        ) {
            throw new RuntimeException('ACL Windows non restrictives sur le canal temporaire protégé.');
        }

        if ($isDirectory) {
            if (
                ! str_contains($rule['inheritance'], 'ContainerInherit')
                || ! str_contains($rule['inheritance'], 'ObjectInherit')
            ) {
                throw new RuntimeException('ACL Windows non restrictives sur le canal temporaire protégé.');
            }
        } elseif ($rule['inheritance'] !== 'None') {
            throw new RuntimeException('ACL Windows non restrictives sur le canal temporaire protégé.');
        }
    }

    /**
     * @return list<array{sid: string, inherited: bool, access: string, rights: int, inheritance: string}>
     */
    private static function readRules(string $path): array
    {
        $script = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
$target = $env:RC246_ACL_TARGET
$acl = Get-Acl -LiteralPath $target
$rules = @($acl.Access | ForEach-Object {
    $sid = $_.IdentityReference.Translate([System.Security.Principal.SecurityIdentifier]).Value
    [pscustomobject]@{
        sid = [string]$sid
        inherited = [bool]$_.IsInherited
        access = [string]$_.AccessControlType
        rights = [int64]$_.FileSystemRights
        inheritance = [string]$_.InheritanceFlags
    }
})
ConvertTo-Json -InputObject @($rules) -Compress
POWERSHELL;

        try {
            $process = new Process(
                [
                    'powershell.exe',
                    '-NoProfile',
                    '-NonInteractive',
                    '-ExecutionPolicy',
                    'Bypass',
                    '-EncodedCommand',
                    base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8')),
                ],
                null,
                ['RC246_ACL_TARGET' => $path],
                null,
                15,
            );
            $process->run();

            if (! $process->isSuccessful()) {
                throw new RuntimeException('Vérification des ACL Windows impossible.');
            }

            $decoded = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            if ($exception instanceof RuntimeException) {
                throw $exception;
            }

            throw new RuntimeException('Vérification des ACL Windows impossible.', 0, $exception);
        }

        if (! is_array($decoded)) {
            throw new RuntimeException('Vérification des ACL Windows impossible.');
        }

        if (isset($decoded['sid'])) {
            $decoded = [$decoded];
        }

        $rules = [];

        foreach ($decoded as $rule) {
            if (
                ! is_array($rule)
                || ! is_string($rule['sid'] ?? null)
                || ! is_bool($rule['inherited'] ?? null)
                || ! is_string($rule['access'] ?? null)
                || ! is_int($rule['rights'] ?? null)
                || ! is_string($rule['inheritance'] ?? null)
            ) {
                throw new RuntimeException('Vérification des ACL Windows impossible.');
            }

            $rules[] = [
                'sid' => $rule['sid'],
                'inherited' => $rule['inherited'],
                'access' => $rule['access'],
                'rights' => $rule['rights'],
                'inheritance' => $rule['inheritance'],
            ];
        }

        return $rules;
    }

    private static function currentUserSid(): string
    {
        if (self::$currentUserSid !== null) {
            return self::$currentUserSid;
        }

        try {
            $process = new Process(
                ['whoami.exe', '/user', '/fo', 'csv', '/nh'],
                null,
                null,
                null,
                15,
            );
            $process->run();
        } catch (Throwable) {
            throw new RuntimeException('Identité Windows courante illisible.');
        }

        if (
            ! $process->isSuccessful()
            || preg_match('/"?(S-\d-\d+(?:-\d+)+)"?/', $process->getOutput(), $matches) !== 1
        ) {
            throw new RuntimeException('Identité Windows courante illisible.');
        }

        return self::$currentUserSid = $matches[1];
    }
}
