<?php

namespace App\Shared\Authorization\Services;

use App\Models\User;
use App\Shared\Audit\Contracts\AuditTransactionManager;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Exceptions\TargetUserNotFoundException;
use App\Shared\Authorization\Exceptions\TechnicalAdminAlreadyExistsException;
use Closure;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

final class BootstrapTechnicalAdminService
{
    private const int TRANSACTION_ATTEMPTS = 5;

    public function __construct(
        private readonly SystemRoleLock $roles,
        private readonly AuditTransactionManager $auditTransactions,
        private readonly ConcurrencyErrorDetector $concurrency,
    ) {}

    public function bootstrap(string $email): User
    {
        $normalizedEmail = Str::lower(trim($email));

        if ($normalizedEmail === '') {
            throw new TargetUserNotFoundException;
        }

        return $this->runWithRetries(fn (): User => $this->auditTransactions->run(
            operation: function (ConnectionInterface $connection) use ($normalizedEmail): User {
                $technicalAdminRole = $this->roles->lock(SystemRole::TechnicalAdmin);

                $candidates = User::query()
                    ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($candidates->count() !== 1) {
                    throw new TargetUserNotFoundException;
                }

                $target = $candidates->first();

                if (! $target instanceof User) {
                    throw new TargetUserNotFoundException;
                }

                $technicalAdminExists = User::query()
                    ->where('role_id', $technicalAdminRole->getKey())
                    ->exists();

                if ($technicalAdminExists) {
                    throw new TechnicalAdminAlreadyExistsException;
                }

                $target->role_id = (int) $technicalAdminRole->getKey();
                $target->save();

                return $target->refresh();
            },
            successEvent: fn (User $updated): AuditEventData => new AuditEventData(
                action: 'authorization.role_assigned',
                actorType: AuditActorType::System,
                subjectType: User::class,
                subjectId: (int) $updated->getKey(),
                properties: [
                    'source' => 'cli',
                    'operation' => 'assign',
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
}
