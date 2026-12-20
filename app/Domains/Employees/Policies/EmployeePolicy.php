<?php

namespace App\Domains\Employees\Policies;

use App\Domains\Employees\Models\Employee;
use App\Models\User;

/**
 * Autorisations du dossier salarié.
 *
 * La séparation éventuelle entre consultation générale et consultation des
 * informations personnelles détaillées doit être définie avec RC-1 ; aucune
 * capacité Gate supplémentaire n'est inventée ici.
 */
final class EmployeePolicy
{
    public const string ABILITY_VIEW = 'employees.view';

    public const string ABILITY_CREATE = 'employees.create';

    public const string ABILITY_UPDATE = 'employees.update';

    public const string ABILITY_DEACTIVATE = 'employees.deactivate';

    public const string ABILITY_VIEW_BANK_DETAILS = 'employees.bank-details.view';

    public const string ABILITY_UPDATE_BANK_DETAILS = 'employees.bank-details.update';

    public function viewAny(User $user): bool
    {
        return $user->can(self::ABILITY_VIEW);
    }

    public function view(User $user, Employee $employee): bool
    {
        return $user->can(self::ABILITY_VIEW);
    }

    public function create(User $user): bool
    {
        return $user->can(self::ABILITY_CREATE);
    }

    public function update(User $user, Employee $employee): bool
    {
        return $user->can(self::ABILITY_UPDATE);
    }

    public function deactivate(User $user, Employee $employee): bool
    {
        return $user->can(self::ABILITY_DEACTIVATE);
    }

    public function viewBankDetails(User $user, Employee $employee): bool
    {
        return $user->can(self::ABILITY_VIEW_BANK_DETAILS);
    }

    public function updateBankDetails(User $user, Employee $employee): bool
    {
        return $user->can(self::ABILITY_UPDATE_BANK_DETAILS);
    }

    public function delete(User $user, Employee $employee): bool
    {
        return false;
    }
}
