<?php

namespace App\Domains\Employees\Actions;

use App\Domains\Employees\Events\EmployeeBankDetailsUpdated;
use App\Domains\Employees\Exceptions\UnchangedBankDetailsException;
use App\Domains\Employees\Models\Employee;
use App\Domains\Employees\Models\EmployeeBankDetails;
use App\Domains\Employees\Services\ActorResolver;
use App\Domains\Employees\Services\EmployeeValidator;
use App\Models\User;
use App\Shared\Audit\Contracts\AuditTransactionManager;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Gate;
use LogicException;

final class UpdateEmployeeBankDetails
{
    public function __construct(
        private readonly ActorResolver $actors,
        private readonly EmployeeValidator $validator,
        private readonly AuditTransactionManager $auditTransactions,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Employee $employee, array $data, ?User $actor = null): EmployeeBankDetails
    {
        $actor = $this->actors->resolve($actor);

        Gate::forUser($actor)->authorize('updateBankDetails', $employee);

        $validated = $this->validator->validateBankDetails($data);
        $ipAddress = app()->bound('request') ? request()->ip() : null;
        $unchanged = null;

        try {
            return $this->auditTransactions->run(
                operation: function (ConnectionInterface $connection) use ($employee, $validated, $actor, &$unchanged): EmployeeBankDetails {
                    $lockedEmployee = Employee::query()
                        ->whereKey($employee->getKey())
                        ->lockForUpdate()
                        ->firstOrFail();

                    $bankDetails = EmployeeBankDetails::query()
                        ->where('employee_id', $lockedEmployee->getKey())
                        ->lockForUpdate()
                        ->first();

                    if ($bankDetails === null) {
                        $bankDetails = new EmployeeBankDetails($validated);
                        $bankDetails->employee_id = $lockedEmployee->getKey();
                    } else {
                        if ($bankDetails->iban === $validated['iban'] && $bankDetails->bic === $validated['bic']) {
                            $unchanged = $bankDetails;
                            throw new UnchangedBankDetailsException;
                        }

                        $bankDetails->fill($validated);
                    }

                    $bankDetails->save();

                    EmployeeBankDetailsUpdated::dispatch(
                        (int) $lockedEmployee->getKey(),
                        (int) $actor->getKey(),
                        now()->toImmutable(),
                    );

                    return $bankDetails;
                },
                successEvent: fn (EmployeeBankDetails $bankDetails): AuditEventData => new AuditEventData(
                    action: 'sensitive_data.updated',
                    actorType: AuditActorType::User,
                    actorId: (int) $actor->getKey(),
                    subjectType: EmployeeBankDetails::class,
                    subjectId: (int) $bankDetails->getKey(),
                    ipAddress: $ipAddress,
                    properties: [
                        'source' => 'web',
                        'operation' => 'update',
                    ],
                ),
            );
        } catch (UnchangedBankDetailsException) {
            if (! $unchanged instanceof EmployeeBankDetails) {
                throw new LogicException('Les coordonnées bancaires inchangées n’ont pas pu être résolues.');
            }

            return $unchanged;
        }
    }
}
