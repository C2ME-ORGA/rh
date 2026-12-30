<?php

namespace Tests\Feature\Shared\Authentication;

use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use App\Support\Filament\Auth\AuditLogin;
use App\Support\Filament\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use App\Support\Filament\Auth\RequestPasswordReset;
use App\Support\Filament\Auth\ResetPassword;
use App\Support\Filament\PanelAccess;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\PanelRegistry;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Timebox;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Authentication\InteractsWithPasswordRecovery;
use Tests\TestCase;

class AuthenticationPasswordRecoveryTest extends TestCase
{
    use InteractsWithPasswordRecovery;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AuthorizationSeeder::class);
        $this->app->setLocale('fr');
    }

    #[DataProvider('panels')]
    public function test_request_sends_notification_only_for_existing_account_with_uniform_feedback(
        string $panelId,
        SystemRole $role,
        string $loginPath,
        string $protectedPath,
    ): void {
        Notification::fake();

        $user = $this->userWithRole($role, $panelId.'-existing@example.test');
        $unknownEmail = $panelId.'-unknown@example.test';
        $expectedNotification = FilamentNotification::make()
            ->title('Demande de réinitialisation envoyée')
            ->body('Si un compte correspond à cette adresse e-mail, un lien de réinitialisation vous a été envoyé. Pensez à vérifier vos courriers indésirables.')
            ->success();

        $this->activatePanel($panelId);

        /** @var list<array{message: string, context: array<string, mixed>}> $logs */
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logs): void {
            $logs[] = [
                'message' => $event->message,
                'context' => $event->context,
            ];
        });

        $sentToken = null;

        $existingComponent = Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $user->email])
            ->call('request')
            ->assertStatus(200)
            ->assertHasNoFormErrors()
            ->assertNotified($expectedNotification);

        Notification::assertSentTimes(ResetPasswordNotification::class, 1);
        Notification::assertSentTo(
            $user,
            ResetPasswordNotification::class,
            function (ResetPasswordNotification $notification) use ($panelId, $user, &$sentToken): bool {
                $parts = parse_url($notification->url);

                $this->assertIsArray($parts);
                $this->assertSame(parse_url((string) config('app.url'), PHP_URL_SCHEME), $parts['scheme'] ?? null);
                $this->assertSame(parse_url((string) config('app.url'), PHP_URL_HOST), $parts['host'] ?? null);
                $this->assertSame('/'.$panelId.'/password-reset/reset', $parts['path'] ?? null);

                parse_str($parts['query'] ?? '', $query);

                $this->assertSame($user->email, $query['email'] ?? null);
                $this->assertIsString($query['token'] ?? null);
                $this->assertNotSame('', $query['token']);
                $this->assertIsString($query['signature'] ?? null);
                $this->assertSame(64, strlen($query['signature']));

                $sentToken = $query['token'];

                return true;
            },
        );

        $this->assertIsString($sentToken);
        $this->assertNotSame('', $sentToken);

        $unknownComponent = Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $unknownEmail])
            ->call('request')
            ->assertStatus(200)
            ->assertHasNoFormErrors()
            ->assertNotified($expectedNotification);

        $this->assertSame($existingComponent->get('data'), $unknownComponent->get('data'));
        Notification::assertSentTimes(ResetPasswordNotification::class, 1);
        $this->assertDatabaseCount('password_reset_tokens', 1);
        $this->assertDatabaseCount('activity_log', 0);

        $serializedLogs = json_encode($logs, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($user->email, $serializedLogs);
        $this->assertStringNotContainsString($unknownEmail, $serializedLogs);
        $this->assertStringNotContainsString($sentToken, $serializedLogs);
    }

    #[DataProvider('panels')]
    public function test_request_returns_the_same_feedback_without_sending_link_for_account_without_panel_access(
        string $panelId,
        SystemRole $role,
        string $loginPath,
        string $protectedPath,
    ): void {
        Notification::fake();

        $oppositeRole = $panelId === PanelAccess::ADMIN
            ? SystemRole::Employee
            : SystemRole::Management;
        $user = $this->userWithRole($oppositeRole, $panelId.'-no-panel-access@example.test');
        $roleIdBefore = $user->role_id;

        $expectedNotification = FilamentNotification::make()
            ->title('Demande de réinitialisation envoyée')
            ->body('Si un compte correspond à cette adresse e-mail, un lien de réinitialisation vous a été envoyé. Pensez à vérifier vos courriers indésirables.')
            ->success();

        $this->activatePanel($panelId);

        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $user->email])
            ->call('request')
            ->assertStatus(200)
            ->assertHasNoFormErrors()
            ->assertNotified($expectedNotification);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->assertDatabaseCount('activity_log', 0);
        $this->assertSame($roleIdBefore, $user->fresh()?->role_id);
    }

    public function test_password_recovery_never_grants_role_or_panel_access(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'sans-role-recovery@example.test',
            'password' => Hash::make('AncienMotDePasse-8421!'),
        ]);

        $this->activatePanel(PanelAccess::ADMIN);

        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $user->email])
            ->call('request')
            ->assertHasNoFormErrors()
            ->assertNotified('Demande de réinitialisation envoyée');

        Notification::assertNothingSent();
        $this->assertDatabaseCount('password_reset_tokens', 0);

        $token = Password::broker()->createToken($user);

        $component = $this->resetViaLivewire(
            PanelAccess::ADMIN,
            $user->email,
            $token,
            'NouveauMotDePasse-8422!',
            'NouveauMotDePasse-8422!',
        );

        $component
            ->assertHasNoFormErrors()
            ->assertNotified('Ce lien de réinitialisation est invalide ou a expiré.');

        $fresh = $user->fresh();
        $this->assertNotNull($fresh);
        $this->assertNull($fresh->role_id);
        $this->assertTrue(Hash::check('AncienMotDePasse-8421!', $fresh->password));
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_request_enforces_rate_limiting_and_broker_throttle_without_revealing_account_existence(): void
    {
        Notification::fake();

        $user = $this->userWithRole(SystemRole::Management, 'throttle-recovery@example.test');

        $this->activatePanel(PanelAccess::ADMIN);

        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $user->email])
            ->call('request')
            ->assertHasNoFormErrors()
            ->assertNotified('Demande de réinitialisation envoyée');

        Notification::assertSentTimes(ResetPasswordNotification::class, 1);

        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $user->email])
            ->call('request')
            ->assertHasNoFormErrors()
            ->assertNotified('Demande de réinitialisation envoyée');

        Notification::assertSentTimes(ResetPasswordNotification::class, 1);
        $this->assertDatabaseCount('password_reset_tokens', 1);

        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $user->email])
            ->call('request')
            ->assertNotified('Trop de tentatives');

        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => 'compte-inexistant-throttle@example.test'])
            ->call('request')
            ->assertNotified('Trop de tentatives');

        Notification::assertSentTimes(ResetPasswordNotification::class, 1);
        $this->assertDatabaseCount('activity_log', 0);
    }

    /**
     * @return array<string, array{string, string, bool, bool, SystemRole}>
     */
    public static function timeboxRequestScenarios(): array
    {
        $scenarios = [];

        foreach ([
            'administration' => [PanelAccess::ADMIN, '/admin/login', SystemRole::Management],
            'salarié' => [PanelAccess::EMPLOYEE, '/employee/login', SystemRole::Employee],
        ] as $name => [$panelId, $loginPath, $allowedRole]) {
            $forbiddenRole = $allowedRole === SystemRole::Management
                ? SystemRole::Employee
                : SystemRole::Management;

            $scenarios[$name.' — compte autorisé'] = [$panelId, $loginPath, true, true, $allowedRole];
            $scenarios[$name.' — compte inexistant'] = [$panelId, $loginPath, false, false, $allowedRole];
            $scenarios[$name.' — compte interdit'] = [$panelId, $loginPath, true, false, $forbiddenRole];
        }

        return $scenarios;
    }

    #[DataProvider('timeboxRequestScenarios')]
    public function test_request_precheck_and_send_reset_link_share_the_same_timebox_window(
        string $panelId,
        string $loginPath,
        bool $existing,
        bool $allowed,
        SystemRole $role,
    ): void {
        Notification::fake();
        config()->set('auth.timebox_duration', 20_000);

        $outcome = $existing ? ($allowed ? 'authorized' : 'forbidden') : 'missing';
        $email = $panelId.'-timebox-'.$outcome.'@example.test';
        $user = $existing ? $this->userWithRole($role, $email) : null;

        $timebox = new class extends Timebox
        {
            public int $calls = 0;

            public int $lastDuration = 0;

            public bool $isActive = false;

            public function call(callable $callback, int $microseconds)
            {
                $this->calls++;
                $this->lastDuration = $microseconds;
                $this->isActive = true;

                try {
                    return parent::call($callback, $microseconds);
                } finally {
                    $this->isActive = false;
                }
            }
        };
        $this->app->instance(Timebox::class, $timebox);

        $this->activatePanel($panelId);

        $expectedNotification = FilamentNotification::make()
            ->title('Demande de réinitialisation envoyée')
            ->body('Si un compte correspond à cette adresse e-mail, un lien de réinitialisation vous a été envoyé. Pensez à vérifier vos courriers indésirables.')
            ->success();

        $component = Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $email]);

        /** @var list<array{inside_timebox: bool, sql: string}> $queries */
        $queries = [];
        DB::listen(function (QueryExecuted $event) use (&$queries, $timebox): void {
            if (preg_match('/"?(users|password_reset_tokens|roles|permissions|role_permissions)"?/', $event->sql) !== 1) {
                return;
            }

            $queries[] = [
                'inside_timebox' => $timebox->isActive,
                'sql' => $event->sql,
            ];
        });

        $startedAt = microtime(true);
        $component
            ->call('request')
            ->assertStatus(200)
            ->assertHasNoFormErrors()
            ->assertNotified($expectedNotification);
        $elapsed = microtime(true) - $startedAt;

        $this->assertSame(1, $timebox->calls);
        $this->assertSame(20_000, $timebox->lastDuration);
        $this->assertGreaterThanOrEqual(0.015, $elapsed);
        $this->assertNotEmpty($queries);

        foreach ($queries as $query) {
            $this->assertTrue(
                $query['inside_timebox'],
                'La requête doit être exécutée dans la fenêtre Timebox : '.$query['sql'],
            );
        }

        $this->assertDatabaseCount('activity_log', 0);

        if ($allowed) {
            $this->assertNotNull($user);
            $this->assertDatabaseCount('password_reset_tokens', 1);
            Notification::assertSentTo($user, ResetPasswordNotification::class);
        } else {
            $this->assertDatabaseCount('password_reset_tokens', 0);
            Notification::assertNothingSent();
        }
    }

    public function test_request_treats_token_unique_collision_as_uniform_response_without_sending_email(): void
    {
        Notification::fake();

        $user = $this->userWithRole(SystemRole::Management, 'collision-recovery@example.test');

        $this->activatePanel(PanelAccess::ADMIN);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER simulate_reset_token_collision
            BEFORE INSERT ON password_reset_tokens
            BEGIN
                SELECT RAISE(ABORT, 'UNIQUE constraint failed: password_reset_tokens.email');
            END;
        SQL);

        try {
            Livewire::test(RequestPasswordReset::class)
                ->fillForm(['email' => $user->email])
                ->call('request')
                ->assertHasNoFormErrors()
                ->assertNotified(
                    FilamentNotification::make()
                        ->title('Demande de réinitialisation envoyée')
                        ->body('Si un compte correspond à cette adresse e-mail, un lien de réinitialisation vous a été envoyé. Pensez à vérifier vos courriers indésirables.')
                        ->success(),
                );
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS simulate_reset_token_collision');
        }

        Notification::assertNothingSent();
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_request_propagates_non_collision_database_errors_without_uniform_success(): void
    {
        Notification::fake();

        $user = $this->userWithRole(SystemRole::Management, 'database-error-recovery@example.test');

        $this->activatePanel(PanelAccess::ADMIN);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER simulate_reset_token_database_error
            BEFORE INSERT ON password_reset_tokens
            BEGIN
                SELECT RAISE(ABORT, 'simulated database failure');
            END;
        SQL);

        $caught = null;

        try {
            Livewire::test(RequestPasswordReset::class)
                ->fillForm(['email' => $user->email])
                ->call('request');
        } catch (QueryException $exception) {
            $caught = $exception;
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS simulate_reset_token_database_error');
        }

        $this->assertInstanceOf(QueryException::class, $caught);
        $this->assertStringNotContainsString('UNIQUE constraint failed', $caught->getMessage());
        Notification::assertNothingSent();
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_reset_link_uses_configured_application_url_instead_of_request_host(): void
    {
        Notification::fake();

        config()->set('app.url', 'https://trusted.example.test');

        $user = $this->userWithRole(SystemRole::Management, 'trusted-url-recovery@example.test');

        $this->activatePanel(PanelAccess::ADMIN);

        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $user->email])
            ->call('request')
            ->assertHasNoFormErrors()
            ->assertNotified('Demande de réinitialisation envoyée');

        Notification::assertSentTo(
            $user,
            ResetPasswordNotification::class,
            function (ResetPasswordNotification $notification): bool {
                $parts = parse_url($notification->url);

                $this->assertIsArray($parts);
                $this->assertSame('https', $parts['scheme'] ?? null);
                $this->assertSame('trusted.example.test', $parts['host'] ?? null);
                $this->assertStringNotContainsString('localhost', $notification->url);

                return true;
            },
        );
    }

    public function test_reset_link_is_signed_and_tampering_is_rejected(): void
    {
        Notification::fake();

        $user = $this->userWithRole(SystemRole::Management, 'signed-link-recovery@example.test');

        $this->activatePanel(PanelAccess::ADMIN);

        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $user->email])
            ->call('request')
            ->assertHasNoFormErrors();

        $notification = Notification::sent($user, ResetPasswordNotification::class)->first();
        $this->assertInstanceOf(ResetPasswordNotification::class, $notification);

        $url = $notification->url;
        $parts = parse_url($url);
        $this->assertIsArray($parts);

        parse_str($parts['query'] ?? '', $query);
        $baseUrl = ($parts['scheme'] ?? 'http').'://'.($parts['host'] ?? 'localhost').($parts['path'] ?? '');

        $this->get($url)->assertOk();

        $tamperedEmailQuery = $query;
        $tamperedEmailQuery['email'] = 'autre-compte@example.test';
        $this->get($baseUrl.'?'.http_build_query($tamperedEmailQuery))->assertStatus(403);

        $tamperedTokenQuery = $query;
        $tamperedTokenQuery['token'] = 'jeton-modifie';
        $this->get($baseUrl.'?'.http_build_query($tamperedTokenQuery))->assertStatus(403);

        $unsignedQuery = $query;
        unset($unsignedQuery['signature']);
        $this->get($baseUrl.'?'.http_build_query($unsignedQuery))->assertStatus(403);
    }

    #[DataProvider('panels')]
    public function test_reset_page_hydrates_email_and_token_from_signed_url_query(
        string $panelId,
        SystemRole $role,
        string $loginPath,
        string $protectedPath,
    ): void {
        $user = $this->userWithRole($role, $panelId.'-query-hydration@example.test', 'AncienMotDePasse-3310!');
        $token = Password::broker()->createToken($user);
        $signedUrl = $this->trustedResetUrlFor($panelId, $user, $token);

        parse_str((string) parse_url($signedUrl, PHP_URL_QUERY), $query);
        $this->assertSame($user->email, $query['email'] ?? null);
        $this->assertSame($token, $query['token'] ?? null);

        $this->activatePanel($panelId);

        Testable::create(
            ResetPassword::class,
            fromQueryString: [
                'email' => $query['email'],
                'token' => $query['token'],
            ],
        )
            ->assertSet('email', $user->email)
            ->assertSet('token', $token)
            ->fillForm([
                'password' => 'NouveauMotDePasse-3311!',
                'passwordConfirmation' => 'NouveauMotDePasse-3311!',
            ])
            ->call('resetPassword')
            ->assertHasNoFormErrors()
            ->assertRedirect(route('filament.'.$panelId.'.auth.login'));

        $this->assertGuest();
        $this->assertTrue(Hash::check('NouveauMotDePasse-3311!', $user->fresh()?->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }

    #[DataProvider('panels')]
    public function test_valid_reset_updates_password_consumes_token_and_invalidates_existing_sessions(
        string $panelId,
        SystemRole $role,
        string $loginPath,
        string $protectedPath,
    ): void {
        Notification::fake();

        $oldPassword = 'AncienMotDePasse-9310!';
        $newPassword = 'NouveauMotDePasse-9311!';
        $email = $panelId.'-reset-flow@example.test';
        $user = $this->userWithRole($role, $email, $oldPassword);
        $sessionCookie = (string) config('session.cookie');

        $this->loginViaFilament($user, $panelId, $oldPassword, remember: true);

        $recaller = $this->queuedRememberCookie();
        $recallerName = $recaller->getName();
        $recallerValue = (string) $recaller->getValue();
        $this->app['cookie']->unqueue($recallerName);

        $oldHash = (string) DB::table('users')->where('id', $user->getKey())->value('password');
        $oldRememberToken = (string) DB::table('users')->where('id', $user->getKey())->value('remember_token');
        $this->assertNotSame('', $oldRememberToken);

        ['id' => $oldSessionId] = $this->persistAndResetSession();

        $this->activatePanel($panelId);

        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $user->email])
            ->call('request')
            ->assertHasNoFormErrors()
            ->assertNotified('Demande de réinitialisation envoyée');

        $notification = Notification::sent($user, ResetPasswordNotification::class)->first();
        $this->assertInstanceOf(ResetPasswordNotification::class, $notification);

        parse_str((string) parse_url($notification->url, PHP_URL_QUERY), $query);
        $token = (string) ($query['token'] ?? '');
        $this->assertNotSame('', $token);

        $component = $this->resetViaLivewire($panelId, $email, $token, $newPassword, $newPassword);

        $component
            ->assertHasNoFormErrors()
            ->assertRedirect(route('filament.'.$panelId.'.auth.login'))
            ->assertNotified('Votre mot de passe a été réinitialisé.');

        $this->assertGuest();

        $fresh = $user->fresh();
        $this->assertNotNull($fresh);
        $this->assertNotSame($oldHash, $fresh->password);
        $this->assertNotSame($newPassword, $fresh->password);
        $this->assertTrue(Hash::check($newPassword, $fresh->password));
        $this->assertFalse(Hash::check($oldPassword, $fresh->password));
        $this->assertNotSame($oldRememberToken, $fresh->remember_token);
        $this->assertNotSame('', $fresh->remember_token);
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->assertSame(
            1,
            DB::table('activity_log')
                ->where('description', 'authentication.password_reset_succeeded')
                ->count(),
        );

        $this->resetSessionState();

        $this->callWithCookies('GET', $protectedPath, [$sessionCookie => $oldSessionId])
            ->assertRedirect(route('filament.'.$panelId.'.auth.login'));

        $this->assertGuest();

        $this->resetSessionState();

        $this->callWithCookies('GET', $protectedPath, [$recallerName => $recallerValue])
            ->assertRedirect(route('filament.'.$panelId.'.auth.login'));

        $this->assertGuest();

        $this->resetSessionState();
        $this->activatePanel($panelId);

        Livewire::test(AuditLogin::class)
            ->fillForm([
                'email' => $user->email,
                'password' => $oldPassword,
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->assertGuest();

        $this->resetSessionState();
        $this->loginViaFilament($user, $panelId, $newPassword);

        $this->assertAuthenticatedAs($user);
    }

    #[DataProvider('panels')]
    public function test_invalid_wrong_account_and_expired_tokens_are_rejected_without_changing_password(
        string $panelId,
        SystemRole $role,
        string $loginPath,
        string $protectedPath,
    ): void {
        $oldPassword = 'AncienMotDePasse-7421!';
        $user = $this->userWithRole($role, $panelId.'-token-user@example.test', $oldPassword);
        $otherUser = $this->userWithRole($role, $panelId.'-token-other@example.test', $oldPassword);
        $oldHash = (string) DB::table('users')->where('id', $user->getKey())->value('password');
        $oldRememberToken = (string) DB::table('users')->where('id', $user->getKey())->value('remember_token');

        $token = Password::broker()->createToken($user);

        $this->resetViaLivewire($panelId, $user->email, 'jeton-invalide', 'NouveauMotDePasse-7422!', 'NouveauMotDePasse-7422!')
            ->assertHasNoFormErrors()
            ->assertNotified('Ce lien de réinitialisation est invalide ou a expiré.');

        $this->assertTrue(Hash::check($oldPassword, $user->fresh()?->password));
        $this->assertSame($oldRememberToken, $user->fresh()?->remember_token);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseCount('activity_log', 0);

        $this->resetSessionState();

        $this->resetViaLivewire($panelId, $otherUser->email, $token, 'NouveauMotDePasse-7423!', 'NouveauMotDePasse-7423!')
            ->assertHasNoFormErrors()
            ->assertNotified('Ce lien de réinitialisation est invalide ou a expiré.');

        $this->assertTrue(Hash::check($oldPassword, $otherUser->fresh()?->password));
        $this->assertTrue(Hash::check($oldPassword, $user->fresh()?->password));
        $this->assertSame($oldHash, $user->fresh()?->password);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseCount('activity_log', 0);

        $this->travel(61)->minutes();

        try {
            $this->resetSessionState();

            $this->resetViaLivewire($panelId, $user->email, $token, 'NouveauMotDePasse-7424!', 'NouveauMotDePasse-7424!')
                ->assertHasNoFormErrors()
                ->assertNotified('Ce lien de réinitialisation est invalide ou a expiré.');

            $this->assertTrue(Hash::check($oldPassword, $user->fresh()?->password));
            $this->assertSame($oldRememberToken, $user->fresh()?->remember_token);
            $this->assertDatabaseCount('activity_log', 0);
        } finally {
            $this->travelBack();
        }
    }

    #[DataProvider('panels')]
    public function test_token_is_single_use(
        string $panelId,
        SystemRole $role,
        string $loginPath,
        string $protectedPath,
    ): void {
        $user = $this->userWithRole($role, $panelId.'-single-use@example.test', 'AncienMotDePasse-6110!');
        $token = Password::broker()->createToken($user);

        $this->resetViaLivewire($panelId, $user->email, $token, 'PremierNouveau-6111!', 'PremierNouveau-6111!')
            ->assertHasNoFormErrors()
            ->assertRedirect(route('filament.'.$panelId.'.auth.login'));

        $rememberTokenAfterFirstReset = (string) DB::table('users')->where('id', $user->getKey())->value('remember_token');
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertSame(
            1,
            DB::table('activity_log')
                ->where('description', 'authentication.password_reset_succeeded')
                ->count(),
        );

        $this->resetSessionState();

        $this->resetViaLivewire($panelId, $user->email, $token, 'SecondNouveau-6112!', 'SecondNouveau-6112!')
            ->assertHasNoFormErrors()
            ->assertNotified('Ce lien de réinitialisation est invalide ou a expiré.');

        $fresh = $user->fresh();
        $this->assertNotNull($fresh);
        $this->assertTrue(Hash::check('PremierNouveau-6111!', $fresh->password));
        $this->assertFalse(Hash::check('SecondNouveau-6112!', $fresh->password));
        $this->assertSame($rememberTokenAfterFirstReset, $fresh->remember_token);
        $this->assertSame(
            1,
            DB::table('activity_log')
                ->where('description', 'authentication.password_reset_succeeded')
                ->count(),
        );
    }

    public function test_reset_link_is_bound_to_the_panel_and_does_not_grant_access_to_another_panel(): void
    {
        $user = $this->userWithRole(SystemRole::Employee, 'cross-panel-recovery@example.test', 'AncienMotDePasse-5110!');
        $roleIdBefore = $user->role_id;
        $token = Password::broker()->createToken($user);
        $employeeUrl = $this->trustedResetUrlFor(PanelAccess::EMPLOYEE, $user, $token);
        $adminUrl = $this->trustedResetUrlFor(PanelAccess::ADMIN, $user, $token);

        $this->get($employeeUrl)->assertOk();
        $this->get($adminUrl)->assertOk();

        $this->resetViaLivewire(
            PanelAccess::ADMIN,
            $user->email,
            $token,
            'NouveauMotDePasse-5111!',
            'NouveauMotDePasse-5111!',
        )
            ->assertHasNoFormErrors()
            ->assertNotified('Ce lien de réinitialisation est invalide ou a expiré.');

        $fresh = $user->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame($roleIdBefore, $fresh->role_id);
        $this->assertTrue(Hash::check('AncienMotDePasse-5110!', $fresh->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseCount('activity_log', 0);
        $this->assertFalse($fresh->canAccessPanel(app(PanelRegistry::class)->get(PanelAccess::ADMIN)));
        $this->assertTrue($fresh->canAccessPanel(app(PanelRegistry::class)->get(PanelAccess::EMPLOYEE)));

        $this->resetSessionState();

        $employeeToken = Password::broker()->createToken($user);

        $this->resetViaLivewire(
            PanelAccess::EMPLOYEE,
            $user->email,
            $employeeToken,
            'NouveauMotDePasse-5111!',
            'NouveauMotDePasse-5111!',
        )
            ->assertHasNoFormErrors()
            ->assertRedirect(route('filament.employee.auth.login'));

        $fresh = $user->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame($roleIdBefore, $fresh->role_id);
        $this->assertTrue(Hash::check('NouveauMotDePasse-5111!', $fresh->password));
        $this->assertFalse($fresh->canAccessPanel(app(PanelRegistry::class)->get(PanelAccess::ADMIN)));
        $this->assertTrue($fresh->canAccessPanel(app(PanelRegistry::class)->get(PanelAccess::EMPLOYEE)));
    }

    /**
     * @return array<string, array{string, string, list<string>}>
     */
    public static function invalidPasswords(): array
    {
        return [
            'mot de passe trop court' => [
                'court',
                'court',
                ['password'],
            ],
            'confirmation différente' => [
                'MotDePasseValide-8911!',
                'AutreMotDePasse-8912!',
                ['password'],
            ],
            'champs vides' => [
                '',
                '',
                ['password', 'passwordConfirmation'],
            ],
        ];
    }

    /**
     * @param  list<string>  $expectedErrorFields
     */
    #[DataProvider('invalidPasswords')]
    public function test_reset_validates_password_policy_and_confirmation_server_side(
        string $password,
        string $passwordConfirmation,
        array $expectedErrorFields,
    ): void {
        $user = $this->userWithRole(SystemRole::Management, 'validation-recovery@example.test', 'AncienMotDePasse-8910!');
        $token = Password::broker()->createToken($user);

        $this->activatePanel(PanelAccess::ADMIN);

        $component = Livewire::test(ResetPassword::class, [
            'email' => $user->email,
            'token' => $token,
        ])
            ->fillForm([
                'password' => $password,
                'passwordConfirmation' => $passwordConfirmation,
            ])
            ->call('resetPassword')
            ->assertHasFormErrors($expectedErrorFields);

        if ($password === 'court') {
            $messages = collect($component->errors()->toArray())->flatten()->implode(' ');
            $this->assertStringContainsString('au moins 8 caractères', $messages);
        }

        $this->assertGuest();
        $this->assertTrue(Hash::check('AncienMotDePasse-8910!', $user->fresh()?->password));
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_reset_accepts_laravel_default_password_policy_of_eight_characters(): void
    {
        $user = $this->userWithRole(SystemRole::Management, 'policy-valid-recovery@example.test', 'AncienMotDePasse-8910!');
        $token = Password::broker()->createToken($user);

        $this->resetViaLivewire(PanelAccess::ADMIN, $user->email, $token, 'Abcd1234', 'Abcd1234')
            ->assertHasNoFormErrors()
            ->assertRedirect(route('filament.admin.auth.login'));

        $this->assertTrue(Hash::check('Abcd1234', $user->fresh()?->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_password_recovery_never_leaks_secrets_in_logs_or_audit(): void
    {
        $oldPassword = 'AncienSecretRecovery-4810!';
        $newPassword = 'NouveauSecretRecovery-4811!';
        $user = $this->userWithRole(SystemRole::Management, 'secrets-recovery@example.test', $oldPassword);
        $oldHash = (string) DB::table('users')->where('id', $user->getKey())->value('password');
        $oldRememberToken = (string) DB::table('users')->where('id', $user->getKey())->value('remember_token');

        $token = Password::broker()->createToken($user);
        $resetUrl = $this->trustedResetUrlFor(PanelAccess::ADMIN, $user, $token);

        $newHash = Hash::make($newPassword);

        /** @var list<array{message: string, context: array<string, mixed>}> $logs */
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logs): void {
            $logs[] = [
                'message' => $event->message,
                'context' => $event->context,
            ];
        });

        $this->activatePanel(PanelAccess::ADMIN);

        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $user->email])
            ->call('request')
            ->assertHasNoFormErrors();

        $this->resetViaLivewire(PanelAccess::ADMIN, $user->email, $token, $newPassword, $newPassword)
            ->assertHasNoFormErrors()
            ->assertRedirect(route('filament.admin.auth.login'));

        $fresh = $user->fresh();
        $this->assertNotNull($fresh);

        $rows = DB::table('activity_log')->orderBy('id')->get();
        $serializedRows = json_encode(
            $rows->map(static fn (object $row): array => (array) $row)->all(),
            JSON_THROW_ON_ERROR,
        );
        $serializedLogs = json_encode($logs, JSON_THROW_ON_ERROR);

        $secrets = array_filter([
            $user->email,
            $oldPassword,
            $newPassword,
            $oldHash,
            (string) $fresh->password,
            $newHash,
            $oldRememberToken,
            (string) $fresh->remember_token,
            $token,
            $resetUrl,
        ], static fn (string $value): bool => $value !== '');

        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $serializedRows);
            $this->assertStringNotContainsString($secret, $serializedLogs);
        }
    }
}
