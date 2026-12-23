<?php

namespace Tests\Feature\Architecture;

use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Tests\Support\Architecture\PhpReferenceExtractor;
use Tests\TestCase;

class AuditIsolationTest extends TestCase
{
    public function test_no_domain_references_spatie_activitylog(): void
    {
        $references = (new PhpReferenceExtractor)->referencesInDirectory(
            app_path('Domains'),
            'Spatie\\Activitylog',
        );

        $this->assertSame(
            [],
            $references,
            implode(PHP_EOL, array_map(
                fn (array $entry): string => "Domaine lié à Spatie Activitylog : {$entry['reference']} dans {$entry['file']}",
                $references,
            )),
        );
    }

    public function test_domains_only_reference_public_audit_namespaces(): void
    {
        $extractor = new PhpReferenceExtractor;

        $internalNamespaces = [
            'App\\Shared\\Audit\\Models',
            'App\\Shared\\Audit\\Services',
            'App\\Shared\\Audit\\Actions',
            'App\\Shared\\Audit\\Database',
            'App\\Shared\\Audit\\Support',
            'App\\Shared\\Audit\\Http',
            'App\\Shared\\Audit\\Providers',
            'App\\Shared\\Audit\\Exceptions',
        ];

        foreach ($internalNamespaces as $namespace) {
            $references = $extractor->referencesInDirectory(app_path('Domains'), $namespace);

            $this->assertSame(
                [],
                $references,
                "Les domaines métier ne doivent pas référencer le namespace interne {$namespace}.",
            );
        }
    }

    public function test_no_application_code_outside_audit_references_spatie_or_audit_internals(): void
    {
        $auditPath = str_replace('\\', '/', app_path('Shared/Audit'));
        $extractor = new PhpReferenceExtractor;
        $violations = [];

        $files = Finder::create()
            ->files()
            ->in(app_path())
            ->name('*.php');

        foreach ($files as $file) {
            $path = str_replace('\\', '/', $file->getRealPath() ?: $file->getPathname());

            if (str_starts_with($path, $auditPath.'/')) {
                continue;
            }

            foreach ([
                'Spatie\\Activitylog',
                'App\\Shared\\Audit\\Models',
                'App\\Shared\\Audit\\Services',
                'App\\Shared\\Audit\\Actions',
                'App\\Shared\\Audit\\Database',
            ] as $prefix) {
                foreach ($extractor->referencesInFile($path, $prefix) as $reference) {
                    $violations[] = "{$reference} dans {$path}";
                }
            }

            $contents = file_get_contents($path);

            if ($contents !== false && str_contains($contents, 'activity_log')) {
                $violations[] = "table activity_log référencée directement dans {$path}";
            }
        }

        $this->assertSame([], $violations, implode(PHP_EOL, $violations));
    }

    public function test_audit_public_contract_and_data_have_no_spatie_or_eloquent_dependency(): void
    {
        $extractor = new PhpReferenceExtractor;

        foreach (['Contracts', 'Data', 'Enums', 'Exceptions'] as $directory) {
            $path = app_path('Shared/Audit/'.$directory);

            $this->assertSame(
                [],
                $extractor->referencesInDirectory($path, 'Spatie\\Activitylog'),
                "Le répertoire {$directory} ne doit pas dépendre de Spatie Activitylog.",
            );
            $this->assertSame(
                [],
                $extractor->referencesInDirectory($path, 'Illuminate\\Database\\Eloquent'),
                "Le répertoire {$directory} ne doit pas dépendre d'Eloquent.",
            );
        }
    }

    public function test_audit_logger_contract_exposes_the_stable_public_signature(): void
    {
        $reflection = new ReflectionClass(AuditLogger::class);
        $method = $reflection->getMethod('record');

        $this->assertTrue($reflection->isInterface());
        $this->assertCount(1, $method->getParameters());

        $parameter = $method->getParameters()[0];

        $this->assertSame('event', $parameter->getName());
        $this->assertSame(AuditEventData::class, (string) $parameter->getType());
        $this->assertSame('void', (string) $method->getReturnType());
        $this->assertStringNotContainsString('Spatie', (string) $parameter->getType());
    }

    public function test_audit_event_data_is_final_readonly(): void
    {
        $reflection = new ReflectionClass(AuditEventData::class);

        $this->assertTrue($reflection->isFinal());
        $this->assertTrue($reflection->isReadOnly());

        foreach ($reflection->getProperties() as $property) {
            $this->assertTrue($property->isReadOnly());
        }
    }

    public function test_no_model_uses_spatie_logs_activity_trait_for_automatic_logging(): void
    {
        $references = (new PhpReferenceExtractor)->referencesInDirectory(
            app_path(),
            'Spatie\\Activitylog\\Models\\Concerns\\LogsActivity',
        );

        $this->assertSame([], $references);
    }
}
