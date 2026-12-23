<?php

namespace Tests\Feature\Shared\Authorization;

use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Role;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BootstrapTechnicalAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rollBackOpenDatabaseTransactions();
        $this->seed(AuthorizationSeeder::class);
    }

    public function test_command_bootstraps_first_technical_admin_after_confirmation(): void
    {
        $target = User::factory()->create(['email' => 'bootstrap@example.test']);

        $this->artisan('authorization:bootstrap-technical-admin', [
            'email' => $target->email,
        ])
            ->expectsConfirmation($this->confirmationQuestion($target->email), 'yes')
            ->expectsOutput('Le profil technical_admin a été attribué à bootstrap@example.test.')
            ->assertSuccessful();

        $this->assertSame($this->technicalAdminRoleId(), $target->fresh()?->role_id);
        $this->assertDatabaseCount('activity_log', 1);
        $this->assertDatabaseHas('activity_log', ['description' => 'authorization.role_assigned']);
    }

    public function test_command_refuses_when_confirmation_is_declined(): void
    {
        $target = User::factory()->create(['email' => 'bootstrap@example.test']);

        $this->artisan('authorization:bootstrap-technical-admin', [
            'email' => $target->email,
        ])
            ->expectsConfirmation($this->confirmationQuestion($target->email), 'no')
            ->expectsOutput('Initialisation annulée.')
            ->assertFailed();

        $this->assertNull($target->fresh()?->role_id);
    }

    public function test_command_refuses_non_interactive_execution(): void
    {
        $target = User::factory()->create(['email' => 'bootstrap@example.test']);

        $this->artisan('authorization:bootstrap-technical-admin', [
            'email' => $target->email,
            '--no-interaction' => true,
        ])
            ->expectsOutput('La confirmation interactive est obligatoire pour cette commande.')
            ->assertFailed();

        $this->assertNull($target->fresh()?->role_id);
    }

    public function test_command_refuses_when_a_technical_admin_already_exists(): void
    {
        $existingAdmin = User::factory()->create(['email' => 'admin@example.test']);
        $existingAdmin->role_id = $this->technicalAdminRoleId();
        $existingAdmin->save();

        $target = User::factory()->create(['email' => 'bootstrap@example.test']);

        $this->artisan('authorization:bootstrap-technical-admin', [
            'email' => $target->email,
        ])
            ->expectsConfirmation($this->confirmationQuestion($target->email), 'yes')
            ->expectsOutput('Un administrateur technique existe déjà.')
            ->assertFailed();

        $this->assertNull($target->fresh()?->role_id);
    }

    public function test_command_refuses_unknown_user(): void
    {
        $this->artisan('authorization:bootstrap-technical-admin', [
            'email' => 'unknown@example.test',
        ])
            ->expectsConfirmation($this->confirmationQuestion('unknown@example.test'), 'yes')
            ->expectsOutput('Utilisateur cible introuvable.')
            ->assertFailed();
    }

    private function confirmationQuestion(string $email): string
    {
        return sprintf(
            'Confirmer l’attribution exclusive du profil %s à %s ?',
            SystemRole::TechnicalAdmin->value,
            $email,
        );
    }

    private function technicalAdminRoleId(): int
    {
        return (int) Role::query()
            ->where('code', SystemRole::TechnicalAdmin->value)
            ->firstOrFail()
            ->getKey();
    }
}
