<?php

namespace App\Domains\Employees\Services;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

final class EmployeeValidator
{
    public const string IBAN_PATTERN = '/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/';

    public const string BIC_PATTERN = '/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/';

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function validateCreate(array $data): array
    {
        return $this->validate($data, $this->rules(required: true), [
            'usage_name',
            'address_complement',
            'establishment_name',
        ], uppercaseCountryCode: true);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function validateUpdate(array $data): array
    {
        return $this->validate($data, $this->rules(required: false), [
            'usage_name',
            'address_complement',
            'establishment_name',
        ], uppercaseCountryCode: true);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{iban: string, bic: string}
     */
    public function validateBankDetails(array $data): array
    {
        $prepared = $data;

        foreach (['iban', 'bic'] as $field) {
            if (isset($prepared[$field]) && is_string($prepared[$field])) {
                $prepared[$field] = strtoupper(preg_replace('/\s+/', '', trim($prepared[$field])) ?? '');
            }
        }

        /** @var array{iban: string, bic: string} $validated */
        $validated = Validator::make($prepared, [
            'iban' => ['required', 'string', 'min:15', 'max:34', 'regex:'.self::IBAN_PATTERN],
            'bic' => ['required', 'string', 'regex:'.self::BIC_PATTERN],
        ])->validate();

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, list<string>>  $rules
     * @param  list<string>  $nullableFields
     * @return array<string, mixed>
     */
    private function validate(array $data, array $rules, array $nullableFields, bool $uppercaseCountryCode): array
    {
        $prepared = $data;

        if ($uppercaseCountryCode && isset($prepared['country_code']) && is_string($prepared['country_code'])) {
            $prepared['country_code'] = strtoupper(trim($prepared['country_code']));
        }

        foreach ($nullableFields as $field) {
            if (array_key_exists($field, $prepared) && $prepared[$field] === '') {
                $prepared[$field] = null;
            }
        }

        $validated = Validator::make($prepared, $rules)->validate();

        /** @var array<string, mixed> $validated */
        return Arr::except($validated, ['employee_number', 'status', 'user_id']);
    }

    /**
     * @return array<string, list<string>>
     */
    private function rules(bool $required): array
    {
        $requiredRules = $required ? ['required'] : ['sometimes', 'required'];
        $nullableRules = $required ? ['nullable'] : ['sometimes', 'nullable'];

        return [
            'employee_number' => ['prohibited'],
            'user_id' => ['prohibited'],
            'status' => ['prohibited'],
            'birth_name' => [...$requiredRules, 'string', 'max:255'],
            'usage_name' => [...$nullableRules, 'string', 'max:255'],
            'first_names' => [...$requiredRules, 'string', 'max:255'],
            'birth_date' => [...$requiredRules, 'date', 'before_or_equal:today'],
            'birth_place' => [...$requiredRules, 'string', 'max:255'],
            'address' => [...$requiredRules, 'string', 'max:255'],
            'address_complement' => [...$nullableRules, 'string', 'max:255'],
            'postal_code' => [...$requiredRules, 'string', 'max:20'],
            'city' => [...$requiredRules, 'string', 'max:255'],
            'country_code' => [...$requiredRules, 'string', 'size:2', 'regex:/^[A-Z]{2}$/'],
            'personal_phone' => [...$requiredRules, 'string', 'max:30'],
            'personal_email' => [...$requiredRules, 'email', 'max:255'],
            'marital_status' => [...$requiredRules, 'string', 'max:50'],
            'dependents_count' => [...$requiredRules, 'integer', 'min:0', 'max:65535'],
            'company_entry_date' => [...$requiredRules, 'date'],
            'establishment_name' => [...$nullableRules, 'string', 'max:150'],
        ];
    }
}
