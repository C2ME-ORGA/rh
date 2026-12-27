<?php

namespace App\Shared\Authorization\Services;

use App\Models\User;
use App\Shared\Audit\Contracts\AuditTransactionManager;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Authorization\Contracts\AuthorizationService;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Exceptions\ActorNotAuthorizedException;
use App\Shared\Authorization\Exceptions\LastTechnicalAdminException;
use App\Shared\Authorization\Exceptions\RoleAlreadyAssignedException;
use App\Shared\Authorization\Exceptions\RoleNotAssignedException;
use App\Shared\Authorization\Exceptions\SelfRoleModificationException;
use App\Shared\Authorization\Exceptions\TargetUserNotFoundException;
use App\Shared\Authorization\Models\Role;
use App\Shared\Authorization\Support\AuthorizationPermissions;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use LogicException;
use Throwable;

final class RoleAssignmentService
{
    private const int TRANSACTION_ATTEMPTS = 5;

    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly SystemRoleLock $roles,
        private readonly AuditTransactionManager $auditTransactions,
        private readonly ConcurrencyErrorDetector $concurrency,
    ) {}

    public function assign(User $target, SystemRole $role): User
    {
        return $this->mutate(
            $target,
            $role,
            targetMustAlreadyHaveRole: false,
            action: 'authorization.role_assigned',
            operation: 'assign',
        );
    }

    public function change(User $target, SystemRole $role): User
    {
        return $this->mutate(
            $target,
            $role,
            targetMustAlreadyHaveRole: true,
            action: 'authorization.role_changed',
            operation: 'change',
        );
    }

    public function remove(User $target): User
    {
        return $this->mutate(
            $target,
            null,
            targetMustAlreadyHaveRole: true,
            action: 'authorization.role_removed',
            operation: 'remove',
        );
    }

    private function mutate(
        User $target,
        ?SystemRole $role,
        bool $targetMustAlreadyHaveRole,
        string $action,
        string $operation,
    ): User {
        $actorId = $this->authenticatedActorId();
        $ipAddress = app()->bound('request') ? request()->ip() : null;

        return $this->runWithRetries(fn (): User => $this->auditTransactions->run(
            operation: function (ConnectionInterface $connection) use ($actorId, $target, $role, $targetMustAlreadyHaveRole): User {
                $technicalAdminRole = $this->roles->lock(SystemRole::TechnicalAdmin);

                [$lockedActor, $lockedTarget] = $this->lockUsers($actorId, $target);

                $this->authorizeActor($lockedActor);

                if ((int) $lockedActor->getKey() === (int) $lockedTarget->getKey()) {
                    throw new SelfRoleModificationException;
                }

                $this->guardTargetRoleState($lockedTarget, $targetMustAlreadyHaveRole);

                $requestedRole = null;

                if ($role instanceof SystemRole) {
                    $requestedRole = $role === SystemRole::TechnicalAdmin
                        ? $technicalAdminRole
                        : $this->roles->lock($role);
                }

                $desiredRoleId = $requestedRole instanceof Role
                    ? (int) $requestedRole->getKey()
                    : null;

                $this->guardLastTechnicalAdmin($lockedTarget, $technicalAdminRole, $desiredRoleId);

                $lockedTarget->role_id = $desiredRoleId;
                $lockedTarget->save();

                return $lockedTarget->refresh();
            },
            successEvent: fn (User $updated): AuditEventData => new AuditEventData(
                action: $action,
                actorType: AuditActorType::User,
                actorId: $actorId,
                subjectType: User::class,
                subjectId: (int) $updated->getKey(),
                ipAddress: $ipAddress,
                properties: [
                    'source' => 'web',
                    'operation' => $operation,
                ],
            ),
        ));
    }

    /**
     * @param  Closure(): User  $callback
     */
    private function runWithRetries(Closure $callback): User
    {
        for ($attempt = 1; $attempt <= self::TRANSACTION_ATTEMPTS; $attempt++) {
            try {
                return $callback();
            } catch (Throwable $exception) {
                if ($attempt >= self::TRANSACTION_ATTEMPTS || ! $this->concurrency->causedByConcurrencyError($exception)) {
                    throw $exception;
                }
            }
        }

        throw new LogicException('Le nombre maximal de tentatives de transaction est incohérent.');
    }

    /**
     * @return array{0: User, 1: User}
     */
    private function lockUsers(int $actorId, User $target): array
    {
        $targetId = $this->requireTargetId($target);

        $ids = [$actorId, $targetId];
        sort($ids, SORT_NUMERIC);

        /** @var Collection<int, User> $users */
        $users = User::query()
            ->whereIn('id', array_values(array_unique($ids)))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (User $user): int => (int) $user->getKey());

        $lockedActor = $users->get($actorId);
        $lockedTarget = $users->get($targetId);

        if (! $lockedActor instanceof User) {
            throw new ActorNotAuthorizedException;
        }

        if (! $lockedTarget instanceof User) {
            throw new TargetUserNotFoundException;
        }

        return [$lockedActor, $lockedTarget];
    }

    private function authenticatedActorId(): int
    {
        $actor = Auth::user();

        if (! $actor instanceof User) {
            throw new ActorNotAuthorizedException;
        }

        $actorId = $this->positiveIntegerKey($actor->getKey());

        if ($actorId === null) {
            throw new ActorNotAuthorizedException;
        }

        return $actorId;
    }

    private function requireTargetId(User $target): int
    {
        $targetId = $this->positiveIntegerKey($target->getKey());

        if ($targetId === null) {
            throw new TargetUserNotFoundException;
        }

        return $targetId;
    }

    private function positiveIntegerKey(mixed $key): ?int
    {
        $validated = filter_var($key, FILTER_VALIDATE_INT);

        if ($validated === false || $validated <= 0) {
            return null;
        }

        return $validated;
    }

    private function authorizeActor(User $actor): void
    {
        try {
            $this->authorization->authorize($actor, AuthorizationPermissions::ASSIGNMENTS_MANAGE);
        } catch (AuthorizationException) {
            throw new ActorNotAuthorizedException;
        }
    }

    private function guardTargetRoleState(User $target, bool $targetMustAlreadyHaveRole): void
    {
        if ($targetMustAlreadyHaveRole && $target->role_id === null) {
            throw new RoleNotAssignedException;
        }

        if (! $targetMustAlreadyHaveRole && $target->role_id !== null) {
            throw new RoleAlreadyAssignedException;
        }
    }

    private function guardLastTechnicalAdmin(
        User $target,
        Role $technicalAdminRole,
        ?int $desiredRoleId,
    ): void {
        $isTechnicalAdmin = (int) $target->role_id === (int) $technicalAdminRole->getKey();
        $remainsTechnicalAdmin = $desiredRoleId === (int) $technicalAdminRole->getKey();

        if (! $isTechnicalAdmin || $remainsTechnicalAdmin) {
            return;
        }

        $technicalAdminCount = User::query()
            ->where('role_id', $technicalAdminRole->getKey())
            ->count();

        if ($technicalAdminCount <= 1) {
            throw new LastTechnicalAdminException;
        }
    }
}
