<?php

namespace App\Domains\Employees\Policies;

use App\Domains\Employees\Models\Employee;
use App\Models\User;
use App\Shared\Authorization\Contracts\AuthorizationService;

/**
 * Autorisations du dossier salarié.
 */
final class EmployeePolicy
{
    public const string ABILITY_VIEW = 'employees.view';

    public const string ABILITY_SELF_VIEW = 'employees.self.view';

    public const string ABILITY_CREATE = 'employees.create';

    public const string ABILITY_UPDATE = 'employees.update';

    public const string ABILITY_DEACTIVATE = 'employees.deactivate';

    public const string ABILITY_VIEW_BANK_DETAILS = 'employees.bank-details.view';

    public const string ABILITY_UPDATE_BANK_DETAILS = 'employees.bank-details.update';

    public function __construct(
        private readonly AuthorizationService $authorization,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->authorization->hasPermission($user, self::ABILITY_VIEW);
    }

    public function view(User $user, Employee $employee): bool
    {
        if ($this->authorization->hasPermission($user, self::ABILITY_VIEW)) {
            return true;
        }

        return $this->authorization->hasPermission($user, self::ABILITY_SELF_VIEW)
            && $this->ownsEmployee($user, $employee);
    }

    public function viewOwnProfile(User $user): bool
    {
        return $this->authorization->hasPermission($user, self::ABILITY_SELF_VIEW);
    }

    public function create(User $user): bool
    {
        return $this->authorization->hasPermission($user, self::ABILITY_CREATE);
    }

    public function update(User $user, Employee $employee): bool
    {
        return $this->authorization->hasPermission($user, self::ABILITY_UPDATE);
    }

    public function deactivate(User $user, Employee $employee): bool
    {
        return $this->authorization->hasPermission($user, self::ABILITY_DEACTIVATE);
    }

    public function viewBankDetails(User $user, Employee $employee): bool
    {
        return $this->authorization->hasPermission($user, self::ABILITY_VIEW_BANK_DETAILS);
    }

    public function updateBankDetails(User $user, Employee $employee): bool
    {
        return $this->authorization->hasPermission($user, self::ABILITY_UPDATE_BANK_DETAILS);
    }

    public function manageAccount(User $user, Employee $employee): bool
    {
        return $this->authorization->hasPermission($user, self::ABILITY_UPDATE);
    }

    public function delete(User $user, Employee $employee): bool
    {
        return false;
    }

    private function ownsEmployee(User $user, Employee $employee): bool
    {
        return $user->exists
            && $employee->user_id !== null
            && $employee->user_id === $user->getKey();
    }
}
