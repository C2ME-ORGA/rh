<?php

namespace App\Shared\Audit\Policies;

use App\Models\User;
use App\Shared\Audit\Models\AuditActivity;
use App\Shared\Authorization\Contracts\AuthorizationService;
use App\Shared\Authorization\Enums\SystemRole;

/**
 * Politique d'accès au journal Audit.
 *
 * L'accès est strictement réservé au profil système technical_admin. Les
 * autres profils (management, employee, profils personnalisés, absence de
 * profil) sont refusés par défaut. Toute opération d'écriture est refusée.
 */
final class AuditActivityPolicy
{
    public function __construct(
        private readonly AuthorizationService $authorization,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->isTechnicalAdmin($user);
    }

    public function view(User $user, AuditActivity $auditActivity): bool
    {
        return $this->isTechnicalAdmin($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, AuditActivity $auditActivity): bool
    {
        return false;
    }

    public function delete(User $user, AuditActivity $auditActivity): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function restore(User $user, AuditActivity $auditActivity): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }

    public function forceDelete(User $user, AuditActivity $auditActivity): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }

    public function replicate(User $user, AuditActivity $auditActivity): bool
    {
        return false;
    }

    public function reorder(User $user): bool
    {
        return false;
    }

    private function isTechnicalAdmin(User $user): bool
    {
        return $this->authorization->hasRole($user, SystemRole::TechnicalAdmin->value);
    }
}
