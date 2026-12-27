<?php

namespace Tests\Feature\Architecture;

use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Services\AuditWriteScope;
use App\Shared\Authorization\Contracts\AuthorizationService;
use App\Shared\Authorization\Enums\SystemRole;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Tests\Support\Architecture\PhpReferenceExtractor;
use Tests\TestCase;

class AuditIsolationTest extends TestCase
{
    public function test_no_domain_references_spatie_activitylog(): void
    {
        $references = (new PhpReferenceExtractor)->referencesInDirectory(
            app_path('Domains'),
            'Spatie\\Activitylog',
        );

        $this->assertSame(
            [],
            $references,
            implode(PHP_EOL, array_map(
                fn (array $entry): string => "Domaine lié à Spatie Activitylog : {$entry['reference']} dans {$entry['file']}",
                $references,
            )),
        );
    }

    public function test_domains_only_reference_public_audit_namespaces(): void
    {
        $extractor = new PhpReferenceExtractor;

        $internalNamespaces = [
            'App\\Shared\\Audit\\Models',
            'App\\Shared\\Audit\\Services',
            'App\\Shared\\Audit\\Actions',
            'App\\Shared\\Audit\\Database',
            'App\\Shared\\Audit\\Policies',
            'App\\Shared\\Audit\\Filament',
            'App\\Shared\\Audit\\Support',
            'App\\Shared\\Audit\\Http',
            'App\\Shared\\Audit\\Providers',
            'App\\Shared\\Audit\\Exceptions',
        ];

        foreach ($internalNamespaces as $namespace) {
            $references = $extractor->referencesInDirectory(app_path('Domains'), $namespace);

            $this->assertSame(
                [],
                $references,
                "Les domaines métier ne doivent pas référencer le namespace interne {$namespace}.",
            );
        }
    }

    public function test_no_application_code_outside_audit_references_spatie_or_audit_internals(): void
    {
        $auditPath = str_replace('\\', '/', app_path('Shared/Audit'));
        $extractor = new PhpReferenceExtractor;
        $violations = [];

        $files = Finder::create()
            ->files()
            ->in(app_path())
            ->name('*.php');

        foreach ($files as $file) {
            $path = str_replace('\\', '/', $file->getRealPath() ?: $file->getPathname());

            if (str_starts_with($path, $auditPath.'/')) {
                continue;
            }

            foreach ([
                'Spatie\\Activitylog',
                'App\\Shared\\Audit\\Models',
                'App\\Shared\\Audit\\Services',
                'App\\Shared\\Audit\\Actions',
                'App\\Shared\\Audit\\Database',
                'App\\Shared\\Audit\\Policies',
            ] as $prefix) {
                foreach ($extractor->referencesInFile($path, $prefix) as $reference) {
                    $violations[] = "{$reference} dans {$path}";
                }
            }

            $contents = file_get_contents($path);

            if ($contents !== false && str_contains($contents, 'activity_log')) {
                $violations[] = "table activity_log référencée directement dans {$path}";
            }
        }

        $this->assertSame([], $violations, implode(PHP_EOL, $violations));
    }

    public function test_audit_public_contract_and_data_have_no_spatie_or_eloquent_dependency(): void
    {
        $extractor = new PhpReferenceExtractor;

        foreach (['Contracts', 'Data', 'Enums', 'Exceptions'] as $directory) {
            $path = app_path('Shared/Audit/'.$directory);

            $this->assertSame(
                [],
                $extractor->referencesInDirectory($path, 'Spatie\\Activitylog'),
                "Le répertoire {$directory} ne doit pas dépendre de Spatie Activitylog.",
            );
            $this->assertSame(
                [],
                $extractor->referencesInDirectory($path, 'Illuminate\\Database\\Eloquent'),
                "Le répertoire {$directory} ne doit pas dépendre d'Eloquent.",
            );
        }
    }

    public function test_audit_logger_contract_exposes_the_stable_public_signature(): void
    {
        $reflection = new ReflectionClass(AuditLogger::class);
        $method = $reflection->getMethod('record');

        $this->assertTrue($reflection->isInterface());
        $this->assertCount(1, $method->getParameters());

        $parameter = $method->getParameters()[0];

        $this->assertSame('event', $parameter->getName());
        $this->assertSame(AuditEventData::class, (string) $parameter->getType());
        $this->assertSame('void', (string) $method->getReturnType());
        $this->assertStringNotContainsString('Spatie', (string) $parameter->getType());
    }

    public function test_audit_event_data_is_final_readonly(): void
    {
        $reflection = new ReflectionClass(AuditEventData::class);

        $this->assertTrue($reflection->isFinal());
        $this->assertTrue($reflection->isReadOnly());

        foreach ($reflection->getProperties() as $property) {
            $this->assertTrue($property->isReadOnly());
        }
    }

