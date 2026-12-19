<?php

namespace Tests\Feature\Architecture;

use Illuminate\Support\Facades\File;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Tests\Fixtures\Architecture\SampleDomain\Contracts\LeaveApprovalService;
use Tests\Fixtures\Architecture\SampleDomain\Contracts\ValidatedHoursQuery;
use Tests\Fixtures\Architecture\SampleDomain\Data\ValidatedHoursData;
use Tests\Fixtures\Architecture\SampleDomain\Queries\EloquentValidatedHoursQuery;
use Tests\Fixtures\Architecture\SampleDomain\Services\DefaultLeaveApprovalService;
use Tests\Support\Architecture\ArchitectureRules;
use Tests\Support\Architecture\PhpReferenceExtractor;
use Tests\TestCase;

class ContractsConventionTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function contractViolations(string $contractsPath, string $domainNamespace): array
    {
        if (! is_dir($contractsPath)) {
            return [];
        }

        $violations = [];
        $extractor = new PhpReferenceExtractor;

        foreach (Finder::create()->files()->in($contractsPath)->name('*.php')->sortByName() as $file) {
            $path = $file->getRealPath() ?: $file->getPathname();
            $relative = str_replace(DIRECTORY_SEPARATOR, '\\', $file->getRelativePathname());
            $relativeWithoutExtension = substr($relative, 0, -4);
            $shortName = basename(str_replace('\\', '/', $relativeWithoutExtension));
            $class = trim($domainNamespace, '\\').'\\Contracts\\'.$relativeWithoutExtension;
            $subNamespaces = explode('\\', $relativeWithoutExtension);
            array_pop($subNamespaces);
            $expectedNamespace = trim($domainNamespace, '\\').'\\Contracts'.(
                $subNamespaces === [] ? '' : '\\'.implode('\\', $subNamespaces)
            );

            if (! preg_match('/(Query|Service)$/', $shortName)) {
                $violations[] = "Contrat {$class} : le nom doit se terminer par Query ou Service";
            }

            if (! interface_exists($class)) {
                $violations[] = "Contrat {$class} : doit être une interface autoloadable PSR-4";

                continue;
            }

            $reflection = new ReflectionClass($class);

            if (! $reflection->isInterface()) {
                $violations[] = "Contrat {$class} : doit être une interface";
            }

            if ($reflection->getNamespaceName() !== rtrim(str_replace('/', '\\', $expectedNamespace), '\\')) {
                $violations[] = "Contrat {$class} : namespace incohérent avec le chemin PSR-4";
            }

            if (realpath((string) $reflection->getFileName()) !== realpath($path)) {
                $violations[] = "Contrat {$class} : fichier chargé incohérent avec le chemin attendu";
            }

            if ($extractor->referencesInFile($path, 'Illuminate\\Database\\Eloquent') !== []) {
                $violations[] = "Contrat {$class} : ne doit pas dépendre d'Eloquent";
            }

            $contents = file_get_contents($path) ?: '';

            if (preg_match('/\\\\Models(?:\\\\|;)/', $contents) === 1) {
                $violations[] = "Contrat {$class} : ne doit pas référencer un modèle métier";
            }
        }

        return $violations;
    }

    public function test_real_domains_have_no_contract_convention_violations(): void
    {
        $violations = [];

        foreach (File::directories(app_path('Domains')) as $domainPath) {
            $domain = basename($domainPath);
            $violations = [
                ...$violations,
                ...$this->contractViolations(
                    $domainPath.DIRECTORY_SEPARATOR.'Contracts',
                    "App\\Domains\\{$domain}",
                ),
            ];
        }

        $this->assertSame([], $violations, implode(PHP_EOL, $violations));
    }

    public function test_fixture_contracts_follow_naming_psr4_and_eloquent_isolation_rules(): void
    {
        $violations = $this->contractViolations(
            base_path('tests/Fixtures/Architecture/SampleDomain/Contracts'),
            'Tests\\Fixtures\\Architecture\\SampleDomain',
        );

        $this->assertSame([], $violations, implode(PHP_EOL, $violations));
        $this->assertTrue(interface_exists(ValidatedHoursQuery::class));
        $this->assertTrue(interface_exists(LeaveApprovalService::class));
        $this->assertTrue(ArchitectureRules::isPublicNamespace('Contracts\\ValidatedHoursQuery'));
    }

    public function test_contract_violation_detector_flags_invalid_fixture(): void
    {
        $violations = $this->contractViolations(
            base_path('tests/Fixtures/Architecture/Violations/Contracts'),
            'Tests\\Fixtures\\Architecture\\Violations',
        );

        $this->assertNotEmpty($violations);
        $this->assertSame(1, count(array_filter(
            $violations,
            fn (string $violation): bool => str_contains($violation, 'Query ou Service'),
        )));
        $this->assertSame(1, count(array_filter(
            $violations,
            fn (string $violation): bool => str_contains($violation, 'dépendre d\'Eloquent'),
        )));
    }

    public function test_fixture_contract_implementations_are_resolved_by_the_container(): void
    {
        $this->assertTrue(class_exists(EloquentValidatedHoursQuery::class));
        $this->assertTrue(class_exists(DefaultLeaveApprovalService::class));
        $this->assertTrue(is_subclass_of(EloquentValidatedHoursQuery::class, ValidatedHoursQuery::class));
        $this->assertTrue(is_subclass_of(DefaultLeaveApprovalService::class, LeaveApprovalService::class));

        $this->app->bind(ValidatedHoursQuery::class, EloquentValidatedHoursQuery::class);
        $this->app->bind(LeaveApprovalService::class, DefaultLeaveApprovalService::class);

        $query = $this->app->make(ValidatedHoursQuery::class);
        $service = $this->app->make(LeaveApprovalService::class);

        $this->assertInstanceOf(EloquentValidatedHoursQuery::class, $query);
        $this->assertInstanceOf(DefaultLeaveApprovalService::class, $service);

        $data = $query->forEmployee(42);
        $this->assertInstanceOf(ValidatedHoursData::class, $data);
        $this->assertSame(42, $data->employeeId);
        $this->assertSame(7.5, $data->hours);

        $service->approve(10, 7);
        $this->assertSame([['leaveId' => 10, 'approverId' => 7]], $service->approvals);
    }
}
