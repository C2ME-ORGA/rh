<?php

namespace Tests\Feature\Architecture;

use Tests\Support\Architecture\AuthorizationWriteAnalyzer;
use Tests\TestCase;

/**
 * Contrôle statique des écritures sur les ressources Authorization.
 *
 * Limites documentées : l’analyse par tokens couvre les écritures Eloquent,
 * Query Builder et les relations explicites du code PHP de production. Elle ne
 * prétend pas détecter un SQL construit dynamiquement, des appels réfléchis,
 * des alias de classes inhabituels, une écriture via variable intermédiaire
 * non typée, ou un accès direct à la base hors code applicatif. Les migrations
 * de domaine et les tests sont exclus du périmètre analysé.
 */
class AuthorizationWriteProtectionTest extends TestCase
{
    /**
     * Liste blanche des fichiers de production autorisés à écrire.
     *
     * @var array<string, list<string>>
     */
    private const array ALLOWED_WRITES = [
        'app/Shared/Authorization/Services/RoleAssignmentService.php' => [
            AuthorizationWriteAnalyzer::RESOURCE_USERS_ROLE_ID,
        ],
        'app/Shared/Authorization/Services/BootstrapTechnicalAdminService.php' => [
            AuthorizationWriteAnalyzer::RESOURCE_USERS_ROLE_ID,
        ],
        'app/Shared/Authorization/Services/RoleSynchronizer.php' => [
            AuthorizationWriteAnalyzer::RESOURCE_ROLES,
        ],
        'app/Shared/Authorization/Services/PermissionSynchronizer.php' => [
            AuthorizationWriteAnalyzer::RESOURCE_PERMISSIONS,
        ],
        'app/Shared/Authorization/Services/RolePermissionSynchronizer.php' => [
            AuthorizationWriteAnalyzer::RESOURCE_ROLE_PERMISSIONS,
        ],
    ];

    public function test_production_authorization_writes_match_the_explicit_whitelist(): void
    {
        $analyzer = new AuthorizationWriteAnalyzer;
        $findings = $analyzer->analyzeDirectory(app_path());
        $violations = [];
        $detected = [];

        foreach ($findings as $finding) {
            $relativePath = str_replace(
                '\\',
                '/',
                ltrim(substr($finding['file'], strlen(base_path())), '/\\'),
            );
            $allowedResources = self::ALLOWED_WRITES[$relativePath] ?? [];

            $detected[$relativePath][$finding['resource']] = true;

            if (! in_array($finding['resource'], $allowedResources, true)) {
                $violations[] = sprintf(
                    'Écriture Authorization non autorisée : %s via %s dans %s:%d',
                    $finding['resource'],
                    $finding['operation'],
                    $relativePath,
                    $finding['line'],
                );
            }
        }

        $this->assertSame([], $violations, implode(PHP_EOL, $violations));

        foreach (self::ALLOWED_WRITES as $path => $resources) {
            foreach ($resources as $resource) {
                $this->assertArrayHasKey(
                    $resource,
                    $detected[$path] ?? [],
                    "L’analyseur doit détecter l’écriture autorisée {$resource} dans {$path}.",
                );
            }
        }
    }

    public function test_analyzer_detects_direct_and_query_builder_writes_on_users_role_id(): void
    {
        $snippets = [
            '<?php $user->role_id = $roleId;',
            '<?php User::query()->where("id", 1)->update(["role_id" => $roleId]);',
            '<?php DB::table("users")->where("id", 1)->update(["role_id" => $roleId]);',
            '<?php $user = User::query()->findOrFail(1); $user->role()->associate($role);',
        ];

        foreach ($snippets as $snippet) {
            $this->assertContains(
                AuthorizationWriteAnalyzer::RESOURCE_USERS_ROLE_ID,
                $this->resourcesDetectedIn($snippet),
            );
        }
    }

