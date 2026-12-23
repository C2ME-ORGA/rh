<?php

namespace App\Shared\Authorization\Services;

use App\Shared\Authorization\Models\Permission;
use Illuminate\Support\Facades\DB;
use LogicException;

final class PermissionSynchronizer
{
    public function __construct(
        private readonly PermissionRegistry $registry,
    ) {}

    /**
     * @return array{
     *     created: list<string>,
     *     updated: list<string>,
     *     unchanged: list<string>,
     *     undeclared: list<string>
     * }
     */
    public function sync(): array
    {
        return DB::transaction(function (): array {
            $created = [];
            $updated = [];
            $unchanged = [];
            $declaredCodes = [];

            foreach ($this->registry->all() as $definition) {
                $declaredCodes[$definition->code] = true;

                $permission = Permission::query()
                    ->where('code', $definition->code)
                    ->lockForUpdate()
                    ->first();

                if (! $permission instanceof Permission) {
                    Permission::query()->create([
                        'code' => $definition->code,
                        'name' => $definition->name,
                        'description' => $definition->description,
                        'domain' => $definition->domain,
                        'is_sensitive' => $definition->isSensitive,
                    ]);

                    $created[] = $definition->code;

                    continue;
                }

                if (! hash_equals($permission->code, $definition->code)) {
                    throw new LogicException(
                        "Incohérence de code pour la permission déclarée {$definition->code}.",
                    );
                }

                if (! hash_equals($permission->domain, $definition->domain)) {
                    throw new LogicException(
                        "Incohérence de domaine pour la permission {$definition->code} : ".
                        "déclaré {$definition->domain}, stocké {$permission->domain}.",
                    );
                }

                if ($permission->is_sensitive !== $definition->isSensitive) {
                    throw new LogicException(
                        "Incohérence de sensibilité pour la permission {$definition->code}.",
                    );
                }

                $metadata = [];

                if ($permission->name !== $definition->name) {
                    $metadata['name'] = $definition->name;
                }

                if ($permission->description !== $definition->description) {
                    $metadata['description'] = $definition->description;
                }

                if ($metadata !== []) {
                    $permission->fill($metadata);
                    $permission->save();

                    $updated[] = $definition->code;
                } else {
                    $unchanged[] = $definition->code;
                }
            }

            $undeclared = [];

            foreach (Permission::query()->orderBy('code')->pluck('code') as $databaseCode) {
                if (is_string($databaseCode) && ! isset($declaredCodes[$databaseCode])) {
                    $undeclared[] = $databaseCode;
                }
            }

            return [
                'created' => $created,
                'updated' => $updated,
                'unchanged' => $unchanged,
                'undeclared' => $undeclared,
            ];
        });
    }
}
