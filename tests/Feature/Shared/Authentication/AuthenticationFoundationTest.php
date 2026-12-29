<?php

namespace Tests\Feature\Shared\Authentication;

use App\Models\User;
use App\Shared\Authentication\Contracts\IdentityReader;
use App\Shared\Authentication\Providers\AuthenticationServiceProvider;
use App\Shared\Authentication\Services\LaravelIdentityReader;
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

    public function test_identity_reader_resolves_to_a_singleton_laravel_implementation(): void
    {
        $reader = $this->app->make(IdentityReader::class);

        $this->assertInstanceOf(LaravelIdentityReader::class, $reader);
        $this->assertSame($reader, $this->app->make(IdentityReader::class));
    }

    public function test_laravel_web_session_guard_configuration_is_preserved(): void
    {
        $this->assertSame('web', config('auth.defaults.guard'));
        $this->assertSame('session', config('auth.guards.web.driver'));
        $this->assertSame('users', config('auth.guards.web.provider'));
        $this->assertSame(User::class, config('auth.providers.users.model'));
    }

    public function test_existing_identity_is_read_without_exposing_personal_data_or_secrets(): void
    {
        $password = 'MotDePasseIdentityReader-8472!';
        $rememberToken = 'remember-token-identity-reader-8472';
        $user = User::factory()->create([
            'email' => 'identity-reader@example.test',
            'password' => $password,
        ]);

        DB::table('users')
            ->where('id', $user->getKey())
            ->update(['remember_token' => $rememberToken]);

        $identity = $this->app->make(IdentityReader::class)->forUserId((int) $user->getKey());
        $storedHash = (string) DB::table('users')
            ->where('id', $user->getKey())
            ->value('password');

        $this->assertNotNull($identity);
        $this->assertSame((int) $user->getKey(), $identity->userId);
        $this->assertSame(['userId'], array_keys((array) $identity));

        $serialized = json_encode((array) $identity, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($user->email, $serialized);
        $this->assertStringNotContainsString($password, $serialized);
        $this->assertStringNotContainsString($storedHash, $serialized);
        $this->assertStringNotContainsString($rememberToken, $serialized);
    }

    public function test_unknown_user_identifier_returns_null(): void
    {
        $this->assertNull(
            $this->app->make(IdentityReader::class)->forUserId(999999),
        );
    }

    public function test_identity_reading_does_not_depend_on_password_content(): void
    {
        $user = User::factory()->create([
            'password' => 'MotDePasseInitial-8473!',
        ]);

        $reader = $this->app->make(IdentityReader::class);
        $first = $reader->forUserId((int) $user->getKey());

        DB::table('users')
            ->where('id', $user->getKey())
            ->update(['password' => '']);

        $second = $reader->forUserId((int) $user->getKey());

        DB::table('users')
            ->where('id', $user->getKey())
            ->update(['password' => 'AutreContenuSansRapport-8473!']);

        $third = $reader->forUserId((int) $user->getKey());

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertNotNull($third);
        $this->assertSame((int) $user->getKey(), $first->userId);
        $this->assertSame($first->userId, $second->userId);
        $this->assertSame($first->userId, $third->userId);
    }

    public function test_user_without_role_keeps_a_technical_identity(): void
    {
        $user = User::factory()->create();
        $this->assertNull($user->role_id);

        $identity = $this->app->make(IdentityReader::class)->forUserId((int) $user->getKey());

        $this->assertNotNull($identity);
        $this->assertSame((int) $user->getKey(), $identity->userId);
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

        $this->app->make(IdentityReader::class)->forUserId($userId);
    }

    public function test_reading_identity_emits_no_authentication_event_or_audit_record(): void
    {
        $user = User::factory()->create();

        Event::fake([Login::class, Failed::class, Logout::class]);

        $identity = $this->app->make(IdentityReader::class)->forUserId((int) $user->getKey());

        $this->assertNotNull($identity);
        Event::assertNotDispatched(Login::class);
        Event::assertNotDispatched(Failed::class);
        Event::assertNotDispatched(Logout::class);
        $this->assertDatabaseCount('activity_log', 0);
    }
}
