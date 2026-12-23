<?php

namespace App\Shared\Audit\Data;

final readonly class AuditDiagnosticCheck
{
    public function __construct(
        public string $key,
        public string $label,
        public ?bool $ok,
        public bool $required,
        public string $summary,
        public ?float $durationMs = null,
    ) {}

    public function statusLabel(): string
    {
        return match ($this->ok) {
            true => 'OK',
            false => 'ÉCHEC',
            null => 'NON ÉVALUÉ',
        };
    }

    public function failed(): bool
    {
        return $this->required && $this->ok === false;
    }
}
