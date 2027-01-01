<?php

namespace Tests\Feature\Architecture;

use App\Shared\Storage\Contracts\StorageService;
use App\Shared\Storage\Data\DocumentContentData;
use App\Shared\Storage\Data\DocumentIdentifierData;
use App\Shared\Storage\Data\DocumentMetadataData;
use App\Shared\Storage\Data\DocumentReferenceData;
use App\Shared\Storage\Data\DocumentUploadData;
use App\Shared\Storage\Data\DocumentVersionsData;
use App\Shared\Storage\Data\FileSecurityStatusData;
use App\Shared\Storage\Data\IntegrityCheckData;
use App\Shared\Storage\Data\ReplaceDocumentData;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\Finder\Finder;
use Tests\Support\Architecture\PhpReferenceExtractor;
use Tests\TestCase;

class StorageIsolationTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function publicDirectories(): array
    {
        return array_map(
            static fn (string $directory): string => app_path('Shared/Storage/'.$directory),
            ['Contracts', 'Data', 'Enums', 'Exceptions'],
        );
    }

    public function test_public_namespaces_do_not_reference_laravel_internals_or_other_shared_services(): void
    {
        $extractor = new PhpReferenceExtractor;

        $forbiddenPrefixes = [
            'Illuminate',
            'League\\Flysystem',
            'Symfony\\Component\\HttpFoundation',
            'App\\Models',
            'App\\Domains',
            'App\\Shared\\Audit',
            'App\\Shared\\Authentication',
            'App\\Shared\\Authorization',
            'App\\Shared\\Notifications',
            'App\\Shared\\Storage\\Services',
            'App\\Shared\\Storage\\Providers',
            'App\\Shared\\Storage\\Security',
        ];

        foreach ($this->publicDirectories() as $path) {
            foreach ($forbiddenPrefixes as $prefix) {
                $references = $extractor->referencesInDirectory($path, $prefix);

                $this->assertSame(
                    [],
                    $references,
                    "Le namespace public {$path} ne doit pas référencer {$prefix}.",
                );
            }
        }
    }

    public function test_storage_service_is_the_only_public_entry_contract_and_is_framework_neutral(): void
    {
        $files = glob(app_path('Shared/Storage/Contracts/*.php'));

        $this->assertIsArray($files);
        $this->assertSame(['StorageService.php'], array_map('basename', $files));

        $reflection = new ReflectionClass(StorageService::class);
        $this->assertTrue($reflection->isInterface());

        $publicDtoTypes = [
            DocumentUploadData::class,
            DocumentIdentifierData::class,
            DocumentReferenceData::class,
            ReplaceDocumentData::class,
            DocumentMetadataData::class,
            DocumentContentData::class,
            DocumentVersionsData::class,
            IntegrityCheckData::class,
            FileSecurityStatusData::class,
        ];

        foreach ($reflection->getMethods() as $method) {
            $types = [];

            foreach ($method->getParameters() as $parameter) {
                $types[] = $parameter->getType();
            }

            $types[] = $method->getReturnType();

            foreach ($types as $type) {
                $this->assertInstanceOf(ReflectionNamedType::class, $type);
                $name = $type->getName();

                $this->assertTrue(
                    $name === 'void'
                    || str_starts_with($name, 'App\\Shared\\Storage\\Data\\')
                    || in_array($name, $publicDtoTypes, true),
                    "Le contrat public ne doit exposer que des DTO publics Storage, type rencontré : {$name}.",
                );
                $this->assertFalse($type->isBuiltin() && $name !== 'void');
            }
        }

        $this->assertSame(
            [],
            (new PhpReferenceExtractor)->referencesInFile(
                app_path('Shared/Storage/Contracts/StorageService.php'),
                'Illuminate',
            ),
        );
    }

    public function test_public_dtos_are_final_readonly_named_and_framework_free(): void
    {
        $extractor = new PhpReferenceExtractor;
        $files = Finder::create()
            ->files()
            ->in(app_path('Shared/Storage/Data'))
            ->name('*.php')
            ->sortByName();

        $this->assertGreaterThan(0, $files->count());

        $forbiddenPropertyNames = [
            'path',
            'physicalPath',
            'storagePath',
            'disk',
            'diskName',
            'root',
            'storageKey',
            'filesystem',
            'url',
        ];

        foreach ($files as $file) {
            $path = $file->getRealPath() ?: $file->getPathname();
            $shortName = $file->getFilenameWithoutExtension();
            $class = 'App\\Shared\\Storage\\Data\\'.$shortName;

            $this->assertStringEndsWith('Data', $shortName);
            $this->assertTrue(class_exists($class), "DTO introuvable : {$class}");

            $reflection = new ReflectionClass($class);
            $this->assertTrue($reflection->isFinal(), "{$class} doit être final.");
            $this->assertTrue($reflection->isReadOnly(), "{$class} doit être readonly.");

            foreach ($reflection->getProperties() as $property) {
                $this->assertTrue(
                    $property->isReadOnly(),
                    $class.'::$'.$property->getName().' doit être readonly.',
                );
                $this->assertNotContains(
                    $property->getName(),
                    $forbiddenPropertyNames,
                    $class.'::$'.$property->getName().' ne doit pas exposer de chemin ou de détail filesystem.',
                );
            }

            $this->assertSame(
                [],
                $extractor->referencesInFile($path, 'Illuminate'),
                "{$class} ne doit pas dépendre de Laravel.",
            );
            $this->assertSame(
                [],
                $extractor->referencesInFile($path, 'App\\Models'),
                "{$class} ne doit pas dépendre d'un modèle.",
            );
        }
    }

    public function test_public_namespaces_never_expose_physical_paths_or_driver_objects(): void
    {
        foreach ($this->publicDirectories() as $directory) {
            $files = Finder::create()->files()->in($directory)->name('*.php');

            foreach ($files as $file) {
                $contents = file_get_contents($file->getRealPath() ?: $file->getPathname());

                $this->assertIsString($contents);
                $this->assertDoesNotMatchRegularExpression(
                    '/\bstorage_path\s*\(|\bpublic_path\s*\(|\btemporaryUrl\s*\(|Storage::/',
                    $contents,
                    "Le namespace public ne doit pas manipuler de chemin physique ou de facade Storage : {$file->getPathname()}",
                );
            }
        }
    }

    public function test_storage_does_not_depend_on_business_domains_or_other_shared_services(): void
    {
        $extractor = new PhpReferenceExtractor;
        $path = app_path('Shared/Storage');

        foreach ([
            'App\\Domains',
            'App\\Shared\\Audit',
            'App\\Shared\\Authentication',
            'App\\Shared\\Authorization',
            'App\\Shared\\Notifications',
        ] as $prefix) {
            $this->assertSame(
                [],
                $extractor->referencesInDirectory($path, $prefix),
                "Storage ne doit pas dépendre de {$prefix}.",
            );
        }
    }

    public function test_other_shared_services_do_not_depend_on_storage(): void
    {
        $extractor = new PhpReferenceExtractor;

        foreach ([
            app_path('Shared/Audit'),
            app_path('Shared/Authentication'),
            app_path('Shared/Authorization'),
            app_path('Shared/Notifications'),
        ] as $path) {
            $this->assertSame(
                [],
                $extractor->referencesInDirectory($path, 'App\\Shared\\Storage'),
                "Aucun couplage entrant vers Storage n'est attendu dans {$path}.",
            );
        }
    }

    public function test_storage_does_not_reuse_audit_backup_storage_contract(): void
    {
        $extractor = new PhpReferenceExtractor;

        $this->assertSame(
            [],
            $extractor->referencesInDirectory(
                app_path('Shared/Storage'),
                'App\\Shared\\Audit\\Contracts\\BackupStorage',
            ),
        );
    }

    public function test_business_domains_only_reference_public_storage_namespaces(): void
    {
        $extractor = new PhpReferenceExtractor;
        $domainReferences = $extractor->referencesInDirectory(
            app_path('Domains'),
            'App\\Shared\\Storage',
        );

        $internalReferences = array_values(array_filter(
            $domainReferences,
            static function (array $entry): bool {
                $relative = substr($entry['reference'], strlen('App\\Shared\\Storage\\'));
                $namespace = explode('\\', $relative)[0] ?? '';

                return ! in_array($namespace, ['Contracts', 'Data', 'Enums', 'Exceptions'], true);
            },
        ));

        $this->assertSame(
            [],
            $internalReferences,
            'Les domaines ne doivent référencer que les namespaces publics de Storage.',
        );

        foreach ([
            app_path('Shared/Storage/Services'),
            app_path('Shared/Storage/Providers'),
            app_path('Shared/Storage/Security'),
        ] as $internalPath) {
            $this->assertSame(
                [],
                $extractor->referencesInDirectory(app_path('Domains'), $internalPath),
            );
        }
    }
}
