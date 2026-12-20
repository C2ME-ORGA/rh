<?php

namespace App\Shared\Authorization\Models;

use App\Shared\Authorization\Data\PermissionDefinition;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property string $domain
 * @property bool $is_sensitive
 * @property-read Collection<int, Role> $roles
 */
#[Fillable(['code', 'name', 'description', 'domain', 'is_sensitive'])]
class Permission extends Model
{
    protected static function booted(): void
    {
        static::saving(function (self $permission): void {
            $code = $permission->getAttribute('code');
            $name = $permission->getAttribute('name');
            $domain = $permission->getAttribute('domain');
            $description = $permission->getAttribute('description');
            $isSensitive = $permission->getAttribute('is_sensitive');

            if (
                ! is_string($code)
                || ! is_string($name)
                || ! is_string($domain)
                || (! is_null($description) && ! is_string($description))
            ) {
                throw new InvalidArgumentException('Les métadonnées de permission doivent être des chaînes valides.');
            }

            new PermissionDefinition(
                code: $code,
                name: $name,
                domain: $domain,
                description: $description,
                isSensitive: (bool) $isSensitive,
            );
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_sensitive' => 'boolean',
        ];
    }

    /**
     * @return BelongsToMany<Role, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_permissions');
    }
}
