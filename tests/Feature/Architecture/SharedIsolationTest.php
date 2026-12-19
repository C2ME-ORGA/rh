<?php

namespace Tests\Feature\Architecture;

use Tests\Support\Architecture\PhpReferenceExtractor;
use Tests\TestCase;

class SharedIsolationTest extends TestCase
{
    public function test_real_shared_directory_does_not_reference_any_domain(): void
    {
        $references = (new PhpReferenceExtractor)->referencesInDirectory(
            app_path('Shared'),
            'App\\Domains',
        );

        $this->assertSame(
            [],
            $references,
            implode(PHP_EOL, array_map(
                fn (array $entry): string => "Shared référence un domaine : {$entry['reference']} dans {$entry['file']}",
                $references,
            )),
        );
    }

    public function test_shared_reference_detector_flags_violating_fixture(): void
    {
        $extractor = new PhpReferenceExtractor;
        $fixturePath = base_path('tests/Fixtures/Architecture/SharedFixture');

        $compliantReferences = $extractor->referencesInFile(
            $fixturePath.'/CompliantShared.php',
            'App\\Domains',
        );

        $violatingReferences = $extractor->referencesInFile(
            $fixturePath.'/ViolatingShared.php',
            'App\\Domains',
        );

        $this->assertSame([], $compliantReferences);
        $this->assertSame(['App\\Domains\\Employees\\Models\\Employee'], $violatingReferences);
    }
}
