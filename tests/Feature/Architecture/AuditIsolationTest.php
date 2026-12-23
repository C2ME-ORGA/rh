<?php

namespace Tests\Feature\Architecture;

use App\Shared\Audit\Data\AuditEventData;
use ReflectionClass;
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

    public function test_audit_public_contract_and_data_have_no_spatie_or_eloquent_dependency(): void
    {
        $extractor = new PhpReferenceExtractor;

        foreach (['Contracts', 'Data', 'Enums'] as $directory) {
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
