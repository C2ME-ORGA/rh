<?php

namespace Tests\Feature\Architecture;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionType;
use Symfony\Component\Finder\Finder;
use Tests\Fixtures\Architecture\SampleDomain\Data\ValidatedHoursData;
use Tests\Support\Architecture\PhpReferenceExtractor;
use Tests\TestCase;

class DtoConventionTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function dtoViolations(string $dataPath, string $domainNamespace): array
    {
        if (! is_dir($dataPath)) {
            return [];
        }

        $violations = [];
        $extractor = new PhpReferenceExtractor;

        foreach (Finder::create()->files()->in($dataPath)->name('*.php')->sortByName() as $file) {
            $path = $file->getRealPath() ?: $file->getPathname();
            $relative = str_replace(DIRECTORY_SEPARATOR, '\\', $file->getRelativePathname());
            $relativeWithoutExtension = substr($relative, 0, -4);
            $shortName = basename(str_replace('\\', '/', $relativeWithoutExtension));
            $class = trim($domainNamespace, '\\').'\\Data\\'.$relativeWithoutExtension;

            if (! str_ends_with($shortName, 'Data')) {
                $violations[] = "DTO {$class} : le nom doit se terminer par Data";
            }

            if (! class_exists($class)) {
                $violations[] = "DTO {$class} : classe autoloadable introuvable";

                continue;
            }

            $reflection = new ReflectionClass($class);

            if (! $reflection->isFinal()) {
                $violations[] = "DTO {$class} : doit être final";
            }

            if (! $reflection->isReadOnly()) {
                $violations[] = "DTO {$class} : doit être readonly";
            }

            if ($extractor->referencesInFile($path, 'Illuminate\\Database\\Eloquent') !== []) {
                $violations[] = "DTO {$class} : ne doit pas dépendre d'Eloquent";
            }

            $contents = file_get_contents($path) ?: '';

            if (preg_match('/\\\\Models(?:\\\\|;)/', $contents) === 1) {
                $violations[] = "DTO {$class} : ne doit pas référencer un modèle métier";
            }

            foreach ($reflection->getProperties() as $property) {
                if (! $property->isReadOnly()) {
                    $violations[] = "DTO {$class} : propriété mutable \${$property->getName()}";
                }

                foreach ($this->eloquentTypeViolations($property->getType()) as $typeViolation) {
                    $violations[] = "DTO {$class} : propriété \${$property->getName()} dépend d'Eloquent ({$typeViolation})";
                }
            }
        }

        return $violations;
    }

    /**
     * @return list<string>
     */
    private function eloquentTypeViolations(?ReflectionType $type): array
    {
        if ($type === null) {
            return [];
        }

        if ($type instanceof ReflectionNamedType) {
            $name = $type->getName();
            $isEloquent = str_starts_with($name, 'Illuminate\\Database\\Eloquent\\')
                || str_contains($name, '\\Models\\')
                || (class_exists($name) && is_subclass_of($name, Model::class));

            return $isEloquent ? [$name] : [];
        }

        $violations = [];

        foreach ($type->getTypes() as $innerType) {
            $violations = [...$violations, ...$this->eloquentTypeViolations($innerType)];
        }

        return $violations;
    }

    public function test_real_domain_dtos_have_no_convention_violations(): void
    {
        $violations = [];

        foreach (File::directories(app_path('Domains')) as $domainPath) {
            $domain = basename($domainPath);
            $violations = [
                ...$violations,
                ...$this->dtoViolations(
                    $domainPath.DIRECTORY_SEPARATOR.'Data',
                    "App\\Domains\\{$domain}",
                ),
            ];
        }

        $this->assertSame([], $violations, implode(PHP_EOL, $violations));
    }

    public function test_fixture_dto_is_final_readonly_and_has_no_mutable_or_eloquent_dependency(): void
    {
        $dataPath = base_path('tests/Fixtures/Architecture/SampleDomain/Data');
        $violations = $this->dtoViolations(
            $dataPath,
            'Tests\\Fixtures\\Architecture\\SampleDomain',
        );

        $this->assertSame([], $violations, implode(PHP_EOL, $violations));

        $reflection = new ReflectionClass(ValidatedHoursData::class);

        $this->assertTrue($reflection->isFinal());
        $this->assertTrue($reflection->isReadOnly());

        foreach ($reflection->getProperties() as $property) {
            $this->assertTrue($property->isReadOnly());
        }
    }

    public function test_dto_violation_detector_flags_mutable_non_readonly_fixture(): void
    {
        $violations = $this->dtoViolations(
            base_path('tests/Fixtures/Architecture/Violations/Data'),
            'Tests\\Fixtures\\Architecture\\Violations',
        );

        $this->assertNotEmpty($violations);
        $this->assertSame(1, count(array_filter(
            $violations,
            fn (string $violation): bool => str_contains($violation, 'doit être final'),
        )));
        $this->assertSame(1, count(array_filter(
            $violations,
            fn (string $violation): bool => str_contains($violation, 'doit être readonly'),
        )));
        $this->assertSame(1, count(array_filter(
            $violations,
            fn (string $violation): bool => str_contains($violation, 'propriété mutable'),
        )));
    }
}
