<?php

namespace App\Shared\Authorization\Services;

use App\Shared\Authorization\Contracts\PermissionRegistrar;
use App\Shared\Authorization\Data\PermissionDefinition;
use LogicException;

final class PermissionRegistry implements PermissionRegistrar
{
    /**
     * @var array<string, PermissionDefinition>
     */
    private array $definitions = [];

    public function register(PermissionDefinition ...$definitions): void
    {
        $pending = [];

        foreach ($definitions as $definition) {
            if (isset($this->definitions[$definition->code]) || isset($pending[$definition->code])) {
                throw new LogicException("La permission {$definition->code} est déjà déclarée.");
            }

            $pending[$definition->code] = $definition;
        }

        $this->definitions = [...$this->definitions, ...$pending];
    }

    public function find(string $code): ?PermissionDefinition
    {
        return $this->definitions[$code] ?? null;
    }

    /**
     * @return list<PermissionDefinition>
     */
    public function all(): array
    {
        return array_values($this->definitions);
    }
}
