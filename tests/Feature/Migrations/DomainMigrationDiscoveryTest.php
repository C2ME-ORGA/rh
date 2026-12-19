<?php

namespace Tests\Feature\Migrations;

use App\Support\Migrations\DomainMigrationDiscovery;
use Tests\TestCase;

class DomainMigrationDiscoveryTest extends TestCase
{
    private function fixtureDomainsPath(string $path = ''): string
    {
        return base_path('tests/Fixtures/MigrationDomains'.($path === '' ? '' : DIRECTORY_SEPARATOR.$path));
    }

    private function normalizedPath(string $path): string
    {
        $realPath = realpath($path);

        $this->assertNotFalse($realPath, "Fixture path does not exist: {$path}");

        return str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $realPath);
    }

    public function test_it_discovers_the_migrations_directory_of_a_single_domain(): void
    {
        $paths = app(DomainMigrationDiscovery::class)->paths($this->fixtureDomainsPath('Single'));

        $this->assertSame(
            [$this->normalizedPath($this->fixtureDomainsPath('Single/OnlyDomain/Database/Migrations'))],
            $paths,
        );
    }

    public function test_it_discovers_migrations_from_multiple_domains(): void
    {
        $paths = app(DomainMigrationDiscovery::class)->paths($this->fixtureDomainsPath('Multiple'));

        $this->assertCount(2, $paths);
        $this->assertContains($this->normalizedPath($this->fixtureDomainsPath('Multiple/DomainA/Database/Migrations')), $paths);
        $this->assertContains($this->normalizedPath($this->fixtureDomainsPath('Multiple/DomainB/Database/Migrations')), $paths);
    }

    public function test_it_ignores_domains_without_a_migrations_directory(): void
    {
        $paths = app(DomainMigrationDiscovery::class)->paths($this->fixtureDomainsPath('Multiple'));

        $this->assertDirectoryExists($this->fixtureDomainsPath('Multiple/NoMigrations'));

        foreach ($paths as $path) {
            $this->assertStringNotContainsString('NoMigrations', $path);
        }
    }

    public function test_it_returns_no_paths_when_the_domains_directory_does_not_exist(): void
    {
        $paths = app(DomainMigrationDiscovery::class)->paths($this->fixtureDomainsPath('DoesNotExist'));

        $this->assertSame([], $paths);
    }

    public function test_it_deduplicates_domain_paths(): void
    {
        $domainsRoot = $this->fixtureDomainsPath('Multiple');
        $domainA = $domainsRoot.DIRECTORY_SEPARATOR.'DomainA';
        $domainB = $domainsRoot.DIRECTORY_SEPARATOR.'DomainB';

        $discovery = new class($domainA, $domainB) extends DomainMigrationDiscovery
        {
            public function __construct(
                private string $domainA,
                private string $domainB,
            ) {}

            protected function domainDirectories(string $domainsPath): array
            {
                return [
                    $this->domainA,
                    $this->domainB,
                    $this->domainA,
                    $this->domainB.DIRECTORY_SEPARATOR,
                ];
            }
        };

        $paths = $discovery->paths($domainsRoot);

        $this->assertSame(array_values(array_unique($paths)), array_values($paths));
        $this->assertCount(2, $paths);
    }

    public function test_it_normalizes_paths_with_realpath(): void
    {
        $unnormalizedDomainsPath = str_replace(DIRECTORY_SEPARATOR, '/', $this->fixtureDomainsPath('Multiple'))
            .'//./DomainA/../';

        $paths = app(DomainMigrationDiscovery::class)->paths($unnormalizedDomainsPath);

        $this->assertSame(
            [
                $this->normalizedPath($this->fixtureDomainsPath('Multiple/DomainA/Database/Migrations')),
                $this->normalizedPath($this->fixtureDomainsPath('Multiple/DomainB/Database/Migrations')),
            ],
            $paths,
        );

        foreach ($paths as $path) {
            $this->assertSame(realpath($path), str_replace('/', DIRECTORY_SEPARATOR, $path));
        }
    }

    public function test_it_returns_paths_in_a_deterministic_sorted_order(): void
    {
        $domainsRoot = $this->fixtureDomainsPath('Multiple');
        $domainA = $domainsRoot.DIRECTORY_SEPARATOR.'DomainA';
        $domainB = $domainsRoot.DIRECTORY_SEPARATOR.'DomainB';

        $discovery = new class($domainA, $domainB) extends DomainMigrationDiscovery
        {
            public function __construct(
                private string $domainA,
                private string $domainB,
            ) {}

            protected function domainDirectories(string $domainsPath): array
            {
                return [$this->domainB, $this->domainA];
            }
        };

        $paths = $discovery->paths($domainsRoot);
        $sortedPaths = $paths;
        sort($sortedPaths, SORT_STRING);

        $this->assertSame($sortedPaths, $paths);
        $this->assertSame(
            [
                $this->normalizedPath($domainA.DIRECTORY_SEPARATOR.'Database'.DIRECTORY_SEPARATOR.'Migrations'),
                $this->normalizedPath($domainB.DIRECTORY_SEPARATOR.'Database'.DIRECTORY_SEPARATOR.'Migrations'),
            ],
            $paths,
        );
        $this->assertSame($paths, $discovery->paths($domainsRoot));
    }

    public function test_it_has_no_dependency_on_a_hardcoded_domain_list(): void
    {
        $paths = app(DomainMigrationDiscovery::class)->paths($this->fixtureDomainsPath('Single'));

        $this->assertNotContains('OnlyDomain', [
            'Employees',
            'Contracts',
            'SocialRules',
            'Planning',
            'Sites',
            'TimeTracking',
            'Leave',
            'Travel',
            'PayrollPreparation',
            'Documents',
        ]);
        $this->assertStringContainsString(
            'OnlyDomain',
            $paths[0],
        );
    }
}
