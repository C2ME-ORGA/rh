<?php

namespace Tests\Support\Architecture;

use Illuminate\Support\Facades\File;

final class DomainDependencyAnalyzer
{
    public function __construct(
        private readonly PhpReferenceExtractor $extractor = new PhpReferenceExtractor,
    ) {}

    /**
     * @return array{
     *     edges: array<string, list<string>>,
     *     references: list<array{from: string, target: string, suffix: string, reference: string, file: string}>
     * }
     */
    public function analyze(string $domainsPath, string $rootNamespace = 'App\\Domains'): array
    {
        $rootNamespace = trim($rootNamespace, '\\');
        $prefix = $rootNamespace.'\\';
        $edges = [];
        $references = [];

        foreach ($this->domainDirectories($domainsPath) as $domainPath) {
            $from = basename($domainPath);
            $edges[$from] ??= [];

            foreach ($this->extractor->referencesInDirectory($domainPath, $rootNamespace) as $entry) {
                $relative = substr($entry['reference'], strlen($prefix));
                $parts = explode('\\', $relative);
                $target = $parts[0] ?? '';

                if ($target === '' || $target === $from) {
                    continue;
                }

                $suffix = implode('\\', array_slice($parts, 1));

                $edges[$from][$target] = true;
                $references[] = [
                    'from' => $from,
                    'target' => $target,
                    'suffix' => $suffix,
                    'reference' => $entry['reference'],
                    'file' => $entry['file'],
                ];
            }
        }

        $normalizedEdges = [];
        $normalizedReferences = $references;

        ksort($edges, SORT_STRING);

        foreach ($edges as $domain => $targets) {
            $targets = array_keys($targets);
            sort($targets, SORT_STRING);
            $normalizedEdges[$domain] = $targets;
        }

        usort(
            $normalizedReferences,
            fn (array $a, array $b): int => [$a['from'], $a['target'], $a['reference'], $a['file']]
                <=> [$b['from'], $b['target'], $b['reference'], $b['file']],
        );

        return [
            'edges' => $normalizedEdges,
            'references' => $normalizedReferences,
        ];
    }

    /**
     * @param  array<string, list<string>>  $edges
     * @param  array<string, list<string>>  $allowedDependencies
     * @return list<string>
     */
    public function forbiddenEdges(array $edges, array $allowedDependencies): array
    {
        $violations = [];

        ksort($edges, SORT_STRING);

        foreach ($edges as $from => $targets) {
            sort($targets, SORT_STRING);

            foreach ($targets as $to) {
                if (! array_key_exists($from, $allowedDependencies)) {
                    $violations[] = "Domaine absent de la cartographie : {$from}";

                    continue;
                }

                if (! in_array($to, $allowedDependencies[$from], true)) {
                    $violations[] = "Dépendance interdite : {$from} -> {$to}";
                }
            }
        }

        return array_values(array_unique($violations));
    }

    /**
     * @param  list<array{from: string, target: string, suffix: string, reference: string, file: string}>  $references
     * @return list<array{from: string, target: string, suffix: string, reference: string, file: string}>
     */
    public function crossDomainModelReferences(array $references): array
    {
        return array_values(array_filter(
            $references,
            fn (array $reference): bool => $reference['suffix'] === 'Models'
                || str_starts_with($reference['suffix'], 'Models\\'),
        ));
    }

    /**
     * @param  list<array{from: string, target: string, suffix: string, reference: string, file: string}>  $references
     * @return list<array{from: string, target: string, suffix: string, reference: string, file: string}>
     */
    public function nonPublicNamespaceReferences(array $references): array
    {
        return array_values(array_filter(
            $references,
            fn (array $reference): bool => ! ArchitectureRules::isPublicNamespace($reference['suffix']),
        ));
    }

    /**
     * @return list<string>
     */
    private function domainDirectories(string $domainsPath): array
    {
        if (! is_dir($domainsPath)) {
            return [];
        }

        $directories = File::directories($domainsPath);
        sort($directories, SORT_STRING);

        return $directories;
    }
}
