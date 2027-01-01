<?php

namespace Tests\Support\Concurrency;

use InvalidArgumentException;

final readonly class ConcurrencyProfile
{
    private const string PROFILE_ENV = 'SQL_CONCURRENCY_PROFILE';

    private const array OVERRIDE_ENV = [
        'SQL_CONCURRENCY_REPETITIONS',
        'SQL_CONCURRENCY_WORKERS',
        'SQL_CONCURRENCY_DISTRIBUTIONS',
        'SQL_CONCURRENCY_PROCESS_TIMEOUT',
        'SQL_CONCURRENCY_GLOBAL_TIMEOUT',
        'SQL_CONCURRENCY_DETAILS',
    ];

    private function __construct(
        public string $name,
        public int $repetitions,
        public int $workers,
        public int $distributions,
        public int $processTimeoutSeconds,
        public int $globalTimeoutSeconds,
        public bool $details,
    ) {}

    public static function fromEnvironment(): self
    {
        $name = strtolower(self::environmentValue(self::PROFILE_ENV) ?? 'standard');

        if (! in_array($name, ['standard', 'stress'], true)) {
            throw new InvalidArgumentException('SQL_CONCURRENCY_PROFILE doit valoir standard ou stress.');
        }

        if ($name === 'standard') {
            foreach (self::OVERRIDE_ENV as $variable) {
                if (self::environmentValue($variable) !== null) {
                    throw new InvalidArgumentException(
                        'Les paramètres de volume SQL_CONCURRENCY_* ne sont permis que dans le profil stress.',
                    );
                }
            }

            return new self(
                name: 'standard',
                repetitions: 1,
                workers: 10,
                distributions: 20,
                processTimeoutSeconds: 30,
                globalTimeoutSeconds: 120,
                details: false,
            );
        }

        $repetitions = self::boundedInteger('SQL_CONCURRENCY_REPETITIONS', 5, 1, 50);
        $workers = self::boundedInteger('SQL_CONCURRENCY_WORKERS', 16, 2, 64);
        $distributions = self::boundedInteger('SQL_CONCURRENCY_DISTRIBUTIONS', 40, 20, 100);
        $processTimeout = self::boundedInteger('SQL_CONCURRENCY_PROCESS_TIMEOUT', 60, 5, 120);
        $globalTimeout = self::boundedInteger('SQL_CONCURRENCY_GLOBAL_TIMEOUT', 300, 30, 600);
        $details = self::booleanValue('SQL_CONCURRENCY_DETAILS', true);

        if ($globalTimeout < $processTimeout) {
            throw new InvalidArgumentException(
                'SQL_CONCURRENCY_GLOBAL_TIMEOUT doit être supérieur ou égal à SQL_CONCURRENCY_PROCESS_TIMEOUT.',
            );
        }

        return new self(
            name: 'stress',
            repetitions: $repetitions,
            workers: $workers,
            distributions: $distributions,
            processTimeoutSeconds: $processTimeout,
            globalTimeoutSeconds: $globalTimeout,
            details: $details,
        );
    }

    /**
     * @return array{
     *     name: string,
     *     repetitions: int,
     *     workers: int,
     *     distributions: int,
     *     process_timeout_seconds: int,
     *     global_timeout_seconds: int,
     *     details: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'repetitions' => $this->repetitions,
            'workers' => $this->workers,
            'distributions' => $this->distributions,
            'process_timeout_seconds' => $this->processTimeoutSeconds,
            'global_timeout_seconds' => $this->globalTimeoutSeconds,
            'details' => $this->details,
        ];
    }

    private static function boundedInteger(string $name, int $default, int $minimum, int $maximum): int
    {
        $value = self::environmentValue($name);

        if ($value === null) {
            return $default;
        }

        if (preg_match('/^[0-9]+$/D', $value) !== 1) {
            throw new InvalidArgumentException("{$name} doit être un entier décimal.");
        }

        $integer = filter_var($value, FILTER_VALIDATE_INT);

        if ($integer === false || $integer < $minimum || $integer > $maximum) {
            throw new InvalidArgumentException(
                sprintf('%s doit être compris entre %d et %d.', $name, $minimum, $maximum),
            );
        }

        return $integer;
    }

    private static function booleanValue(string $name, bool $default): bool
    {
        $value = strtolower(self::environmentValue($name) ?? ($default ? 'true' : 'false'));

        return match ($value) {
            '1', 'true' => true,
            '0', 'false' => false,
            default => throw new InvalidArgumentException("{$name} doit valoir true, false, 1 ou 0."),
        };
    }

    private static function environmentValue(string $name): ?string
    {
        $value = getenv($name);

        if ($value === false) {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? null;
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
