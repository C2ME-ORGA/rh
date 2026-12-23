<?php

namespace App\Domains\Employees\Services;

use App\Domains\Employees\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;

final class EmployeeAccountManager
{
    public function __construct(
        private readonly ActorResolver $actors,
    ) {}

    public function attach(Employee $employee, User $user, ?User $actor = null): Employee
    {
        $actor = $this->actors->resolve($actor);

        Gate::forUser($actor)->authorize('manageAccount', $employee);

        return DB::transaction(function () use ($employee, $user): Employee {
            $lockedEmployee = Employee::query()
                ->whereKey($employee->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $lockedUser = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedEmployee->user_id !== null) {
                throw new LogicException('Ce salarié est déjà associé à un compte utilisateur.');
            }

            $userAlreadyAssociated = Employee::query()
                ->where('user_id', $lockedUser->getKey())
                ->whereKeyNot($lockedEmployee->getKey())
                ->lockForUpdate()
                ->exists();

            if ($userAlreadyAssociated) {
                throw new LogicException('Ce compte utilisateur est déjà associé à un autre salarié.');
            }

            DB::table('employees')
                ->where('id', $lockedEmployee->getKey())
                ->update([
                    'user_id' => $lockedUser->getKey(),
                    'updated_at' => now(),
                ]);

            return $lockedEmployee->refresh();
        });
    }

    public function detach(Employee $employee, ?User $actor = null): Employee
    {
        $actor = $this->actors->resolve($actor);

        Gate::forUser($actor)->authorize('manageAccount', $employee);

        return DB::transaction(function () use ($employee): Employee {
            $lockedEmployee = Employee::query()
                ->whereKey($employee->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedEmployee->user_id === null) {
                return $lockedEmployee;
            }

            DB::table('employees')
                ->where('id', $lockedEmployee->getKey())
                ->update([
                    'user_id' => null,
                    'updated_at' => now(),
                ]);

            return $lockedEmployee->refresh();
        });
    }
}
