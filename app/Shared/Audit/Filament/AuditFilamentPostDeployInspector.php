<?php

namespace App\Shared\Audit\Filament;

use App\Models\User;
use App\Shared\Audit\Contracts\AuditPostDeployFilamentInspector;
use App\Shared\Audit\Data\AuditPostDeployResult;
use App\Shared\Audit\Enums\AuditPostDeployStatus;
use App\Shared\Audit\Filament\Resources\AuditActivities\AuditActivityResource;
use App\Shared\Audit\Models\AuditActivity;
use App\Shared\Audit\Policies\AuditActivityPolicy;
use App\Shared\Authorization\Contracts\AuthorizationService;
use App\Shared\Authorization\Enums\SystemRole;
use App\Support\Filament\PanelAccess;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Throwable;

final class AuditFilamentPostDeployInspector implements AuditPostDeployFilamentInspector
{
    /**
     * @return list<AuditPostDeployResult>
     */
    public function inspect(): array
    {
        return [
            $this->measure('filament_panel', 'filament', true, fn (): AuditPostDeployResult => $this->inspectPanel()),
            $this->measure('filament_authorization', 'authorization', true, fn (): AuditPostDeployResult => $this->inspectAuthorization()),
        ];
    }

    private function inspectPanel(): AuditPostDeployResult
    {
        try {
            $panel = app(PanelRegistry::class)->get(PanelAccess::ADMIN);

            if (! $panel instanceof Panel) {
                return $this->result(
                    'filament_panel',
                    'filament',
                    AuditPostDeployStatus::Failed,
                    true,
                    'Panel d’administration Filament introuvable.',
                );
            }

            if ($panel->getId() !== PanelAccess::ADMIN || $panel->getPath() !== PanelAccess::ADMIN) {
                return $this->result(
                    'filament_panel',
                    'filament',
                    AuditPostDeployStatus::Failed,
                    true,
                    'Configuration du panel d’administration incohérente.',
                );
            }

            if (! in_array(AuditActivityResource::class, $panel->getResources(), true)) {
                return $this->result(
                    'filament_panel',
                    'filament',
                    AuditPostDeployStatus::Failed,
                    true,
                    'Ressource Audit absente du panel d’administration.',
                );
            }

            return $this->result(
                'filament_panel',
                'filament',
                AuditPostDeployStatus::Passed,
                true,
                'Panel d’administration et ressource Audit enregistrés.',
            );
        } catch (Throwable $exception) {
            return $this->result(
                'filament_panel',
                'filament',
                AuditPostDeployStatus::Failed,
                true,
                'Vérification du panel impossible ('.class_basename($exception).').',
            );
        }
    }

    private function inspectAuthorization(): AuditPostDeployResult
    {
        try {
            $policy = Gate::getPolicyFor(AuditActivity::class);

            if (! $policy instanceof AuditActivityPolicy) {
                return $this->result(
                    'filament_authorization',
                    'authorization',
                    AuditPostDeployStatus::Failed,
                    true,
                    'Politique d’accès Audit absente ou incorrecte.',
                );
            }

            $guest = new User;

            if (
                Gate::forUser($guest)->allows('viewAny', AuditActivity::class)
                || Gate::forUser($guest)->allows('view', new AuditActivity)
            ) {
                return $this->result(
                    'filament_authorization',
                    'authorization',
                    AuditPostDeployStatus::Failed,
                    true,
                    'Protection d’autorisation Audit permissive.',
                );
            }

            $syntheticAdmin = new User;
            $syntheticOther = new User;
            $policyWithStub = new AuditActivityPolicy(
                $this->authorizationStub($syntheticAdmin),
            );

            $allowed = $policyWithStub->viewAny($syntheticAdmin)
                && $policyWithStub->view($syntheticAdmin, new AuditActivity);
            $denied = ! $policyWithStub->viewAny($syntheticOther)
                && ! $policyWithStub->view($syntheticOther, new AuditActivity);
            $syntheticGate = Gate::forUser($syntheticAdmin);
            $writesDenied = $syntheticGate->denies('create', AuditActivity::class)
                && $syntheticGate->denies('update', new AuditActivity)
                && $syntheticGate->denies('delete', new AuditActivity);

            if (! $allowed || ! $denied || ! $writesDenied) {
                return $this->result(
                    'filament_authorization',
                    'authorization',
                    AuditPostDeployStatus::Failed,
                    true,
                    'Politique d’accès Audit non conforme aux rôles techniques.',
                );
            }

            try {
                $actualAdmin = User::query()
                    ->whereHas('role', function (Builder $query): void {
                        $query->where('code', SystemRole::TechnicalAdmin->value);
                    })
                    ->first();

                $actualNonAdmin = User::query()
                    ->whereHas('role', function (Builder $query): void {
                        $query->where('code', '!=', SystemRole::TechnicalAdmin->value);
                    })
                    ->first();
            } catch (Throwable) {
                $actualAdmin = null;
                $actualNonAdmin = null;
            }

            if (
                $actualAdmin instanceof User
                && ! Gate::forUser($actualAdmin)->allows('viewAny', AuditActivity::class)
            ) {
                return $this->result(
                    'filament_authorization',
                    'authorization',
                    AuditPostDeployStatus::Failed,
                    true,
                    'Un technical_admin existant est refusé sur le journal Audit.',
                );
            }

            if (
                $actualNonAdmin instanceof User
                && Gate::forUser($actualNonAdmin)->allows('viewAny', AuditActivity::class)
            ) {
                return $this->result(
                    'filament_authorization',
                    'authorization',
                    AuditPostDeployStatus::Failed,
                    true,
                    'Un utilisateur non technical_admin accède au journal Audit.',
                );
            }

            return $this->result(
                'filament_authorization',
                'authorization',
                AuditPostDeployStatus::Passed,
                true,
                'Accès au journal Audit réservé au profil technical_admin.',
            );
        } catch (Throwable $exception) {
            return $this->result(
                'filament_authorization',
                'authorization',
                AuditPostDeployStatus::Failed,
                true,
                'Vérification des autorisations impossible ('.class_basename($exception).').',
            );
        }
    }

    private function authorizationStub(User $allowedUser): AuthorizationService
    {
        return new class($allowedUser) implements AuthorizationService
        {
            public function __construct(
                private readonly User $allowedUser,
            ) {}

            public function hasPermission(User $user, string $permission): bool
            {
                return false;
            }

            public function authorize(User $user, string $permission): void
            {
                throw new AuthorizationException;
            }

            public function hasRole(User $user, string $roleCode): bool
            {
                return $user === $this->allowedUser
                    && $roleCode === SystemRole::TechnicalAdmin->value;
            }
        };
    }

    /**
     * @param  callable(): AuditPostDeployResult  $callback
     */
    private function measure(
        string $id,
        string $category,
        bool $required,
        callable $callback,
    ): AuditPostDeployResult {
        $start = hrtime(true);
        $result = $callback();
        $durationMs = (hrtime(true) - $start) / 1_000_000;

        return $this->result(
            $id,
            $category,
            $result->status,
            $required,
            $result->summary,
            round($durationMs, 2),
        );
    }

    private function result(
        string $id,
        string $category,
        AuditPostDeployStatus $status,
        bool $required,
        string $summary,
        ?float $durationMs = null,
    ): AuditPostDeployResult {
        return new AuditPostDeployResult(
            id: $id,
            category: $category,
            status: $status,
            required: $required,
            summary: $summary,
            durationMs: $durationMs,
        );
    }
}
