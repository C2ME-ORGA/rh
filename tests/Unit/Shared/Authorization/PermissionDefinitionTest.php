<?php

namespace Tests\Unit\Shared\Authorization;

use App\Shared\Authorization\Data\PermissionDefinition;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PermissionDefinitionTest extends TestCase
{
    public function test_valid_permission_definition_exposes_normalized_values(): void
    {
        $definition = new PermissionDefinition(
            code: 'employees.bank-details.view',
            name: 'Consulter les coordonnées bancaires',
            domain: 'employees',
            description: 'Accès aux IBAN et BIC des salariés.',
            isSensitive: true,
        );

        $this->assertSame('employees.bank-details.view', $definition->code);
        $this->assertSame('employees', $definition->domain);
        $this->assertTrue($definition->isSensitive);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidCodes(): array
    {
        return [
            'sans domaine' => ['employees', 'employees'],
            'commence par un chiffre' => ['1employees.view', '1employees'],
            'majuscule interdite' => ['Employees.view', 'Employees'],
            'segment vide' => ['employees..view', 'employees'],
            'caractère interdit' => ['employees.view_all', 'employees'],
        ];
    }

    #[DataProvider('invalidCodes')]
    public function test_invalid_permission_code_is_rejected(string $code, string $domain): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PermissionDefinition($code, 'Permission invalide', $domain);
    }

    public function test_permission_must_belong_to_declared_domain(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PermissionDefinition('employees.view', 'Consulter les salariés', 'authorization');
    }

    public function test_permission_name_cannot_be_blank(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PermissionDefinition('employees.view', '   ', 'employees');
    }
}
