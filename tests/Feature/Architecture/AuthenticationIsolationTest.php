<?php

namespace Tests\Feature\Architecture;

use App\Shared\Authentication\Contracts\IdentityReader;
use App\Shared\Authentication\Data\IdentityData;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\Finder\Finder;
use Tests\Support\Architecture\PhpReferenceExtractor;
use Tests\TestCase;

class AuthenticationIsolationTest extends TestCase
{
    public function test_authentication_code_has_no_forbidden_dependencies(): void
    {
        $extractor = new PhpReferenceExtractor;
        $path = app_path('Shared/Authentication');

        $forbiddenPrefixes = [
            'App\\Domains',
            'App\\Models',
            'Filament',
            'Spatie\\Activitylog',
            'Illuminate\\Database\\Eloquent',
            'App\\Shared\\Authorization\\Services',
            'App\\Shared\\Authorization\\Models',
            'App\\Shared\\Authorization\\Policies',
            'App\\Shared\\Authorization\\Filament',
            'App\\Shared\\Authorization\\Providers',
            'App\\Shared\\Authorization\\Support',
            'App\\Shared\\Audit\\Services',
            'App\\Shared\\Audit\\Models',
            'App\\Shared\\Audit\\Database',
            'App\\Shared\\Audit\\Policies',
            'App\\Shared\\Audit\\Filament',
            'App\\Shared\\Audit\\Actions',
            'App\\Shared\\Audit\\Support',
            'App\\Shared\\Audit\\Exceptions',
            'App\\Shared\\Audit\\Http',
            'App\\Shared\\Audit\\Providers',
            'App\\Shared\\Audit\\Backup',
            'App\\Shared\\Audit\\Alerts',
            'App\\Shared\\Audit\\Console',
        ];

        foreach ($forbiddenPrefixes as $prefix) {
            $references = $extractor->referencesInDirectory($path, $prefix);

            $this->assertSame(
                [],
                $references,
                "Authentication référence une dépendance interdite {$prefix} : ".implode(PHP_EOL, array_map(
                    fn (array $entry): string => "{$entry['reference']} dans {$entry['file']}",
                    $references,
                )),
            );
        }
    }

    public function test_authentication_public_contracts_and_data_do_not_depend_on_eloquent_or_filament(): void
    {
        $extractor = new PhpReferenceExtractor;

        foreach (['Contracts', 'Data'] as $directory) {
            $path = app_path('Shared/Authentication/'.$directory);

            foreach ([
                'Illuminate\\Database\\Eloquent',
                'App\\Models',
                'Filament',
                'Spatie\\Activitylog',
            ] as $prefix) {
                $this->assertSame(
                    [],
                    $extractor->referencesInDirectory($path, $prefix),
                    "Le répertoire Authentication/{$directory} ne doit pas dépendre de {$prefix}.",
                );
            }
        }
    }

    public function test_authentication_public_contracts_and_data_do_not_expose_http_session_guard_or_response_types(): void
    {
        $extractor = new PhpReferenceExtractor;

        foreach (['Contracts', 'Data'] as $directory) {
            $path = app_path('Shared/Authentication/'.$directory);

            foreach ([
                'Illuminate\\Http',
                'Illuminate\\Session',
                'Illuminate\\Contracts\\Auth',
                'Illuminate\\Auth',
                'Symfony\\Component\\HttpFoundation',
                'Symfony\\Component\\HttpKernel',
            ] as $prefix) {
                $this->assertSame(
                    [],
                    $extractor->referencesInDirectory($path, $prefix),
                    "Le répertoire Authentication/{$directory} ne doit pas exposer de type {$prefix}.",
                );
            }
        }
    }

    public function test_identity_reader_contract_exposes_the_validated_signature(): void
    {
        $reflection = new ReflectionClass(IdentityReader::class);
        $method = $reflection->getMethod('forUserId');
        $parameters = $method->getParameters();
        $returnType = $method->getReturnType();

        $this->assertTrue($reflection->isInterface());
        $this->assertCount(1, $parameters);
        $this->assertSame('userId', $parameters[0]->getName());
        $this->assertInstanceOf(ReflectionNamedType::class, $parameters[0]->getType());
        $this->assertSame('int', $parameters[0]->getType()->getName());
        $this->assertFalse($parameters[0]->getType()->allowsNull());
        $this->assertInstanceOf(ReflectionNamedType::class, $returnType);
        $this->assertSame(IdentityData::class, $returnType->getName());
        $this->assertTrue($returnType->allowsNull());
    }

    public function test_identity_data_is_final_readonly_with_expected_property(): void
    {
        $reflection = new ReflectionClass(IdentityData::class);

        $this->assertTrue($reflection->isFinal());
        $this->assertTrue($reflection->isReadOnly());

        $properties = [];

        foreach ($reflection->getProperties() as $property) {
            $this->assertTrue($property->isReadOnly());
            $type = $property->getType();
            $this->assertInstanceOf(ReflectionNamedType::class, $type);
            $properties[$property->getName()] = $type->getName();
        }

        $this->assertSame([
            'userId' => 'int',
        ], $properties);
    }

    public function test_authentication_code_does_not_read_password_or_remember_token(): void
    {
        $files = Finder::create()
            ->files()
            ->in(app_path('Shared/Authentication'))
            ->name('*.php');

        foreach ($files as $file) {
            $contents = file_get_contents($file->getRealPath() ?: $file->getPathname());

            $this->assertIsString($contents);

            foreach (['getAuthPassword', 'getRememberToken', 'remember_token', 'password'] as $forbiddenToken) {
                $this->assertStringNotContainsString(
                    $forbiddenToken,
                    $contents,
                    "Le socle Authentication ne doit pas lire {$forbiddenToken} dans {$file->getRelativePathname()}.",
                );
            }
        }
    }

    public function test_authorization_and_audit_do_not_depend_on_authentication(): void
    {
        $extractor = new PhpReferenceExtractor;

        foreach ([
            app_path('Shared/Authorization'),
            app_path('Shared/Audit'),
        ] as $path) {
            foreach ([
                'App\\Shared\\Authentication',
                'App\\Support\\Filament\\Auth',
                'App\\Listeners\\AuditAuthenticationListener',
            ] as $prefix) {
                $references = $extractor->referencesInDirectory(
                    $path,
                    $prefix,
                );

                $this->assertSame(
                    [],
                    $references,
                    "Absence de dépendance circulaire avec l’authentification attendue ({$prefix}) : ".implode(PHP_EOL, array_map(
                        fn (array $entry): string => "{$entry['reference']} dans {$entry['file']}",
                        $references,
                    )),
                );
            }
        }
    }

    public function test_authentication_does_not_depend_on_audit_or_authorization(): void
    {
        $extractor = new PhpReferenceExtractor;

        foreach ([
            app_path('Shared/Authentication'),
            app_path('Support/Filament/Auth'),
        ] as $path) {
            foreach ([
                'App\\Shared\\Audit',
                'App\\Shared\\Authorization',
            ] as $prefix) {
                $references = $extractor->referencesInDirectory($path, $prefix);

                $this->assertSame(
                    [],
                    $references,
                    "Absence de dépendance de {$path} vers {$prefix} attendue : ".implode(PHP_EOL, array_map(
                        fn (array $entry): string => "{$entry['reference']} dans {$entry['file']}",
                        $references,
                    )),
                );
            }
        }

        $listenerReferences = $extractor->referencesInFile(
            app_path('Listeners/AuditAuthenticationListener.php'),
            'App\\Shared\\Authorization',
        );

        $this->assertSame([], $listenerReferences);
    }
}
