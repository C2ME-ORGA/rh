<?php

namespace App\Domains\Employees\Services;

use App\Domains\Employees\Exceptions\EmployeeAccountAlreadyDetachedException;
use App\Domains\Employees\Models\Employee;
use App\Models\User;
use App\Shared\Audit\Contracts\AuditTransactionManager;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use LogicException;

final class EmployeeAccountManager
{
    public function __construct(
        private readonly ActorResolver $actors,
        private readonly AuditTransactionManager $auditTransactions,
    ) {}

    public function attach(Employee $employee, User $user, ?User $actor = null): Employee
    {
        $actor = $this->actors->resolve($actor);

        Gate::forUser($actor)->authorize('manageAccount', $employee);

        $actorId = (int) $actor->getKey();
        $ipAddress = app()->bound('request') ? request()->ip() : null;

        return $this->auditTransactions->run(
            operation: function (ConnectionInterface $connection) use ($employee, $user): Employee {
                $lockedEmployeeRow = $connection->table('employees')
                    ->where('id', $employee->getKey())
                    ->lockForUpdate()
                    ->first();

                if ($lockedEmployeeRow === null) {
                    throw (new ModelNotFoundException)->setModel(Employee::class, [$employee->getKey()]);
                }

                $lockedEmployee = $this->newEmployeeFromRow($connection, $lockedEmployeeRow);

                $lockedUserRow = $connection->table('users')
                    ->where('id', $user->getKey())
                    ->lockForUpdate()
                    ->first(['id']);

                if ($lockedUserRow === null) {
                    throw (new ModelNotFoundException)->setModel(User::class, [$user->getKey()]);
                }

                $lockedUserId = (int) $lockedUserRow->id;

                if ($lockedEmployee->user_id !== null) {
                    throw new LogicException('Ce salarié est déjà associé à un compte utilisateur.');
                }

                $userAlreadyAssociated = $connection->table('employees')
                    ->where('user_id', $lockedUserId)
                    ->where('id', '<>', $lockedEmployee->getKey())
                    ->lockForUpdate()
                    ->exists();

                if ($userAlreadyAssociated) {
                    throw new LogicException('Ce compte utilisateur est déjà associé à un autre salarié.');
                }

                $connection->table('employees')
                    ->where('id', $lockedEmployee->getKey())
                    ->update([
                        'user_id' => $lockedUserId,
                        'updated_at' => now(),
                    ]);

                $freshEmployeeRow = $connection->table('employees')
                    ->where('id', $lockedEmployee->getKey())
                    ->first();

                if ($freshEmployeeRow === null) {
                    throw (new ModelNotFoundException)->setModel(Employee::class, [$lockedEmployee->getKey()]);
                }

                return $this->newEmployeeFromRow($connection, $freshEmployeeRow);
            },
            successEvent: fn (Employee $updated): AuditEventData => new AuditEventData(
                action: 'employees.account_attached',
                actorType: AuditActorType::User,
                actorId: $actorId,
                subjectType: Employee::class,
                subjectId: (int) $updated->getKey(),
                ipAddress: $ipAddress,
            ),
        );
    }

    public function detach(Employee $employee, ?User $actor = null): Employee
    {
        $actor = $this->actors->resolve($actor);

        Gate::forUser($actor)->authorize('manageAccount', $employee);

        $actorId = (int) $actor->getKey();
        $ipAddress = app()->bound('request') ? request()->ip() : null;
        $unchanged = null;
        $alreadyDetached = null;

        try {
            return $this->auditTransactions->run(
                operation: function (ConnectionInterface $connection) use ($employee, &$unchanged, &$alreadyDetached): Employee {
                    $lockedEmployeeRow = $connection->table('employees')
                        ->where('id', $employee->getKey())
                        ->lockForUpdate()
                        ->first();

                    if ($lockedEmployeeRow === null) {
                        throw (new ModelNotFoundException)->setModel(Employee::class, [$employee->getKey()]);
                    }

                    $lockedEmployee = $this->newEmployeeFromRow($connection, $lockedEmployeeRow);

                    if ($lockedEmployee->user_id === null) {
                        $unchanged = $lockedEmployee;
                        $alreadyDetached = new EmployeeAccountAlreadyDetachedException;
                        throw $alreadyDetached;
                    }

                    $connection->table('employees')
                        ->where('id', $lockedEmployee->getKey())
                        ->update([
                            'user_id' => null,
                            'updated_at' => now(),
                        ]);

                    $freshEmployeeRow = $connection->table('employees')
                        ->where('id', $lockedEmployee->getKey())
                        ->first();

                    if ($freshEmployeeRow === null) {
                        throw (new ModelNotFoundException)->setModel(Employee::class, [$lockedEmployee->getKey()]);
                    }

                    return $this->newEmployeeFromRow($connection, $freshEmployeeRow);
                },
                successEvent: fn (Employee $updated): AuditEventData => new AuditEventData(
                    action: 'employees.account_detached',
                    actorType: AuditActorType::User,
                    actorId: $actorId,
                    subjectType: Employee::class,
                    subjectId: (int) $updated->getKey(),
                    ipAddress: $ipAddress,
                ),
            );
        } catch (EmployeeAccountAlreadyDetachedException $exception) {
            if ($exception === $alreadyDetached && $unchanged instanceof Employee) {
                return $unchanged;
            }

            throw $exception;
        }
    }

    private function newEmployeeFromRow(ConnectionInterface $connection, object $row): Employee
    {
        if (! $connection instanceof Connection) {
            throw new LogicException('La connexion contrôlée par l’Audit doit être une connexion Laravel.');
        }

        return (new Employee)->newFromBuilder((array) $row, $connection->getName());
    }
}