    public function test_no_model_uses_spatie_logs_activity_trait_for_automatic_logging(): void
    {
        $references = (new PhpReferenceExtractor)->referencesInDirectory(
            app_path(),
            'Spatie\\Activitylog\\Models\\Concerns\\LogsActivity',
        );

        $this->assertSame([], $references);
    }

    public function test_audit_core_does_not_depend_on_filament(): void
    {
        $auditPath = str_replace('\\', '/', app_path('Shared/Audit'));
        $filamentPath = $auditPath.'/Filament/';
        $extractor = new PhpReferenceExtractor;
        $violations = [];

        $files = Finder::create()
            ->files()
            ->in(app_path('Shared/Audit'))
            ->name('*.php');

        foreach ($files as $file) {
            $path = str_replace('\\', '/', $file->getRealPath() ?: $file->getPathname());

            if (str_starts_with($path, $filamentPath)) {
                continue;
            }

            foreach ($extractor->referencesInFile($path, 'Filament') as $reference) {
                $violations[] = "{$reference} dans {$path}";
            }
        }

        $this->assertSame([], $violations, implode(PHP_EOL, $violations));
    }

    public function test_audit_write_scope_is_referenced_only_by_internal_audit_components(): void
    {
        $allowedPaths = array_map(
            fn (string $path): string => $this->normalizePath(base_path($path)),
            [
                'app/Shared/Audit/Services/SpatieAuditLogger.php',
                'app/Shared/Audit/Models/AuditActivity.php',
                'app/Shared/Audit/Models/Builders/AuditActivityBuilder.php',
                'app/Shared/Audit/Models/Query/AuditQueryBuilder.php',
            ],
        );

        $references = array_values(array_filter(
            (new PhpReferenceExtractor)->referencesInDirectory(
                app_path(),
                'App\\Shared\\Audit\\Services',
            ),
            fn (array $entry): bool => $entry['reference'] === AuditWriteScope::class,
        ));

        $violations = [];
        $foundPaths = [];

        foreach ($references as $reference) {
            $path = $this->normalizePath($reference['file']);
            $foundPaths[] = $path;

            if (! in_array($path, $allowedPaths, true)) {
                $relativePath = str_replace(
                    '\\',
                    '/',
                    ltrim(substr($path, strlen($this->normalizePath(base_path()))), '/'),
                );
                $violations[] = "Référence interdite à AuditWriteScope dans {$relativePath}";
            }
        }

        $qualifiedReferencePaths = array_values(array_filter(
            $allowedPaths,
            fn (string $path): bool => ! str_ends_with($path, '/Services/SpatieAuditLogger.php'),
        ));
        sort($qualifiedReferencePaths, SORT_STRING);
        $foundPaths = array_values(array_unique($foundPaths));
        sort($foundPaths, SORT_STRING);

        $this->assertSame([], $violations, implode(PHP_EOL, $violations));
        $this->assertSame($qualifiedReferencePaths, $foundPaths);
        $this->assertStringContainsString(
            'AuditWriteScope',
            (string) file_get_contents(app_path('Shared/Audit/Services/SpatieAuditLogger.php')),
        );
        $this->assertStringNotContainsString(
            'AuditWriteScope',
            (string) file_get_contents(app_path('Shared/Audit/Providers/AuditServiceProvider.php')),
        );
    }

    public function test_audit_production_code_does_not_use_debug_backtrace(): void
    {
        $sample = <<<'PHP'
            <?php
            debug_backtrace();
            \debug_backtrace();
            namespace\debug_backtrace();
            Foo\debug_backtrace();
            \Foo\debug_backtrace();
            PHP;

        $this->assertCount(
            5,
            $this->debugBacktraceCallsInCode($sample),
            'La détection tokenizer doit couvrir les appels simples et qualifiés.',
        );

        $violations = [];
        $files = Finder::create()
            ->files()
            ->in(app_path('Shared/Audit'))
            ->name('*.php')
            ->sortByName();

        foreach ($files as $file) {
            $path = $file->getRealPath() ?: $file->getPathname();
            $code = file_get_contents($path);

            if ($code === false) {
                continue;
            }

            foreach ($this->debugBacktraceCallsInCode($code) as $call) {
                $violations[] = "debug_backtrace() encore présent dans {$path} ({$call})";
            }
        }

        $this->assertSame([], $violations, implode(PHP_EOL, $violations));
    }

