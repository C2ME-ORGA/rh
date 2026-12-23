<?php

namespace Tests\Feature\Shared\Authorization;

use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Exceptions\ActorNotAuthorizedException;
use App\Shared\Authorization\Exceptions\IncoherentSystemRoleException;
use App\Shared\Authorization\Exceptions\LastTechnicalAdminException;
use App\Shared\Authorization\Exceptions\RoleAlreadyAssignedException;
use App\Shared\Authorization\Exceptions\RoleNotAssignedException;
use App\Shared\Authorization\Exceptions\RoleNotFoundException;
use App\Shared\Authorization\Exceptions\SelfRoleModificationException;
use App\Shared\Authorization\Exceptions\TargetUserNotFoundException;
use App\Shared\Authorization\Models\Permission;
use App\Shared\Authorization\Models\Role;
use App\Shared\Authorization\Services\RoleAssignmentService;
use App\Shared\Authorization\Support\AuthorizationPermissions;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Error;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class RoleAssignmentServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rollBackOpenDatabaseTransactions();
        $this->seed(AuthorizationSeeder::class);
    }

    public function test_assign_attaches_system_profile_to_another_user(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $target = User::factory()->create();

        $this->actingAs($actor);

        $updated = $this->service()->assign($target, SystemRole::Management);

        $this->assertSame($this->roleId(SystemRole::Management), $updated->role_id);
        $this->assertSame($this->roleId(SystemRole::Management), $target->fresh()?->role_id);
    }

    public function test_change_replaces_existing_profile(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $target = $this->userWithRole(SystemRole::Management, 'manager@example.test');

        $this->actingAs($actor);

        $updated = $this->service()->change($target, SystemRole::Employee);

        $this->assertSame($this->roleId(SystemRole::Employee), $updated->role_id);
        $this->assertSame($this->roleId(SystemRole::Employee), $target->fresh()?->role_id);
    }

    public function test_assign_refuses_target_with_existing_profile_without_modifying_role_id(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $target = $this->userWithRole(SystemRole::Management, 'manager@example.test');
        $originalRoleId = $this->roleId(SystemRole::Management);

        $this->actingAs($actor);

        try {
            $this->service()->assign($target, SystemRole::Employee);
            $this->fail('Une attribution ne doit jamais remplacer un profil existant.');
        } catch (RoleAlreadyAssignedException $exception) {
            $this->assertSame('Cet utilisateur possède déjà un profil attribué.', $exception->getMessage());
            $this->assertSame($originalRoleId, $target->fresh()?->role_id);
        }
    }

    public function test_change_refuses_target_without_profile_without_modifying_role_id(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $target = User::factory()->create();

        $this->actingAs($actor);

        try {
            $this->service()->change($target, SystemRole::Employee);
            $this->fail('Un changement ne doit jamais transformer implicitement une attribution.');
        } catch (RoleNotAssignedException $exception) {
            $this->assertSame('Cet utilisateur ne possède aucun profil attribué.', $exception->getMessage());
            $this->assertNull($target->fresh()?->role_id);
        }
    }

    public function test_assign_refuses_stale_target_when_profile_was_assigned_after_preparation(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $preparedTarget = User::factory()->create();
        $assignedRoleId = $this->roleId(SystemRole::Management);

        $this->assertNull($preparedTarget->role_id);

        DB::table('users')
            ->where('id', $preparedTarget->getKey())
            ->update(['role_id' => $assignedRoleId]);

        $this->actingAs($actor);

        try {
            $this->service()->assign($preparedTarget, SystemRole::Employee);
            $this->fail('L’attribution doit relire l’état verrouillé de la cible dans la transaction.');
        } catch (RoleAlreadyAssignedException) {
            $this->assertSame($assignedRoleId, $preparedTarget->fresh()?->role_id);
        }
    }

    public function test_change_refuses_stale_target_when_profile_was_removed_after_preparation(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $preparedTarget = $this->userWithRole(SystemRole::Employee, 'employee@example.test');

        $this->assertSame($this->roleId(SystemRole::Employee), $preparedTarget->role_id);

        DB::table('users')
            ->where('id', $preparedTarget->getKey())
            ->update(['role_id' => null]);

        $this->actingAs($actor);

        try {
            $this->service()->change($preparedTarget, SystemRole::Management);
            $this->fail('Le changement doit relire l’état verrouillé de la cible dans la transaction.');
        } catch (RoleNotAssignedException) {
            $this->assertNull($preparedTarget->fresh()?->role_id);
        }
    }

    public function test_remove_clears_profile(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $target = $this->userWithRole(SystemRole::Employee, 'employee@example.test');

        $this->actingAs($actor);

        $updated = $this->service()->remove($target);

        $this->assertNull($updated->role_id);
        $this->assertNull($target->fresh()?->role_id);
    }

    public function test_remove_without_existing_profile_is_refused_without_modifying_role_id(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $target = User::factory()->create();

        $this->actingAs($actor);

        try {
            $this->service()->remove($target);
            $this->fail('Un retrait sans profil existant ne doit pas réussir silencieusement.');
        } catch (RoleNotAssignedException $exception) {
            $this->assertSame('Cet utilisateur ne possède aucun profil attribué.', $exception->getMessage());
            $this->assertNull($target->fresh()?->role_id);
        }
    }

    public function test_remove_refuses_stale_target_when_profile_was_removed_after_preparation(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $preparedTarget = $this->userWithRole(SystemRole::Employee, 'employee@example.test');

        DB::table('users')
            ->where('id', $preparedTarget->getKey())
            ->update(['role_id' => null]);

        $this->actingAs($actor);

        $userUpdates = 0;

        DB::listen(function ($query) use (&$userUpdates): void {
            if (str_starts_with(strtolower($query->sql), 'update "users"')) {
                $userUpdates++;
            }
        });

        try {
            $this->service()->remove($preparedTarget);
            $this->fail('Le retrait doit relire l’état verrouillé de la cible dans la transaction.');
        } catch (RoleNotAssignedException) {
            $this->assertSame(0, $userUpdates);
            $this->assertNull($preparedTarget->fresh()?->role_id);
        }
    }

    public function test_technical_admin_can_be_assigned_to_another_user(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $target = User::factory()->create(['email' => 'employee@example.test']);

        $this->actingAs($actor);

        $updated = $this->service()->assign($target, SystemRole::TechnicalAdmin);

        $this->assertSame($this->roleId(SystemRole::TechnicalAdmin), $updated->role_id);
        $this->assertSame($this->roleId(SystemRole::TechnicalAdmin), $target->fresh()?->role_id);
        $this->assertSame($this->roleId(SystemRole::TechnicalAdmin), $actor->fresh()?->role_id);
    }

    public function test_user_cannot_modify_own_profile(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');

        $this->actingAs($actor);

        $operations = [
            fn () => $this->service()->assign($actor, SystemRole::Employee),
            fn () => $this->service()->change($actor, SystemRole::Employee),
            fn () => $this->service()->remove($actor),
        ];

        foreach ($operations as $operation) {
            try {
                $operation();
                $this->fail('La modification de son propre profil aurait dû être refusée.');
            } catch (SelfRoleModificationException) {
                $this->assertSame($this->roleId(SystemRole::TechnicalAdmin), $actor->fresh()?->role_id);
            }
        }
    }

    public function test_unauthenticated_actor_is_refused(): void
    {
        $target = User::factory()->create();

        try {
            $this->service()->assign($target, SystemRole::Management);
            $this->fail('Un acteur non authentifié aurait dû être refusé.');
        } catch (ActorNotAuthorizedException) {
            $this->assertNull($target->fresh()?->role_id);
        }
    }

    public function test_forged_user_model_with_technical_admin_id_is_not_accepted_as_actor(): void
    {
        $admin = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $forgedActor = User::factory()->make(['id' => $admin->getKey()]);
        $target = User::factory()->create();

        try {
            $this->service()->assign($target, SystemRole::Management);
            $this->fail('Un modèle forgé non authentifié ne doit pas être accepté comme acteur.');
        } catch (ActorNotAuthorizedException) {
            $this->assertNull($target->fresh()?->role_id);
        }
    }

    public function test_public_methods_do_not_accept_any_actor_parameter(): void
    {
        $expectedParameters = [
            'assign' => ['target', 'role'],
            'change' => ['target', 'role'],
            'remove' => ['target'],
        ];

        foreach ($expectedParameters as $method => $expectedNames) {
            $parameterNames = array_map(
                static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
                (new ReflectionMethod(RoleAssignmentService::class, $method))->getParameters(),
            );

            $this->assertSame($expectedNames, $parameterNames);
            $this->assertNotContains('actor', $parameterNames);
            $this->assertNotContains('actorId', $parameterNames);
        }
    }

    public function test_actor_cannot_be_injected_through_an_extra_named_argument(): void
    {
        $admin = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $forgedActor = User::factory()->make(['id' => $admin->getKey()]);
        $target = User::factory()->create();

        $this->actingAs($admin);

        try {
            /** @phpstan-ignore-next-line Argument volontairement inconnu pour vérifier le refus PHP. */
            $this->service()->assign(target: $target, role: SystemRole::Management, actor: $forgedActor);
            $this->fail('La transmission directe d’un acteur aurait dû être rejetée.');
        } catch (Error) {
            $this->assertNull($target->fresh()?->role_id);
        }
    }

    public function test_unauthorized_actor_cannot_elevate_privileges(): void
    {
        $management = $this->userWithRole(SystemRole::Management, 'manager@example.test');
        $employee = $this->userWithRole(SystemRole::Employee, 'employee@example.test');
        $target = User::factory()->create();

        $attempts = [
            [$management, fn () => $this->service()->assign($management, SystemRole::TechnicalAdmin)],
            [$employee, fn () => $this->service()->assign($employee, SystemRole::TechnicalAdmin)],
            [$employee, fn () => $this->service()->assign($target, SystemRole::TechnicalAdmin)],
        ];

        foreach ($attempts as [$actor, $attempt]) {
            $this->actingAs($actor);

            try {
                $attempt();
                $this->fail('Une élévation non autorisée aurait dû être refusée.');
            } catch (ActorNotAuthorizedException) {
                $this->assertSame($this->roleId(SystemRole::Management), $management->fresh()?->role_id);
                $this->assertSame($this->roleId(SystemRole::Employee), $employee->fresh()?->role_id);
                $this->assertNull($target->fresh()?->role_id);
            }
        }
    }

    public function test_actors_without_authorization_permission_are_refused(): void
    {
        $target = User::factory()->create();
        $actors = [
            $this->userWithRole(SystemRole::Management, 'manager@example.test'),
            $this->userWithRole(SystemRole::Employee, 'employee@example.test'),
            User::factory()->create(['email' => 'no-role@example.test']),
        ];

        foreach ($actors as $actor) {
            $this->actingAs($actor);

            try {
                $this->service()->assign($target, SystemRole::Employee);
                $this->fail('Un acteur sans permission aurait dû être refusé.');
            } catch (ActorNotAuthorizedException) {
                $this->assertNull($target->fresh()?->role_id);
            }
        }
    }

    public function test_permission_is_rechecked_from_database_after_authentication(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $target = User::factory()->create();

        $this->actingAs($actor);

        $role = Role::query()->where('code', SystemRole::TechnicalAdmin->value)->firstOrFail();
        $permission = Permission::query()
            ->where('code', AuthorizationPermissions::ASSIGNMENTS_MANAGE)
            ->firstOrFail();
        $role->permissions()->detach($permission);

        try {
            $this->service()->assign($target, SystemRole::Management);
            $this->fail('Un droit retiré après authentification aurait dû être refusé.');
        } catch (ActorNotAuthorizedException) {
            $this->assertNull($target->fresh()?->role_id);
        }
    }

    public function test_actor_role_is_reloaded_from_database_after_authentication(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $target = User::factory()->create();

        $this->actingAs($actor);

        DB::table('users')
            ->where('id', $actor->getKey())
            ->update(['role_id' => $this->roleId(SystemRole::Employee)]);

        try {
            $this->service()->assign($target, SystemRole::Management);
            $this->fail('Un acteur rétrogradé après authentification aurait dû être refusé.');
        } catch (ActorNotAuthorizedException) {
            $this->assertNull($target->fresh()?->role_id);
        }
    }

    public function test_missing_target_user_is_refused(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $ghostTarget = User::factory()->make();

        $this->actingAs($actor);

        $this->expectException(TargetUserNotFoundException::class);

        $this->service()->assign($ghostTarget, SystemRole::Employee);
    }

    public function test_missing_system_role_is_refused(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $target = User::factory()->create();

        $this->actingAs($actor);

        DB::table('roles')
            ->where('code', SystemRole::TechnicalAdmin->value)
            ->delete();

        $this->expectException(RoleNotFoundException::class);

        $this->service()->assign($target, SystemRole::Employee);
    }

    public function test_incoherent_non_system_role_with_system_code_is_refused(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $target = User::factory()->create();

        $this->actingAs($actor);

        DB::table('roles')
            ->where('code', SystemRole::TechnicalAdmin->value)
            ->update(['is_system' => false]);

        $this->expectException(IncoherentSystemRoleException::class);

        $this->service()->assign($target, SystemRole::Employee);
    }

    public function test_last_technical_admin_cannot_be_removed_or_replaced(): void
    {
        $admin = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $actor = $this->userWithRole(SystemRole::Management, 'manager@example.test');
        $this->grantPermission($actor, AuthorizationPermissions::ASSIGNMENTS_MANAGE);

        $this->actingAs($actor);

        foreach ([
            fn () => $this->service()->remove($admin),
            fn () => $this->service()->change($admin, SystemRole::Management),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Le retrait ou le remplacement du dernier administrateur aurait dû être refusé.');
            } catch (LastTechnicalAdminException) {
                $this->assertSame($this->roleId(SystemRole::TechnicalAdmin), $admin->fresh()?->role_id);
            }
        }
    }

    public function test_stale_target_model_cannot_bypass_last_admin_protection(): void
    {
        $admin = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $actor = $this->userWithRole(SystemRole::Management, 'manager@example.test');
        $this->grantPermission($actor, AuthorizationPermissions::ASSIGNMENTS_MANAGE);
        $admin->role_id = null;

        $this->actingAs($actor);

        try {
            $this->service()->remove($admin);
            $this->fail('Un modèle cible obsolète ne doit pas contourner la protection du dernier administrateur.');
        } catch (LastTechnicalAdminException) {
            $this->assertSame($this->roleId(SystemRole::TechnicalAdmin), $admin->fresh()?->role_id);
        }
    }

    public function test_technical_admin_can_be_removed_when_another_admin_exists(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $target = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin-two@example.test');

        $this->actingAs($actor);

        $updated = $this->service()->remove($target);

        $this->assertNull($updated->role_id);
        $this->assertNull($target->fresh()?->role_id);
        $this->assertSame($this->roleId(SystemRole::TechnicalAdmin), $actor->fresh()?->role_id);
    }

    public function test_error_after_executed_update_rolls_back_entire_transaction(): void
    {
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $target = $this->userWithRole(SystemRole::Employee, 'employee@example.test');

        $this->actingAs($actor);

        $updateExecuted = false;

        DB::listen(function ($query) use (&$updateExecuted): void {
            if (str_starts_with(strtolower($query->sql), 'update "users"')) {
                $updateExecuted = true;
            }
        });

        User::saved(static function (): void {
            throw new RuntimeException('Erreur simulée après écriture.');
        });

        try {
            $this->service()->change($target, SystemRole::Management);
            $this->fail('L’erreur simulée aurait dû interrompre la mutation.');
        } catch (RuntimeException) {
            $this->assertTrue($updateExecuted);
            $this->assertSame($this->roleId(SystemRole::Employee), $target->fresh()?->role_id);
        } finally {
            User::flushEventListeners();
        }
    }

    public function test_mutation_update_executes_inside_sqlite_transaction_without_claiming_row_lock_coverage(): void
    {
        // SQLite ne compile pas FOR UPDATE : ce test vérifie uniquement l’exécution dans une transaction.
        $actor = $this->userWithRole(SystemRole::TechnicalAdmin, 'admin@example.test');
        $target = User::factory()->create();
        $transactionLevel = null;

        $this->actingAs($actor);

        DB::listen(function ($query) use (&$transactionLevel): void {
            if (str_starts_with(strtolower($query->sql), 'update "users"')) {
                $transactionLevel = DB::transactionLevel();
            }
        });

        $this->service()->assign($target, SystemRole::Management);

        $this->assertNotNull($transactionLevel);
        $this->assertSame(1, $transactionLevel);
    }

    private function service(): RoleAssignmentService
    {
        return $this->app->make(RoleAssignmentService::class);
    }

    private function userWithRole(SystemRole $role, string $email): User
    {
        $user = User::factory()->create(['email' => $email]);
        $user->role_id = $this->roleId($role);
        $user->save();

        return $user;
    }

    private function roleId(SystemRole $role): int
    {
        return (int) Role::query()
            ->where('code', $role->value)
            ->firstOrFail()
            ->getKey();
    }

    private function grantPermission(User $user, string $permissionCode): void
    {
        $role = Role::query()->whereKey($user->role_id)->firstOrFail();
        $permission = Permission::query()->where('code', $permissionCode)->firstOrFail();

        $role->permissions()->syncWithoutDetaching($permission);
    }
}
