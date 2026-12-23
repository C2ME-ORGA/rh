<?php

namespace Tests\Feature\Shared\Authorization;

use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Exceptions\TargetUserNotFoundException;
use App\Shared\Authorization\Exceptions\TechnicalAdminAlreadyExistsException;
use App\Shared\Authorization\Models\Role;
use App\Shared\Authorization\Services\BootstrapTechnicalAdminService;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BootstrapTechnicalAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rollBackOpenDatabaseTransactions();
        $this->seed(AuthorizationSeeder::class);
    }

    public function test_bootstrap_assigns_technical_admin_when_none_exists(): void
    {
        $target = User::factory()->create(['email' => 'bootstrap@example.test']);

        $user = $this->service()->bootstrap($target->email);

        $this->assertSame($this->technicalAdminRoleId(), $user->role_id);
        $this->assertSame($this->technicalAdminRoleId(), $target->fresh()?->role_id);
    }

    public function test_bootstrap_refuses_when_a_technical_admin_already_exists(): void
    {
        $existingAdmin = User::factory()->create(['email' => 'admin@example.test']);
        $existingAdmin->role_id = $this->technicalAdminRoleId();
        $existingAdmin->save();

        $target = User::factory()->create(['email' => 'bootstrap@example.test']);

        try {
            $this->service()->bootstrap($target->email);
            $this->fail('Le bootstrap aurait dû être refusé lorsqu’un administrateur existe déjà.');
        } catch (TechnicalAdminAlreadyExistsException) {
            $this->assertNull($target->fresh()?->role_id);
            $this->assertSame($this->technicalAdminRoleId(), $existingAdmin->fresh()?->role_id);
        }
    }

    public function test_bootstrap_refuses_unknown_user(): void
    {
        $this->expectException(TargetUserNotFoundException::class);

        $this->service()->bootstrap('unknown@example.test');
    }

    public function test_bootstrap_refuses_blank_email(): void
    {
        $this->expectException(TargetUserNotFoundException::class);

        $this->service()->bootstrap('   ');
    }

    public function test_bootstrap_normalizes_case_and_whitespace_without_changing_stored_email(): void
    {
        $target = User::factory()->create(['email' => 'Bootstrap.User@Example.Test']);

        $user = $this->service()->bootstrap('  bootstrap.user@example.test  ');

        $this->assertSame($this->technicalAdminRoleId(), $user->role_id);
        $this->assertSame('Bootstrap.User@Example.Test', $target->fresh()?->email);
        $this->assertSame($this->technicalAdminRoleId(), $target->fresh()?->role_id);
    }

    public function test_bootstrap_finds_lowercase_stored_email_from_uppercase_input(): void
    {
        $target = User::factory()->create(['email' => 'bootstrap@example.test']);

        $user = $this->service()->bootstrap('  BOOTSTRAP@EXAMPLE.TEST  ');

        $this->assertSame($this->technicalAdminRoleId(), $user->role_id);
        $this->assertSame($this->technicalAdminRoleId(), $target->fresh()?->role_id);
    }

    public function test_bootstrap_refuses_ambiguous_case_insensitive_match(): void
    {
        $first = User::factory()->create(['email' => 'Bootstrap@example.test']);
        $second = User::factory()->create(['email' => 'bootstrap@example.test']);

        try {
            $this->service()->bootstrap('bootstrap@example.test');
            $this->fail('Une correspondance e-mail ambiguë aurait dû être refusée.');
        } catch (TargetUserNotFoundException) {
            $this->assertNull($first->fresh()?->role_id);
            $this->assertNull($second->fresh()?->role_id);
        }
    }

    public function test_bootstrap_queries_common_system_role_and_updates_inside_sqlite_transaction(): void
    {
        // SQLite ne compile pas FOR UPDATE : ce test ne démontre ni verrouillage réel ni concurrence.
        $target = User::factory()->create(['email' => 'bootstrap@example.test']);
        $transactionLevel = null;
        $roleLockSeen = false;

        DB::listen(function ($query) use (&$transactionLevel, &$roleLockSeen): void {
            $sql = strtolower($query->sql);

            if (
                str_contains($sql, 'from "roles"')
                && in_array(SystemRole::TechnicalAdmin->value, $query->bindings, true)
            ) {
                $roleLockSeen = true;
            }

            if (str_starts_with($sql, 'update "users"')) {
                $transactionLevel = DB::transactionLevel();
            }
        });

        $this->service()->bootstrap($target->email);

        $this->assertTrue($roleLockSeen);
        $this->assertNotNull($transactionLevel);
        $this->assertSame(1, $transactionLevel);
        $this->assertSame($this->technicalAdminRoleId(), $target->fresh()?->role_id);
    }

    private function service(): BootstrapTechnicalAdminService
    {
        return $this->app->make(BootstrapTechnicalAdminService::class);
    }

    private function technicalAdminRoleId(): int
    {
        return (int) Role::query()
            ->where('code', SystemRole::TechnicalAdmin->value)
            ->firstOrFail()
            ->getKey();
    }
}