    public function test_audit_producers_only_reference_public_audit_namespaces(): void
    {
        $extractor = new PhpReferenceExtractor;
        $producerPaths = [
            'app/Listeners/AuditAuthenticationListener.php',
            'app/Models/User.php',
            'app/Support/Filament/Auth/AuditLogin.php',
            'app/Shared/Authorization/Services/RoleAssignmentService.php',
            'app/Shared/Authorization/Services/BootstrapTechnicalAdminService.php',
            'app/Domains/Employees/Actions/UpdateEmployeeBankDetails.php',
            'app/Domains/Employees/Filament/Resources/Employees/Pages/ManageEmployeeBankDetails.php',
        ];
        $allowedAuditPrefixes = [
            'App\\Shared\\Audit\\Contracts\\',
            'App\\Shared\\Audit\\Data\\',
            'App\\Shared\\Audit\\Enums\\',
        ];
        $violations = [];

        foreach ($producerPaths as $relativePath) {
            $path = base_path($relativePath);

            foreach ($extractor->referencesInFile($path, 'App\\Shared\\Audit') as $reference) {
                $allowed = false;

                foreach ($allowedAuditPrefixes as $prefix) {
                    if (str_starts_with($reference, $prefix)) {
                        $allowed = true;

                        break;
                    }
                }

                if (! $allowed) {
                    $violations[] = "Référence Audit interne interdite {$reference} dans {$relativePath}";
                }
            }

            foreach ($extractor->referencesInFile($path, 'Spatie\\Activitylog') as $reference) {
                $violations[] = "Référence Spatie interdite {$reference} dans {$relativePath}";
            }

            $contents = file_get_contents($path);

            if ($contents !== false && str_contains($contents, 'activity_log')) {
                $violations[] = "Table activity_log référencée directement dans {$relativePath}";
            }
        }

        $this->assertSame([], $violations, implode(PHP_EOL, $violations));
    }

    /**
     * @return list<string>
     */
    private function debugBacktraceCallsInCode(string $code): array
    {
        $calls = [];

        foreach (token_get_all($code) as $token) {
            if (! is_array($token)) {
                continue;
            }

            [$id, $text] = $token;

            if ($id === T_STRING && strtolower($text) === 'debug_backtrace') {
                $calls[] = $text;

                continue;
            }

            if (! in_array($id, [T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED, T_NAME_RELATIVE], true)) {
                continue;
            }

            $normalized = strtolower(ltrim($text, '\\'));

            if ($normalized === 'debug_backtrace' || str_ends_with($normalized, '\\debug_backtrace')) {
                $calls[] = $text;
            }
        }

        return $calls;
    }

    private function normalizePath(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    public function test_audit_filament_uses_existing_authorization_and_exposes_no_write_mechanism(): void
    {
        $extractor = new PhpReferenceExtractor;
        $policyPath = app_path('Shared/Audit/Policies/AuditActivityPolicy.php');
        $authorizationReferences = $extractor->referencesInFile($policyPath, 'App\\Shared\\Authorization');

        $this->assertContains(AuthorizationService::class, $authorizationReferences);
        $this->assertContains(SystemRole::class, $authorizationReferences);

        $forbiddenActionClasses = [
            'CreateAction',
            'EditAction',
            'DeleteAction',
            'DeleteBulkAction',
            'ForceDeleteAction',
            'ForceDeleteBulkAction',
            'RestoreAction',
            'RestoreBulkAction',
        ];

        $forbiddenMethods = [
            'create',
            'save',
            'update',
            'delete',
            'forceDelete',
            'restore',
            'insert',
            'insertGetId',
            'upsert',
            'updateOrInsert',
            'truncate',
        ];

        $violations = [];
        $files = Finder::create()
            ->files()
            ->in(app_path('Shared/Audit/Filament'))
            ->name('*.php')
            ->sortByName();

        foreach ($files as $file) {
            $path = $file->getRealPath() ?: $file->getPathname();
            $code = file_get_contents($path);

            if ($code === false) {
                continue;
            }

            $tokens = token_get_all($code);

            foreach ($tokens as $index => $token) {
                if (! is_array($token)) {
                    continue;
                }

                if ($token[0] === T_STRING) {
                    if (in_array($token[1], $forbiddenActionClasses, true)) {
                        $violations[] = "Classe d'action interdite {$token[1]} dans {$path}";
                    }

                    if (in_array($token[1], ['skipAuthorization', 'shouldSkipAuthorization'], true)) {
                        $violations[] = "Contournement d'autorisation interdit {$token[1]} dans {$path}";
                    }
                }

                if ($token[0] !== T_OBJECT_OPERATOR && $token[0] !== T_NULLSAFE_OBJECT_OPERATOR) {
                    continue;
                }

                $nextIndex = $index + 1;

                while (isset($tokens[$nextIndex]) && is_array($tokens[$nextIndex]) && in_array($tokens[$nextIndex][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $nextIndex++;
                }

                $next = $tokens[$nextIndex] ?? null;

                if (is_array($next) && $next[0] === T_STRING && in_array($next[1], $forbiddenMethods, true)) {
                    $violations[] = "Méthode d'écriture interdite ->{$next[1]}() dans {$path}";
                }
            }
        }

        $this->assertSame([], array_values(array_unique($violations)), implode(PHP_EOL, array_values(array_unique($violations))));
    }
}
