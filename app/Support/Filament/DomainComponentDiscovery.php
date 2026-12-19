<?php

namespace App\Support\Filament;

use Filament\Panel;
use Illuminate\Support\Facades\File;

class DomainComponentDiscovery
{
    /**
     * @var array<string, array{method: string, getter: string}>
     */
    private const COMPONENTS = [
        'Resources' => [
            'method' => 'discoverResources',
            'getter' => 'getResourceDirectories',
        ],
        'Pages' => [
            'method' => 'discoverPages',
            'getter' => 'getPageDirectories',
        ],
        'Widgets' => [
            'method' => 'discoverWidgets',
            'getter' => 'getWidgetDirectories',
        ],
    ];

    public function discover(
        Panel $panel,
        ?string $domainsPath = null,
        string $namespacePrefix = 'App\\Domains',
    ): Panel {
        $domainsPath = $domainsPath ?? app_path('Domains');

        if (! is_dir($domainsPath)) {
            return $panel;
        }

        $namespacePrefix = trim($namespacePrefix, '\\');

        $seenDomainPaths = [];

        foreach (File::directories($domainsPath) as $domainPath) {
            $normalizedDomainPath = $this->normalizePath($domainPath);

            if (isset($seenDomainPaths[$normalizedDomainPath])) {
                continue;
            }

            $seenDomainPaths[$normalizedDomainPath] = true;

            $domain = basename($domainPath);

            foreach (self::COMPONENTS as $componentDirectory => $discovery) {
                $directory = $domainPath.DIRECTORY_SEPARATOR.'Filament'.DIRECTORY_SEPARATOR.$componentDirectory;

                if (! is_dir($directory)) {
                    continue;
                }

                $normalizedDirectory = $this->normalizePath($directory);
                $existingDirectories = array_map(
                    fn (string $existingDirectory): string => $this->normalizePath($existingDirectory),
                    $panel->{$discovery['getter']}(),
                );

                if (in_array($normalizedDirectory, $existingDirectories, true)) {
                    continue;
                }

                $panel->{$discovery['method']}(
                    in: $directory,
                    for: $namespacePrefix.'\\'.$domain.'\\Filament\\'.$componentDirectory,
                );
            }
        }

        return $panel;
    }

    private function normalizePath(string $path): string
    {
        $realPath = realpath($path);

        return str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $realPath ?: rtrim($path, '/\\'));
    }
}
