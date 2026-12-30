<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Domains\Employees\Models\Employee;
use App\Shared\Authorization\Contracts\AuthorizationService;
use App\Shared\Authorization\Models\Role;
use App\Shared\Notifications\Models\EncryptedDatabaseNotification;
use App\Support\Filament\Auth\AuditLogin;
use App\Support\Filament\PanelAccess;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * @property int|null $role_id
 * @property-read Role|null $role
 * @property-read Employee|null $employee
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * @return HasOne<Employee, $this>
     */
    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class, 'user_id');
    }

    /**
     * @return MorphMany<EncryptedDatabaseNotification, $this>
     */
    public function notifications(): MorphMany
    {
        return $this->morphMany(EncryptedDatabaseNotification::class, 'notifiable')->latest();
    }

    public function canAccessPanel(Panel $panel): bool
    {
        $allowed = false;

        foreach (PanelAccess::allowedRoleCodes($panel->getId()) as $roleCode) {
            if (app(AuthorizationService::class)->hasRole($this, $roleCode)) {
                $allowed = true;

                break;
            }
        }

        if (app()->bound('request')) {
            request()->attributes->set(AuditLogin::PANEL_ACCESS_DENIED_ATTRIBUTE, ! $allowed);
        }

        return $allowed;
    }
}
