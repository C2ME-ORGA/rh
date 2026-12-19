<?php

namespace Tests\Support\Architecture;

use LogicException;

final class ArchitectureRules
{
    /**
     * @var array<string, list<string>>
     */
    public const DOMAIN_DEPENDENCIES = [
        'Employees' => [],
        'Contracts' => ['Employees', 'SocialRules'],
        'SocialRules' => [],
        'Planning' => ['Employees', 'Leave', 'Sites'],
        'Sites' => ['Employees'],
        'TimeTracking' => ['Employees', 'Sites', 'SocialRules'],
        'Leave' => ['Employees', 'Contracts', 'SocialRules'],
        'Travel' => ['Employees', 'Contracts', 'Sites', 'SocialRules', 'TimeTracking'],
        'PayrollPreparation' => ['Contracts', 'SocialRules', 'TimeTracking', 'Leave', 'Travel'],
        'Documents' => ['Employees'],
    ];

    /**
     * Cross-domain references are only allowed to these public namespaces.
     *
     * @var list<string>
     */
    public const PUBLIC_CROSS_DOMAIN_NAMESPACES = [
        'Contracts',
        'Data',
        'Events',
    ];

    /**
     * @return array<string, list<string>>
     */
    public static function allowedDependencies(): array
    {
        return self::DOMAIN_DEPENDENCIES;
    }

    /**
     * @return list<string>
     */
    public static function domains(): array
    {
        return array_keys(self::DOMAIN_DEPENDENCIES);
    }

    public static function isAllowed(string $from, string $to): bool
    {
        if ($from === $to) {
            return true;
        }

        return in_array($to, self::DOMAIN_DEPENDENCIES[$from] ?? [], true);
    }

    public static function assertAllowed(string $from, string $to): void
    {
        if (! self::isAllowed($from, $to)) {
            throw new LogicException("Dépendance interdite : {$from} -> {$to}");
        }
    }

    public static function isPublicNamespace(string $namespace): bool
    {
        $firstSegment = explode('\\', trim($namespace, '\\'))[0] ?? '';

        return in_array($firstSegment, self::PUBLIC_CROSS_DOMAIN_NAMESPACES, true);
    }
}
