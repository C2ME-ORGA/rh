<?php

namespace App\Domains\Employees\Services;

use App\Domains\Employees\Data\EmployeeEstablishmentCountData;
use App\Domains\Employees\Data\EmployeeWorkforceSummaryData;
use App\Domains\Employees\Enums\EmployeeStatus;
use App\Domains\Employees\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

final class EmployeeWorkforceReader
{
    public function summary(User $user): EmployeeWorkforceSummaryData
    {
        Gate::forUser($user)->authorize('viewAny', Employee::class);

        $row = Employee::query()
            ->visibleTo($user)
            ->selectRaw('COUNT(*) AS total_count')
            ->selectRaw(
                'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS active_count',
                [EmployeeStatus::Active->value],
            )
            ->selectRaw(
                'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS inactive_count',
                [EmployeeStatus::Inactive->value],
            )
            ->first();

        return new EmployeeWorkforceSummaryData(
            totalCount: (int) ($row?->getAttribute('total_count') ?? 0),
            activeCount: (int) ($row?->getAttribute('active_count') ?? 0),
            inactiveCount: (int) ($row?->getAttribute('inactive_count') ?? 0),
        );
    }

    /**
     * @return list<EmployeeEstablishmentCountData>
     */
    public function distributionByEstablishment(User $user): array
    {
        Gate::forUser($user)->authorize('viewAny', Employee::class);

        $rows = Employee::query()
            ->visibleTo($user)
            ->select(['establishment_name'])
            ->selectRaw('COUNT(*) AS employees_count')
            ->groupBy('establishment_name')
            ->get();

        /** @var array<string, array{name: ?string, count: int}> $buckets */
        $buckets = [];

        foreach ($rows as $row) {
            $rawName = $row->getAttribute('establishment_name');
            $establishmentName = is_string($rawName) && trim($rawName) !== '' ? $rawName : null;
            $bucketKey = $establishmentName === null ? 'unset' : 'name:'.$establishmentName;

            $buckets[$bucketKey] ??= [
                'name' => $establishmentName,
                'count' => 0,
            ];
            $buckets[$bucketKey]['count'] += (int) $row->getAttribute('employees_count');
        }

        $distribution = array_map(
            fn (array $bucket): EmployeeEstablishmentCountData => new EmployeeEstablishmentCountData(
                establishmentName: $bucket['name'],
                employeeCount: $bucket['count'],
            ),
            array_values($buckets),
        );

        usort($distribution, function (
            EmployeeEstablishmentCountData $left,
            EmployeeEstablishmentCountData $right,
        ): int {
            if ($left->establishmentName === null && $right->establishmentName === null) {
                return 0;
            }

            if ($left->establishmentName === null) {
                return 1;
            }

            if ($right->establishmentName === null) {
                return -1;
            }

            return strcasecmp($left->establishmentName, $right->establishmentName)
                ?: strcmp($left->establishmentName, $right->establishmentName);
        });

        return $distribution;
    }
}
