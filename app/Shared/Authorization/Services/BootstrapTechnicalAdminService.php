<?php

namespace App\Shared\Authorization\Services;

use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Exceptions\TargetUserNotFoundException;
use App\Shared\Authorization\Exceptions\TechnicalAdminAlreadyExistsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BootstrapTechnicalAdminService
{
    private const int TRANSACTION_ATTEMPTS = 5;

    public function __construct(
        private readonly SystemRoleLock $roles,
    ) {}

    public function bootstrap(string $email): User
    {
        $normalizedEmail = Str::lower(trim($email));

        if ($normalizedEmail === '') {
            throw new TargetUserNotFoundException;
        }

        return DB::transaction(function () use ($normalizedEmail): User {
            $technicalAdminRole = $this->roles->lock(SystemRole::TechnicalAdmin);

            $candidates = User::query()
                ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($candidates->count() !== 1) {
                throw new TargetUserNotFoundException;
            }

            $target = $candidates->first();

            if (! $target instanceof User) {
                throw new TargetUserNotFoundException;
            }

            $technicalAdminExists = User::query()
                ->where('role_id', $technicalAdminRole->getKey())
                ->exists();

            if ($technicalAdminExists) {
                throw new TechnicalAdminAlreadyExistsException;
            }

            $target->role_id = (int) $technicalAdminRole->getKey();
            $target->save();

            return $target->refresh();
        }, attempts: self::TRANSACTION_ATTEMPTS);
    }
}
