<?php

namespace App\Domains\Employees\Providers;

use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Models\EmployeeBankDetails;
use App\Domains\Employees\Policies\EmployeeBankDetailsPolicy;
use App\Domains\Employees\Policies\EmployeePolicy;
use App\Shared\Authorization\Contracts\PermissionRegistrar;
use App\Shared\Authorization\Data\PermissionDefinition;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class EmployeesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(PermissionRegistrar $permissions): void
    {
        Gate::policy(Employee::class, EmployeePolicy::class);
        Gate::policy(EmployeeBankDetails::class, EmployeeBankDetailsPolicy::class);

        $permissions->register(
            new PermissionDefinition(
                code: EmployeePolicy::ABILITY_VIEW,
                name: 'Consulter les salariés',
                domain: 'employees',
                description: 'Accéder à la liste et aux dossiers des salariés.',
            ),
            new PermissionDefinition(
                code: EmployeePolicy::ABILITY_SELF_VIEW,
                name: 'Consulter son dossier salarié',
                domain: 'employees',
                description: 'Consulter son propre dossier salarié.',
            ),
            new PermissionDefinition(
                code: EmployeePolicy::ABILITY_CREATE,
                name: 'Créer un salarié',
                domain: 'employees',
                description: 'Créer un dossier salarié.',
            ),
            new PermissionDefinition(
                code: EmployeePolicy::ABILITY_UPDATE,
                name: 'Modifier un salarié',
                domain: 'employees',
                description: 'Modifier les informations administratives d’un salarié.',
            ),
            new PermissionDefinition(
                code: EmployeePolicy::ABILITY_DEACTIVATE,
                name: 'Désactiver un salarié',
                domain: 'employees',
                description: 'Désactiver le dossier d’un salarié sans le supprimer.',
            ),
            new PermissionDefinition(
                code: EmployeePolicy::ABILITY_VIEW_BANK_DETAILS,
                name: 'Consulter les coordonnées bancaires',
                domain: 'employees',
                description: 'Consulter l’IBAN et le BIC d’un salarié.',
                isSensitive: true,
            ),
            new PermissionDefinition(
                code: EmployeePolicy::ABILITY_UPDATE_BANK_DETAILS,
                name: 'Modifier les coordonnées bancaires',
                domain: 'employees',
                description: 'Mettre à jour l’IBAN et le BIC d’un salarié.',
                isSensitive: true,
            ),
        );
    }
}
