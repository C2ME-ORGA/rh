<?php

namespace Tests\Feature\Architecture;

use Illuminate\Support\Facades\File;
use Tests\Support\Architecture\ArchitectureRules;
use Tests\Support\Architecture\DependencyGraph;
use Tests\Support\Architecture\DomainDependencyAnalyzer;
use Tests\TestCase;

class DomainDependenciesTest extends TestCase
{
    private function realDomainAnalysis(): array
    {
        return (new DomainDependencyAnalyzer)->analyze(app_path('Domains'));
    }

    public function test_validated_dependency_map_covers_the_ten_domains_and_is_acyclic(): void
    {
        $expectedDomains = [
            'Contracts',
            'Documents',
            'Employees',
            'Leave',
            'PayrollPreparation',
            'Planning',
            'Sites',
            'SocialRules',
            'TimeTracking',
            'Travel',
        ];

        $actualDomains = array_map(
            fn (string $directory): string => basename($directory),
            File::directories(app_path('Domains')),
        );

        sort($actualDomains, SORT_STRING);

        $ruleDomains = ArchitectureRules::domains();
        sort($ruleDomains, SORT_STRING);

        $this->assertSame($expectedDomains, $actualDomains);
        $this->assertSame($expectedDomains, $ruleDomains);
        $this->assertSame([], DependencyGraph::findCycles(ArchitectureRules::allowedDependencies()));
    }

    public function test_real_domains_respect_the_validated_dependency_map(): void
    {
        $analysis = $this->realDomainAnalysis();
        $violations = (new DomainDependencyAnalyzer)->forbiddenEdges(
            $analysis['edges'],
            ArchitectureRules::allowedDependencies(),
        );

        $this->assertSame([], $violations, implode(PHP_EOL, $violations));
    }

    public function test_real_domains_have_no_circular_dependencies(): void
    {
        $analysis = $this->realDomainAnalysis();
        $cycles = DependencyGraph::findCycles($analysis['edges']);

        $this->assertSame(
            [],
            $cycles,
            implode(PHP_EOL, array_map(DependencyGraph::describeCycle(...), $cycles)),
        );
    }

    public function test_real_domains_only_reference_public_namespaces_of_other_domains(): void
    {
        $analyzer = new DomainDependencyAnalyzer;
        $analysis = $this->realDomainAnalysis();
        $violations = $analyzer->nonPublicNamespaceReferences($analysis['references']);

        $this->assertSame(
            [],
            $violations,
            implode(PHP_EOL, array_map(
                fn (array $violation): string => "{$violation['from']} référence {$violation['reference']} dans {$violation['file']}",
                $violations,
            )),
        );
    }

    public function test_no_domain_references_another_domain_eloquent_model(): void
    {
        $analyzer = new DomainDependencyAnalyzer;
        $analysis = $this->realDomainAnalysis();
        $violations = $analyzer->crossDomainModelReferences($analysis['references']);

        $this->assertSame(
            [],
            $violations,
            implode(PHP_EOL, array_map(
                fn (array $violation): string => "Accès interdit à un modèle externe : {$violation['reference']} dans {$violation['file']}",
                $violations,
            )),
        );
    }

    public function test_analyzer_detects_cross_domain_model_reference_and_allows_public_contract(): void
    {
        $analyzer = new DomainDependencyAnalyzer;
        $fixtureRoot = base_path('tests/Fixtures/Architecture/FixtureDomains');
        $analysis = $analyzer->analyze(
            $fixtureRoot,
            'Tests\\Fixtures\\Architecture\\FixtureDomains',
        );

        $this->assertSame(['Alpha' => ['Beta'], 'Beta' => []], $analysis['edges']);

        $modelReferences = $analyzer->crossDomainModelReferences($analysis['references']);
        $publicReferences = array_values(array_filter(
            $analysis['references'],
            fn (array $reference): bool => $reference['reference'] === 'Tests\\Fixtures\\Architecture\\FixtureDomains\\Beta\\Contracts\\BetaQuery',
        ));

        $this->assertCount(1, $modelReferences);
        $this->assertSame('Tests\\Fixtures\\Architecture\\FixtureDomains\\Beta\\Models\\BetaModel', $modelReferences[0]['reference']);
        $this->assertStringEndsWith('UsesBetaModel.php', $modelReferences[0]['file']);

        $this->assertNotEmpty($publicReferences);
        $this->assertSame('Contracts\\BetaQuery', $publicReferences[0]['suffix']);
        $this->assertTrue(ArchitectureRules::isPublicNamespace($publicReferences[0]['suffix']));
        $this->assertSame([], $analyzer->nonPublicNamespaceReferences($publicReferences));

        $internalReferences = $analyzer->nonPublicNamespaceReferences($analysis['references']);

        $this->assertCount(1, $internalReferences);
        $this->assertSame('Models\\BetaModel', $internalReferences[0]['suffix']);
    }

    public function test_forbidden_edges_are_reported_with_actionable_messages(): void
    {
        $analyzer = new DomainDependencyAnalyzer;

        $violations = $analyzer->forbiddenEdges(
            [
                'Planning' => ['Employees', 'Travel'],
                'PayrollPreparation' => ['TimeTracking'],
                'UnknownDomain' => ['Employees'],
            ],
            ArchitectureRules::allowedDependencies(),
        );

        $this->assertSame([
            'Dépendance interdite : Planning -> Travel',
            'Domaine absent de la cartographie : UnknownDomain',
        ], $violations);
    }
}
