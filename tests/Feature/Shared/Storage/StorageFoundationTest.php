<?php

namespace Tests\Feature\Shared\Storage;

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
use App\Shared\Storage\Exceptions\DocumentDeletedException;
use App\Shared\Storage\Exceptions\DocumentNotFoundException;
use App\Shared\Storage\Exceptions\DocumentVersionNotFoundException;
use App\Shared\Storage\Exceptions\InvalidStorageRequestException;
use App\Shared\Storage\Exceptions\StorageOperationException;
use App\Shared\Storage\Exceptions\StorageUnavailableException;
use App\Shared\Storage\Providers\StorageServiceProvider;
use App\Shared\Storage\Security\FileSecurityScanner;
use App\Shared\Storage\Services\PrivateDocumentStorageService;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionNamedType;
use RuntimeException;
use Tests\TestCase;

class StorageFoundationTest extends TestCase
{
    private const string DOCUMENT_ID = '550e8400-e29b-41d4-a716-446655440000';

    private const string VERSION_ID = '6ba7b810-9dad-11d1-80b4-00c04fd430c8';

    private function upload(): DocumentUploadData
    {
        return new DocumentUploadData('contrat.pdf', 'application/pdf', 'contenu');
    }

    private function identifier(): DocumentIdentifierData
    {
        return new DocumentIdentifierData(self::DOCUMENT_ID);
    }

    private function reference(): DocumentReferenceData
    {
        return new DocumentReferenceData(self::DOCUMENT_ID);
    }

    private function replaceRequest(): ReplaceDocumentData
    {
        return new ReplaceDocumentData($this->identifier(), $this->upload());
    }

    public function test_storage_provider_is_registered_once_in_the_application(): void
    {
        $configuredProviders = require base_path('bootstrap/providers.php');
        $loadedProviders = array_keys($this->app->getLoadedProviders());

        $this->assertSame(
            1,
            count(array_keys($configuredProviders, StorageServiceProvider::class, true)),
        );
        $this->assertContains(StorageServiceProvider::class, $loadedProviders);
        $this->assertSame(
            1,
            count(array_keys($loadedProviders, StorageServiceProvider::class, true)),
        );
    }

    public function test_public_contract_resolves_to_a_singleton_real_implementation(): void
    {
        $storage = $this->app->make(StorageService::class);

        $this->assertInstanceOf(PrivateDocumentStorageService::class, $storage);
        $this->assertSame($storage, $this->app->make(StorageService::class));
    }

    public function test_public_contract_exposes_expected_document_operations_and_types(): void
    {
        $reflection = new ReflectionClass(StorageService::class);

        $this->assertTrue($reflection->isInterface());

        $expected = [
            'store' => [[DocumentUploadData::class], DocumentMetadataData::class],
            'metadata' => [[DocumentIdentifierData::class], DocumentMetadataData::class],
            'read' => [[DocumentReferenceData::class], DocumentContentData::class],
            'delete' => [[DocumentIdentifierData::class], 'void'],
            'replace' => [[ReplaceDocumentData::class], DocumentMetadataData::class],
            'versions' => [[DocumentIdentifierData::class], DocumentVersionsData::class],
            'verifyIntegrity' => [[DocumentReferenceData::class], IntegrityCheckData::class],
            'securityStatus' => [[DocumentReferenceData::class], FileSecurityStatusData::class],
        ];

        $methods = $reflection->getMethods();

        $this->assertSame(array_keys($expected), array_map(
            static fn ($method): string => $method->getName(),
            $methods,
        ));

        foreach ($methods as $method) {
            [$parameterTypes, $returnType] = $expected[$method->getName()];

            $this->assertTrue($method->isPublic());
            $this->assertSame(
                $parameterTypes,
                array_map(
                    function ($parameter): string {
                        $type = $parameter->getType();

                        $this->assertInstanceOf(ReflectionNamedType::class, $type);

                        return $type->getName();
                    },
                    $method->getParameters(),
                ),
            );

            $actualReturnType = $method->getReturnType();
            $this->assertInstanceOf(ReflectionNamedType::class, $actualReturnType);
            $this->assertSame($returnType, $actualReturnType->getName());
        }
    }

