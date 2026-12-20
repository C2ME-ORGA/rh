<?php

namespace Tests\Feature\Architecture;

use App\Shared\Authorization\Services\BootstrapTechnicalAdminService;
use Tests\Support\Architecture\PhpReferenceExtractor;
use Tests\TestCase;

/**
 * Contrôle statique des références au service de bootstrap.
 *
 * Limite : une invocation par chaîne dynamique ou réflexion n’est pas couverte
 * par l’extracteur de tokens.
 */
class BootstrapTechnicalAdminIsolationTest extends TestCase
{
    public function test_bootstrap_service_is_referenced_only_by_its_command_in_production(): void
    {
        $allowedPath = $this->normalizePath(
            realpath(base_path('app/Console/Commands/BootstrapTechnicalAdminCommand.php'))
                ?: base_path('app/Console/Commands/BootstrapTechnicalAdminCommand.php'),
        );

        $references = array_values(array_filter(
            (new PhpReferenceExtractor)->referencesInDirectory(
                app_path(),
                'App\\Shared\\Authorization\\Services',
            ),
            fn (array $entry): bool => $entry['reference'] === BootstrapTechnicalAdminService::class,
        ));

        $violations = [];
        $allowedReferenceFound = false;

        foreach ($references as $reference) {
            $path = $this->normalizePath($reference['file']);

            if ($path === $allowedPath) {
                $allowedReferenceFound = true;

                continue;
            }

            $relativePath = str_replace(
                '\\',
                '/',
                ltrim(substr($path, strlen($this->normalizePath(base_path()))), '/'),
            );

            $violations[] = "Référence interdite à BootstrapTechnicalAdminService dans {$relativePath}";
        }

        $this->assertSame([], $violations, implode(PHP_EOL, $violations));
        $this->assertTrue(
            $allowedReferenceFound,
            'La commande de bootstrap doit référencer BootstrapTechnicalAdminService.',
        );
    }

    private function normalizePath(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}
