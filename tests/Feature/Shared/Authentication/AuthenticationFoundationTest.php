<?php

namespace Tests\Feature\Shared\Authentication;

use App\Models\User;
use App\Shared\Authentication\Contracts\AccessStateReader;
use App\Shared\Authentication\Providers\AuthenticationServiceProvider;
use App\Shared\Authentication\Services\LaravelAccessStateReader;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthenticationFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_authentication_provider_is_registered_once_in_the_application(): void
    {
        $configuredProviders = require base_path('bootstrap/providers.php');
        $loadedProviders = array_keys($this->app->getLoadedProviders());

        $this->assertSame(
            1,
            count(array_keys($configuredProviders, AuthenticationServiceProvider::class, true)),
        );
        $this->assertContains(AuthenticationServiceProvider::class, $loadedProviders);
        $this->assertSame(
            1,
            count(array_keys($loadedProviders, AuthenticationServiceProvider::class, true)),
        );
    }

    public function test_access_state_reader_resolves_to_a_singleton_laravel_implementation(): void
    {
        $reader = $this->app->make(AccessStateReader::class);

        $this->assertInstanceOf(LaravelAccessStateReader::class, $reader);
        $this->assertSame($reader, $this->app->make(AccessStateReader::class));
    }

    public function test_laravel_web_session_guard_configuration_is_preserved(): void
    {
        $this->assertSame('web', config('auth.defaults.guard'));
        $this->assertSame('session', config('auth.guards.web.driver'));
        $this->assertSame('users', config('auth.guards.web.provider'));
        $this->assertSame(User::class, config('auth.providers.users.model'));
    }

    public function test_existing_user_state_is_read_without_exposing_identity_or_secrets(): void
    {
        $password = 'MotDePasseStateReader-8472!';
        $user = User::factory()->create([
            'email' => 'state-reader@example.test',
            'password' => $password,
        ]);

        $state = $this->app->make(AccessStateReader::class)->forUserId((int) $user->getKey());

        $this->assertNotNull($state);
        $this->assertSame((int) $user->getKey(), $state->userId);
        $this->assertTrue($state->credentialsAvailable);
        $this->assertSame(['userId', 'credentialsAvailable'], array_keys((array) $state));

        $serialized = json_encode((array) $state, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($user->email, $serialized);
        $this->assertStringNotContainsString($password, $serialized);
        $this->assertStringNotContainsString((string) $user->getAuthPassword(), $serialized);
    }

    public function test_unknown_user_identifier_returns_null(): void
    {
        $this->assertNull(
            $this->app->make(AccessStateReader::class)->forUserId(999999),
        );
    }

    public function test_user_without_usable_password_has_no_available_credentials(): void
    {
        $user = User::factory()->create();

        DB::table('users')
            ->where('id', $user->getKey())
            ->update(['password' => '']);

        $state = $this->app->make(AccessStateReader::class)->forUserId((int) $user->getKey());

        $this->assertNotNull($state);
        $this->assertFalse($state->credentialsAvailable);
    }

    public function test_user_without_role_keeps_a_technical_access_state(): void
    {
        $user = User::factory()->create();
        $this->assertNull($user->role_id);

        $state = $this->app->make(AccessStateReader::class)->forUserId((int) $user->getKey());

        $this->assertNotNull($state);
        $this->assertTrue($state->credentialsAvailable);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function invalidUserIds(): array
    {
        return [
            'zéro' => [0],
            'négatif' => [-1],
        ];
    }

    #[DataProvider('invalidUserIds')]
    public function test_non_positive_user_identifier_is_rejected(int $userId): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->app->make(AccessStateReader::class)->forUserId($userId);
    }

    public function test_reading_access_state_emits_no_authentication_event_or_audit_record(): void
    {
        $user = User::factory()->create();

        Event::fake([Login::class, Failed::class, Logout::class]);

        $state = $this->app->make(AccessStateReader::class)->forUserId((int) $user->getKey());

        $this->assertNotNull($state);
        Event::assertNotDispatched(Login::class);
        Event::assertNotDispatched(Failed::class);
        Event::assertNotDispatched(Logout::class);
        $this->assertDatabaseCount('activity_log', 0);
    }
}
