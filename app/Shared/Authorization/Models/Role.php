<?php

namespace App\Shared\Authorization\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use LogicException;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property bool $is_system
 * @property-read Collection<int, Permission> $permissions
 * @property-read Collection<int, User> $users
 */
#[Fillable(['code', 'name', 'description', 'is_system'])]
class Role extends Model
{
    protected static function booted(): void
    {
        static::updating(function (self $role): void {
            if ($role->isDirty('is_system')) {
                throw new LogicException('Le statut système d’un profil est immuable.');
            }

            if ((bool) $role->getOriginal('is_system') && $role->isDirty('code')) {
                throw new LogicException('Le code d’un profil système est immuable.');
            }
        });

        static::deleting(function (self $role): void {
            if ((bool) $role->getOriginal('is_system') || (bool) $role->is_system) {
                throw new LogicException('Un profil système ne peut pas être supprimé.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
        ];
    }

    /**
     * @return BelongsToMany<Permission, $this>
     */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permissions');
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
