<?php

namespace App\Shared\Authorization\Services;

use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Role;
use Illuminate\Support\Facades\DB;
use LogicException;

final class RoleSynchronizer
{
    /**
     * @return array{created: list<string>, updated: list<string>, preserved: list<string>}
     */
    public function sync(): array
    {
        return DB::transaction(function (): array {
            $created = [];
            $updated = [];
            $preserved = [];

            foreach (SystemRole::cases() as $systemRole) {
                $role = Role::query()
                    ->where('code', $systemRole->value)
                    ->lockForUpdate()
                    ->first();

                if (! $role instanceof Role) {
                    Role::query()->create([
                        'code' => $systemRole->value,
                        'name' => $systemRole->label(),
                        'description' => $systemRole->description(),
                        'is_system' => true,
                    ]);

                    $created[] = $systemRole->value;

                    continue;
                }

                if (! $role->is_system || ! hash_equals($role->code, $systemRole->value)) {
                    throw new LogicException(
                        "Le code {$systemRole->value} est déjà utilisé par un profil non système.",
                    );
                }

                $metadata = [];

                if ($role->name !== $systemRole->label()) {
                    $metadata['name'] = $systemRole->label();
                }

                if ($role->description !== $systemRole->description()) {
                    $metadata['description'] = $systemRole->description();
                }

                if ($metadata !== []) {
                    $role->fill($metadata);
                    $role->save();

                    $updated[] = $systemRole->value;
                } else {
                    $preserved[] = $systemRole->value;
                }
            }

            return [
                'created' => $created,
                'updated' => $updated,
                'preserved' => $preserved,
            ];
        });
    }
}