    public function test_contract_documents_logical_deletion_without_physical_purge_or_restore(): void
    {
        $reflection = new ReflectionClass(StorageService::class);
        $methodNames = array_map(
            static fn ($method): string => $method->getName(),
            $reflection->getMethods(),
        );

        $this->assertContains('delete', $methodNames);
        $this->assertNotContains('purge', $methodNames);
        $this->assertNotContains('restore', $methodNames);

        $deleteMethod = $reflection->getMethod('delete');
        $this->assertSame(['document'], array_map(
            static fn ($parameter): string => $parameter->getName(),
            $deleteMethod->getParameters(),
        ));
        $this->assertSame([DocumentIdentifierData::class], array_map(
            static function ($parameter): string {
                $type = $parameter->getType();

                return $type instanceof ReflectionNamedType ? $type->getName() : '';
            },
            $deleteMethod->getParameters(),
        ));
        $this->assertInstanceOf(ReflectionNamedType::class, $deleteMethod->getReturnType());
        $this->assertSame('void', $deleteMethod->getReturnType()->getName());

        $deleteComment = $deleteMethod->getDocComment();
        $this->assertIsString($deleteComment);
        $this->assertStringContainsString('suppression logique', $deleteComment);
        $this->assertStringContainsString('suppression physique', $deleteComment);
        $this->assertStringContainsString('conservées', $deleteComment);

        foreach (['read', 'replace'] as $methodName) {
            $comment = $reflection->getMethod($methodName)->getDocComment();
            $this->assertIsString($comment);
            $this->assertStringContainsString('@throws DocumentDeletedException', $comment);
        }
    }

    public function test_unsafe_or_unavailable_storage_rejects_every_operation_without_side_effect(): void
    {
        config()->set('filesystems.disks.local.driver', 's3');
        $storage = $this->app->make(StorageService::class);

        $operations = [
            'store' => fn () => $storage->store($this->upload()),
            'metadata' => fn () => $storage->metadata($this->identifier()),
            'read' => fn () => $storage->read($this->reference()),
            'delete' => fn () => $storage->delete($this->identifier()),
            'replace' => fn () => $storage->replace($this->replaceRequest()),
            'versions' => fn () => $storage->versions($this->identifier()),
            'verifyIntegrity' => fn () => $storage->verifyIntegrity($this->reference()),
            'securityStatus' => fn () => $storage->securityStatus($this->reference()),
        ];

        foreach ($operations as $operation => $call) {
            try {
                $call();
                $this->fail("L'opération {$operation} ne doit pas réussir sans stockage privé local disponible.");
            } catch (StorageUnavailableException $exception) {
                $this->assertSame(
                    'Le service de stockage documentaire est indisponible.',
                    $exception->getMessage(),
                );
            }
        }
    }

    public function test_antivirus_abstraction_exists_without_implementation_or_simulation(): void
    {
        $this->assertTrue(interface_exists(FileSecurityScanner::class));
        $this->assertFalse($this->app->bound(FileSecurityScanner::class));

        $reflection = new ReflectionClass(FileSecurityScanner::class);
        $this->assertTrue($reflection->isInterface());

        $methods = $reflection->getMethods();
        $this->assertCount(1, $methods);
        $this->assertSame('scan', $methods[0]->getName());

        $parameterType = $methods[0]->getParameters()[0]->getType();
        $this->assertInstanceOf(ReflectionNamedType::class, $parameterType);
        $this->assertSame(DocumentUploadData::class, $parameterType->getName());

        $returnType = $methods[0]->getReturnType();
        $this->assertInstanceOf(ReflectionNamedType::class, $returnType);
        $this->assertSame(FileSecurityStatusData::class, $returnType->getName());

        $securityFiles = glob(app_path('Shared/Storage/Security/*.php'));
        $this->assertIsArray($securityFiles);
        $this->assertSame(['FileSecurityScanner.php'], array_map('basename', $securityFiles));
    }

    public function test_contractual_exceptions_are_final_and_map_to_expected_base_types(): void
    {
        $this->assertTrue(is_subclass_of(InvalidStorageRequestException::class, InvalidArgumentException::class));
        $this->assertTrue(is_subclass_of(DocumentNotFoundException::class, RuntimeException::class));
        $this->assertTrue(is_subclass_of(DocumentVersionNotFoundException::class, RuntimeException::class));
        $this->assertTrue(is_subclass_of(DocumentDeletedException::class, RuntimeException::class));
        $this->assertTrue(is_subclass_of(StorageOperationException::class, RuntimeException::class));
        $this->assertTrue(is_subclass_of(StorageUnavailableException::class, RuntimeException::class));

        foreach ([
            InvalidStorageRequestException::class,
            DocumentNotFoundException::class,
            DocumentVersionNotFoundException::class,
            DocumentDeletedException::class,
            StorageOperationException::class,
            StorageUnavailableException::class,
        ] as $exceptionClass) {
            $this->assertTrue((new ReflectionClass($exceptionClass))->isFinal());
        }

        $this->assertSame('Document introuvable.', (new DocumentNotFoundException)->getMessage());
        $this->assertSame('Version du document introuvable.', (new DocumentVersionNotFoundException)->getMessage());
        $this->assertSame('Document supprimé logiquement.', (new DocumentDeletedException)->getMessage());
        $this->assertSame(
            'Le service de stockage documentaire est indisponible.',
            (new StorageUnavailableException)->getMessage(),
        );

        $previous = new RuntimeException('Cause technique.');
        $operationException = new StorageOperationException('Échec de stockage.', 0, $previous);
        $this->assertSame($previous, $operationException->getPrevious());
    }
}
