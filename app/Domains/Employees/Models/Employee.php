<?php

namespace App\Domains\Employees\Models;

use App\Domains\Employees\Enums\EmployeeStatus;
use App\Domains\Employees\Models\Builders\EmployeeBuilder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Arr;
use LogicException;

/**
 * @property int $id
 * @property int|null $user_id
 * @property string $employee_number
 * @property string $birth_name
 * @property string|null $usage_name
 * @property string $first_names
 * @property CarbonImmutable $birth_date
 * @property string $birth_place
 * @property string $address
 * @property string|null $address_complement
 * @property string $postal_code
 * @property string $city
 * @property string $country_code
 * @property string $personal_phone
 * @property string $personal_email
 * @property string $marital_status
 * @property int $dependents_count
 * @property CarbonImmutable $company_entry_date
 * @property string|null $establishment_name
 * @property EmployeeStatus $status
 * @property-read EmployeeBankDetails|null $bankDetails
 * @property-read User|null $user
 */
#[UseEloquentBuilder(EmployeeBuilder::class)]
#[Fillable([
    'birth_name',
    'usage_name',
    'first_names',
    'birth_date',
    'birth_place',
    'address',
    'address_complement',
    'postal_code',
    'city',
    'country_code',
    'personal_phone',
    'personal_email',
    'marital_status',
    'dependents_count',
    'company_entry_date',
    'establishment_name',
])]
class Employee extends Model
{
    /**
     * Attributes excluded from generic Eloquent serialization.
     *
     * Filament forms and infolists read attributes through attributesToArray(),
     * so they remain functional while generic JSON/array serialization does not
     * expose personal data by default.
     *
     * @var list<string>
     */
    private const array SERIALIZATION_EXCLUDED_ATTRIBUTES = [
        'birth_name',
        'usage_name',
        'first_names',
        'birth_date',
        'birth_place',
        'address',
        'address_complement',
        'postal_code',
        'city',
        'country_code',
        'personal_phone',
        'personal_email',
        'marital_status',
        'dependents_count',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'birth_date' => 'immutable_date',
            'company_entry_date' => 'immutable_date',
            'dependents_count' => 'integer',
            'status' => EmployeeStatus::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $employee): void {
            if ($employee->isDirty('employee_number')) {
                throw new LogicException('Le matricule d’un salarié est immuable après attribution.');
            }
        });
    }

    public function save(array $options = []): bool
    {
        if ($this->exists && $this->isDirty('employee_number')) {
            throw new LogicException('Le matricule d’un salarié est immuable après attribution.');
        }

        return parent::save($options);
    }

    public function delete(): never
    {
        throw new LogicException('Un salarié ne peut pas être supprimé physiquement ; utilisez la désactivation.');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return Arr::except(parent::toArray(), self::SERIALIZATION_EXCLUDED_ATTRIBUTES);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasOne<EmployeeBankDetails, $this>
     */
    public function bankDetails(): HasOne
    {
        return $this->hasOne(EmployeeBankDetails::class);
    }
}