    public function test_analyzer_detects_eloquent_mass_and_instance_writes_on_roles_and_permissions(): void
    {
        $snippets = [
            '<?php Role::query()->where("code", "management")->update(["is_system" => false]);',
            '<?php Role::query()->where("code", "management")->delete();',
            '<?php $role = Role::query()->findOrFail(1); $role->save();',
            '<?php Permission::query()->where("code", "employees.view")->delete();',
            '<?php $permission = Permission::query()->findOrFail(1); $permission->update(["id" => 1]);',
        ];

        $resources = array_map($this->resourcesDetectedIn(...), $snippets);

        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLES, $resources[0]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLES, $resources[1]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLES, $resources[2]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_PERMISSIONS, $resources[3]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_PERMISSIONS, $resources[4]);
    }

    public function test_analyzer_detects_pivot_relation_and_raw_database_writes(): void
    {
        $snippets = [
            '<?php $role = Role::query()->findOrFail(1); $role->permissions()->sync([1]);',
            '<?php $permission = Permission::query()->findOrFail(1); $permission->roles()->detach();',
            '<?php $role = Role::query()->findOrFail(1); $role->users()->save($user);',
            '<?php DB::table("role_permissions")->insert(["role_id" => 1, "permission_id" => 2]);',
            '<?php DB::statement("UPDATE roles SET name = ? WHERE id = ?", ["x", 1]);',
        ];

        $resources = array_map($this->resourcesDetectedIn(...), $snippets);

        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLE_PERMISSIONS, $resources[0]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLE_PERMISSIONS, $resources[1]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_USERS_ROLE_ID, $resources[2]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLE_PERMISSIONS, $resources[3]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLES, $resources[4]);
    }

    public function test_analyzer_detects_fully_qualified_model_and_database_writes(): void
    {
        $snippets = [
            '<?php \App\Models\Role::query()->where("code", "management")->update(["name" => "x"]);',
            '<?php \App\Models\User::query()->where("id", 1)->update(["role_id" => 2]);',
            '<?php \App\Models\Permission::query()->where("id", 1)->delete();',
            '<?php \Illuminate\Support\Facades\DB::statement("UPDATE roles SET name = ?", ["x"]);',
            '<?php \Illuminate\Support\Facades\DB::table("role_permissions")->delete();',
        ];

        $resources = array_map($this->resourcesDetectedIn(...), $snippets);

        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLES, $resources[0]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_USERS_ROLE_ID, $resources[1]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_PERMISSIONS, $resources[2]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLES, $resources[3]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLE_PERMISSIONS, $resources[4]);
    }

    public function test_analyzer_detects_authenticated_user_and_intermediate_variable_writes(): void
    {
        $snippets = [
            '<?php Auth::user()->update(["role_id" => 2]);',
            '<?php auth()->user()->update(["role_id" => 2]);',
            '<?php $user = Auth::user(); $user->role()->associate($role);',
            '<?php $user = auth()->user(); $user->forceFill(["role_id" => 2])->save();',
            '<?php $authenticated = \Illuminate\Support\Facades\Auth::user(); $copy = $authenticated; $copy->setAttribute("role_id", 2);',
            '<?php foreach (User::query()->cursor() as $user) { $user->update(["role_id" => 2]); }',
        ];

        foreach ($snippets as $snippet) {
            $this->assertContains(
                AuthorizationWriteAnalyzer::RESOURCE_USERS_ROLE_ID,
                $this->resourcesDetectedIn($snippet),
            );
        }
    }

    public function test_analyzer_detects_raw_sql_calls_through_database_connections(): void
    {
        $snippets = [
            '<?php DB::connection()->statement("UPDATE roles SET name = ?", ["x"]);',
            '<?php DB::connection()->unprepared("DELETE FROM role_permissions");',
            '<?php DB::connection()->affectingStatement("UPDATE users SET role_id = 2");',
            '<?php DB::connection()->update("UPDATE roles SET name = ?", ["x"]);',
            '<?php DB::connection()->insert("INSERT INTO permissions (code) VALUES (?)", ["catalog.view"]);',
            '<?php DB::connection()->delete("DELETE FROM role_permissions WHERE role_id = ?", [1]);',
            '<?php DB::affectingStatement("UPDATE permissions SET name = ?", ["x"]);',
            '<?php DB::select("UPDATE roles SET name = ?", ["x"]);',
            '<?php $connection = DB::connection(); $connection->statement("UPDATE roles SET name = ?", ["x"]);',
        ];

        $resources = array_map($this->resourcesDetectedIn(...), $snippets);

        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLES, $resources[0]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLE_PERMISSIONS, $resources[1]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_USERS_ROLE_ID, $resources[2]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLES, $resources[3]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_PERMISSIONS, $resources[4]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLE_PERMISSIONS, $resources[5]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_PERMISSIONS, $resources[6]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLES, $resources[7]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLES, $resources[8]);
    }

    public function test_analyzer_detects_table_aliases_query_table_variables_and_indirect_writes(): void
    {
        $snippets = [
            '<?php DB::table("roles as r")->where("r.code", "management")->update(["name" => "x"]);',
            '<?php DB::table("`role_permissions` r")->delete();',
            '<?php $query = DB::table("roles"); $query->update(["name" => "x"]);',
            '<?php $user = User::query()->findOrFail(1); $user->setAttribute("role_id", 2);',
            '<?php $user = User::query()->findOrFail(1); $user->offsetSet("role_id", 2);',
            '<?php $user = User::query()->findOrFail(1); $user["role_id"] = 2;',
        ];

        $resources = array_map($this->resourcesDetectedIn(...), $snippets);

        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLES, $resources[0]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLE_PERMISSIONS, $resources[1]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_ROLES, $resources[2]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_USERS_ROLE_ID, $resources[3]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_USERS_ROLE_ID, $resources[4]);
        $this->assertContains(AuthorizationWriteAnalyzer::RESOURCE_USERS_ROLE_ID, $resources[5]);
    }

    public function test_analyzer_detects_secondary_pivot_operations_and_does_not_classify_relation_writes_as_parent_writes(): void
    {
        $pivotSnippets = [
            '<?php $role = Role::query()->findOrFail(1); $role->permissions()->attachUsingCustomClass([1 => []], CustomPivot::class);',
            '<?php $role = Role::query()->findOrFail(1); $role->permissions()->attachOrFail(1);',
            '<?php $permission = Permission::query()->findOrFail(1); $permission->roles()->detachUsingCustomClass([1]);',
            '<?php $role = Role::query()->findOrFail(1); $role->permissions()->syncWithoutDetachingOrFail([1]);',
            '<?php $role = Role::query()->findOrFail(1); $role->permissions()->updateExistingPivotOrFail(1, []);',
            '<?php $role = Role::query()->findOrFail(1); $role->permissions()->toggleOrFail([1]);',
        ];

        foreach ($pivotSnippets as $snippet) {
            $resources = $this->resourcesDetectedIn($snippet);

            $this->assertSame([AuthorizationWriteAnalyzer::RESOURCE_ROLE_PERMISSIONS], $resources);
        }

        $this->assertSame(
            [AuthorizationWriteAnalyzer::RESOURCE_USERS_ROLE_ID],
            $this->resourcesDetectedIn(
                '<?php $role = Role::query()->findOrFail(1); $role->users()->save($user);',
            ),
        );
        $this->assertSame(
            [AuthorizationWriteAnalyzer::RESOURCE_ROLE_PERMISSIONS],
            $this->resourcesDetectedIn(
                '<?php $role = Role::query()->findOrFail(1); $role->permissions()->create(["code" => "catalog.view"]);',
            ),
        );
    }

    public function test_analyzer_ignores_reads_and_non_authorization_writes(): void
    {
        $snippets = [
            '<?php $user = User::query()->findOrFail(1); $roleId = $user->role_id;',
            '<?php User::query()->where("id", 1)->update(["name" => "Nouveau nom"]);',
            '<?php Role::query()->where("code", "management")->first();',
            '<?php $role = Role::query()->findOrFail(1); $role->permissions()->get();',
            '<?php DB::table("employees")->where("id", 1)->update(["city" => "Paris"]);',
        ];

        foreach ($snippets as $snippet) {
            $this->assertSame([], $this->resourcesDetectedIn($snippet));
        }
    }

    /**
     * @return list<string>
     */
    private function resourcesDetectedIn(string $snippet): array
    {
        $resources = array_map(
            static fn (array $finding): string => $finding['resource'],
            (new AuthorizationWriteAnalyzer)->analyze($snippet),
        );

        $resources = array_values(array_unique($resources));
        sort($resources, SORT_STRING);

        return $resources;
    }
}
