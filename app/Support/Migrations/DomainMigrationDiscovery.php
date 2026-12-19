<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\File;

class DomainMigrationDiscovery
{
    /**
     * @return list<string>
     */
    public function paths(string $domainsPath): array
    {
        if (! is_dir($domainsPath)) {
            return [];
        }

        $paths = [];

        foreach ($this->domainDirectories($domainsPath) as $domainPath) {
            if (! is_dir($domainPath)) {
                continue;
            }

            $migrationsPath = $domainPath.DIRECTORY_SEPARATOR.'Database'.DIRECTORY_SEPARATOR.'Migrations';

            if (! is_dir($migrationsPath)) {
                continue;
            }

            $realPath = realpath($migrationsPath);

            if ($realPath === false) {
                continue;
            }

            $normalizedPath = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $realPath);

            $paths[$normalizedPath] = true;
        }

        $paths = array_keys($paths);

        sort($paths, SORT_STRING);

        return $paths;
    }

    /**
     * @return list<string>
     */
    protected function domainDirectories(string $domainsPath): array
    {
        return array_values(File::directories($domainsPath));
    }
}
