<?php

namespace App\Shared\Audit\Data;

use Carbon\CarbonImmutable;

final readonly class AuditPostDeployReport
{
    /**
     * @param  list<AuditPostDeployResult>  $checks
     */
    public function __construct(
        public string $status,
        public bool $strict,
        public CarbonImmutable $generatedAt,
        public array $checks,
    ) {}

    /**
     * @return array{
     *     status: string,
     *     strict: bool,
     *     generated_at: string,
     *     checks: list<array{
     *         id: string,
     *         category: string,
     *         status: string,
     *         required: bool,
     *         summary: string,
     *         duration_ms: float|null
     *     }>
     * }
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'strict' => $this->strict,
            'generated_at' => $this->generatedAt->utc()->format('Y-m-d\TH:i:s\Z'),
            'checks' => array_map(
                static fn (AuditPostDeployResult $check): array => $check->toArray(),
                $this->checks,
            ),
        ];
    }

    public function exitCode(): int
    {
        return $this->status === 'failed' ? 1 : 0;
    }
}
