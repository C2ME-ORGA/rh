<?php

namespace App\Listeners;

use App\Models\User;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Enums\AuditFailureReason;
use App\Shared\Audit\Enums\AuditOutcome;
use App\Support\Filament\Auth\AuditLogin;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AuditAuthenticationListener
{
    private const string CORRELATION_ATTRIBUTE = 'audit_correlation_id';

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function handleLogin(Login $event): void
    {
        $user = $this->resolveUser($event->user);

        if (! $user instanceof User) {
            return;
        }

        try {
            $this->audit->record(new AuditEventData(
                action: 'authentication.login_succeeded',
                actorType: AuditActorType::User,
                actorId: $this->userId($user),
                subjectType: User::class,
                subjectId: $this->userId($user),
                ipAddress: $this->ipAddress(),
                properties: [
                    'source' => 'web',
                    'operation' => 'login',
                ],
            ));
        } catch (Throwable $exception) {
            $this->invalidateAuthenticationAfterAuditFailure(
                $event->guard,
                unqueueRecallerCookie: true,
            );

            throw $exception;
        }
    }

    public function handleFailed(Failed $event): void
    {
        $request = app()->bound('request') ? request() : null;
        $failureReason = AuditFailureReason::AuthenticationFailed;

        if ($request !== null && $request->attributes->get(AuditLogin::PANEL_ACCESS_DENIED_ATTRIBUTE) === true) {
            $failureReason = AuditFailureReason::AuthorizationDenied;
        }

        $request?->attributes->remove(AuditLogin::PANEL_ACCESS_DENIED_ATTRIBUTE);

        $this->audit->record(new AuditEventData(
            action: 'authentication.login_failed',
            actorType: AuditActorType::Anonymous,
            outcome: AuditOutcome::Failure,
            failureReason: $failureReason,
            ipAddress: $this->ipAddress(),
            properties: [
                'source' => 'web',
                'operation' => 'login',
            ],
        ));
    }

    public function handlePasswordReset(PasswordReset $event): void
    {
        $user = $this->resolveUser($event->user);

        if (! $user instanceof User) {
            return;
        }

        $this->audit->record(new AuditEventData(
            action: 'authentication.password_reset_succeeded',
            actorType: AuditActorType::User,
            actorId: $this->userId($user),
            subjectType: User::class,
            subjectId: $this->userId($user),
            ipAddress: $this->ipAddress(),
            properties: [
                'source' => 'web',
                'operation' => 'password_reset',
            ],
        ));
    }

    public function handleLogout(Logout $event): void
    {
        $this->recordLogout($event->user, $event->guard);
    }

    public function handleCurrentDeviceLogout(CurrentDeviceLogout $event): void
    {
        $this->recordLogout($event->user, $event->guard);
    }

    private function recordLogout(?Authenticatable $user, string $guardName): void
    {
        $user = $this->resolveUser($user);

        if (! $user instanceof User) {
            return;
        }

        try {
            $this->audit->record(new AuditEventData(
                action: 'authentication.logout',
                actorType: AuditActorType::User,
                actorId: $this->userId($user),
                subjectType: User::class,
                subjectId: $this->userId($user),
                ipAddress: $this->ipAddress(),
                properties: [
                    'source' => 'web',
                    'operation' => 'logout',
                ],
            ));
        } catch (Throwable $exception) {
            // La déconnexion native a déjà retiré l'identité et préparé
            // l'expiration du cookie de mémorisation avant l'événement. On
            // termine tout de même l'invalidation locale de session et le
            // renouvellement CSRF avant de propager l'échec Audit.
            $this->invalidateAuthenticationAfterAuditFailure(
                $guardName,
                unqueueRecallerCookie: false,
            );

            throw $exception;
        }
    }

    private function resolveUser(?Authenticatable $user): ?User
    {
        return $user instanceof User ? $user : null;
    }

    private function userId(User $user): int
    {
        $id = filter_var($user->getKey(), FILTER_VALIDATE_INT);

        if ($id === false || $id < 1) {
            throw new \LogicException('Un événement Audit d’authentification exige un utilisateur avec un identifiant positif.');
        }

        return $id;
    }

    private function ipAddress(): ?string
    {
        return app()->bound('request') ? request()->ip() : null;
    }

    private function invalidateAuthenticationAfterAuditFailure(
        string $guardName,
        bool $unqueueRecallerCookie,
    ): void {
        if ($unqueueRecallerCookie) {
            try {
                $guard = Auth::guard($guardName);

                if ($guard instanceof SessionGuard) {
                    $guard->getCookieJar()->unqueue($guard->getRecallerName());
                }
            } catch (Throwable $cleanupException) {
                $this->reportCleanupFailure('recaller_cookie', $cleanupException);
            }
        }

        try {
            Auth::forgetGuards();
        } catch (Throwable $cleanupException) {
            $this->reportCleanupFailure('guards', $cleanupException);
        }

        try {
            if (app()->bound('session')) {
                $session = app('session')->driver();
                $session->invalidate();
                $session->regenerateToken();
            }
        } catch (Throwable $cleanupException) {
            $this->reportCleanupFailure('session', $cleanupException);
        }
    }

    private function reportCleanupFailure(string $step, Throwable $exception): void
    {
        $context = [
            'cleanup_step' => $step,
            'exception_class' => $exception::class,
        ];

        $correlationId = $this->correlationId();

        if ($correlationId !== null) {
            $context['correlation_id'] = $correlationId;
        }

        Log::warning('audit_authentication_cleanup_failed', $context);
    }

    private function correlationId(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }

        // Attribut public posé par le middleware Audit ; le listener reste
        // limité aux namespaces Audit publics par la règle d’isolation.
        $correlationId = request()->attributes->get(self::CORRELATION_ATTRIBUTE);

        return is_string($correlationId) && $correlationId !== ''
            ? $correlationId
            : null;
    }
}
