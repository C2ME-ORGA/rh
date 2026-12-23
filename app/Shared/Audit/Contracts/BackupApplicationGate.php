<?php

namespace App\Shared\Audit\Contracts;

interface BackupApplicationGate
{
    public function pause(): void;

    public function resume(): void;

    public function verifyResumed(): bool;

    public function isPaused(): bool;

    /**
     * Limites opérationnelles connues de la porte de capture (requêtes en
     * cours, scheduler, écrivains externes, contrôles workers non configurés).
     *
     * @return list<string>
     */
    public function operationalLimits(): array;

    /**
     * Erreurs secondaires rencontrées pendant la dernière reprise ou le
     * rollback d'une pause.
     *
     * @return list<array{stage: string, message: string}>
     */
    public function lastResumeErrors(): array;
}
