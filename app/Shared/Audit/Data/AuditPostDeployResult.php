<?php

namespace App\Shared\Audit\Data;

use App\Shared\Audit\Enums\AuditPostDeployStatus;

final readonly class AuditPostDeployResult
{
    public function __construct(
        public string $id,
        public string $category,
        public AuditPostDeployStatus $status,
        public bool $required,
        public string $summary,
        public ?float $durationMs = null,
    ) {}

    /**
     * @return array{
     *     id: string,
     *     category: string,
     *     status: string,
     *     required: bool,
     *     summary: string,
     *     duration_ms: float|null
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'category' => $this->category,
            'status' => $this->status->value,
            'required' => $this->required,
            'summary' => $this->summary,
            'duration_ms' => $this->durationMs === null ? null : round($this->durationMs, 2),
        ];
    }
}
