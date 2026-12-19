<?php

namespace Tests\Support\Architecture;

final class DependencyGraph
{
    /**
     * Return all simple cycles in a deterministic canonical format.
     * Each cycle includes the repeated start node at the end (e.g. ['A', 'B', 'A']).
     *
     * @param  array<string, list<string>>  $graph
     * @return list<list<string>>
     */
    public static function findCycles(array $graph): array
    {
        $adjacency = [];

        foreach ($graph as $node => $neighbors) {
            $node = (string) $node;
            $adjacency[$node] ??= [];

            foreach ($neighbors as $neighbor) {
                $neighbor = (string) $neighbor;
                $adjacency[$node][] = $neighbor;
                $adjacency[$neighbor] ??= [];
            }
        }

        ksort($adjacency, SORT_STRING);

        foreach ($adjacency as $node => $neighbors) {
            $neighbors = array_values(array_unique($neighbors));
            sort($neighbors, SORT_STRING);
            $adjacency[$node] = $neighbors;
        }

        $found = [];

        foreach (array_keys($adjacency) as $start) {
            $path = [$start];
            $visited = [$start => true];

            self::search($start, $start, $adjacency, $path, $visited, $found);
        }

        $cycles = [];

        foreach ($found as $cycle) {
            $canonical = self::canonicalize($cycle);
            $fullCycle = [...$canonical, $canonical[0]];
            $cycles[self::describeCycle($fullCycle)] = $fullCycle;
        }

        ksort($cycles, SORT_STRING);

        return array_values($cycles);
    }

    /**
     * @param  array<string, list<string>>  $adjacency
     * @param  list<string>  $path
     * @param  array<string, bool>  $visited
     * @param  list<list<string>>  $found
     */
    private static function search(
        string $start,
        string $current,
        array $adjacency,
        array &$path,
        array &$visited,
        array &$found,
    ): void {
        foreach ($adjacency[$current] as $neighbor) {
            if ($neighbor === $start) {
                $found[] = $path;

                continue;
            }

            if (isset($visited[$neighbor])) {
                continue;
            }

            $visited[$neighbor] = true;
            $path[] = $neighbor;

            self::search($start, $neighbor, $adjacency, $path, $visited, $found);

            array_pop($path);
            unset($visited[$neighbor]);
        }
    }

    /**
     * @param  list<string>  $cycle
     * @return list<string>
     */
    private static function canonicalize(array $cycle): array
    {
        $minimum = min($cycle);
        $startIndex = array_search($minimum, $cycle, true);

        if ($startIndex === false) {
            return $cycle;
        }

        return [
            ...array_slice($cycle, $startIndex),
            ...array_slice($cycle, 0, $startIndex),
        ];
    }

    /**
     * @param  list<string>  $cycle
     */
    public static function describeCycle(array $cycle): string
    {
        return 'Cycle de dépendances détecté : '.implode(' -> ', $cycle);
    }
}
