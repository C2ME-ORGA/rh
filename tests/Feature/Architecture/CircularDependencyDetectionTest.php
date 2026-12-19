<?php

namespace Tests\Feature\Architecture;

use Tests\Support\Architecture\ArchitectureRules;
use Tests\Support\Architecture\DependencyGraph;
use Tests\Support\Architecture\DomainDependencyAnalyzer;
use Tests\TestCase;

class CircularDependencyDetectionTest extends TestCase
{
    public function test_graph_without_cycle_returns_no_cycles(): void
    {
        $cycles = DependencyGraph::findCycles([
            'Employees' => [],
            'Contracts' => ['Employees', 'SocialRules'],
            'SocialRules' => [],
        ]);

        $this->assertSame([], $cycles);
    }

    public function test_direct_cycle_is_detected_with_deterministic_message(): void
    {
        $cycles = DependencyGraph::findCycles([
            'A' => ['B'],
            'B' => ['A'],
        ]);

        $this->assertSame([['A', 'B', 'A']], $cycles);
        $this->assertSame(
            'Cycle de dépendances détecté : A -> B -> A',
            DependencyGraph::describeCycle($cycles[0]),
        );
    }

    public function test_indirect_cycle_is_detected(): void
    {
        $cycles = DependencyGraph::findCycles([
            'A' => ['B'],
            'B' => ['C'],
            'C' => ['A'],
        ]);

        $this->assertSame([['A', 'B', 'C', 'A']], $cycles);
        $this->assertSame(
            'Cycle de dépendances détecté : A -> B -> C -> A',
            DependencyGraph::describeCycle($cycles[0]),
        );
    }

    public function test_several_independent_domains_without_cycle_are_supported(): void
    {
        $cycles = DependencyGraph::findCycles([
            'Documents' => ['Employees'],
            'Employees' => [],
            'Planning' => ['Sites'],
            'Sites' => ['Employees'],
            'Travel' => ['Sites', 'TimeTracking'],
            'TimeTracking' => ['Sites'],
        ]);

        $this->assertSame([], $cycles);
    }

    public function test_multiple_cycles_are_sorted_deterministically(): void
    {
        $cycles = DependencyGraph::findCycles([
            'C' => ['D'],
            'D' => ['C'],
            'A' => ['B'],
            'B' => ['A'],
        ]);

        $this->assertSame([
            ['A', 'B', 'A'],
            ['C', 'D', 'C'],
        ], $cycles);
    }

    public function test_forbidden_dependency_is_rejected_by_rule_and_analyzer(): void
    {
        $this->assertTrue(ArchitectureRules::isAllowed('PayrollPreparation', 'TimeTracking'));
        $this->assertFalse(ArchitectureRules::isAllowed('TimeTracking', 'PayrollPreparation'));

        $violations = (new DomainDependencyAnalyzer)->forbiddenEdges(
            ['TimeTracking' => ['PayrollPreparation']],
            ArchitectureRules::allowedDependencies(),
        );

        $this->assertSame(['Dépendance interdite : TimeTracking -> PayrollPreparation'], $violations);
    }
}
