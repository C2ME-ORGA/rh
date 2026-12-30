<?php

namespace Tests\Feature\Shared\Authentication;

use App\Models\User;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Role;
use App\Support\Filament\Auth\AuditLogin;
use App\Support\Filament\PanelAccess;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Filament\Auth\Http\Controllers\LogoutController;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate as FilamentAuthenticate;
use Filament\Http\Middleware\AuthenticateSession as FilamentAuthenticateSession;
use Filament\PanelRegistry;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Livewire\Livewire;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class AuthenticationSessionSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AuthorizationSeeder::class);
    }

    /**
     * @return array<string, array{string, SystemRole, string, string}>
     */
    public static function panels(): array
    {
        return [
            'administration' => [
                PanelAccess::ADMIN,
                SystemRole::Management,
                '/admin/login',
                '/admin',
            ],
            'salarié' => [
                PanelAccess::EMPLOYEE,
                SystemRole::Employee,
                '/employee/login',
                '/employee',
            ],
        ];
    }

    #[DataProvider('panels')]
    public function test_successful_login_regenerates_session_and_protects_against_fixation(
        string $panelId,
        SystemRole $role,
        string $loginPath,
        string $protectedPath,
    ): void {
        $user = $this->userWithRole($role, $panelId.'-login@example.test');
        $sessionCookie = (string) config('session.cookie');
        $attackerSessionId = Str::random(40);

        $this->callWithCookies('GET', $loginPath, [$sessionCookie => $attackerSessionId])
            ->assertOk();

        $store = $this->app['session']->driver();
        $preLoginToken = (string) $store->token();

        $this->loginViaFilament($user, $panelId);

        $newSessionId = (string) $store->getId();
        $newToken = (string) $store->token();

        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($attackerSessionId, $newSessionId);
        $this->assertNotSame('', $newToken);
        $this->assertNotSame($preLoginToken, $newToken);

        ['id' => $persistedSessionId, 'token' => $persistedToken] = $this->persistAndResetSession();

        $this->assertSame($newSessionId, $persistedSessionId);
        $this->assertSame($newToken, $persistedToken);

        $this->callWithCookies('GET', $protectedPath, [$sessionCookie => $persistedSessionId])
            ->assertOk();

        $this->assertAuthenticatedAs($user);

        $this->resetSessionState();

        $this->callWithCookies('GET', $protectedPath, [$sessionCookie => $attackerSessionId])
            ->assertRedirect(route('filament.'.$panelId.'.auth.login'));

        $this->assertGuest();
    }

    #[DataProvider('panels')]
    public function test_explicit_logout_invalidates_server_session_and_rotates_csrf_token(
        string $panelId,
        SystemRole $role,
        string $loginPath,
        string $protectedPath,
    ): void {
        $user = $this->userWithRole($role, $panelId.'-logout@example.test');
        $sessionCookie = (string) config('session.cookie');

        $this->get($loginPath)->assertOk();
        $this->loginViaFilament($user, $panelId);

        ['id' => $sessionId, 'token' => $csrfToken] = $this->persistAndResetSession();
        $this->assertNotSame('', $sessionId);
        $this->assertNotSame('', $csrfToken);

        $this->callWithCookies('GET', $protectedPath, [$sessionCookie => $sessionId])
            ->assertOk();

        $this->resetSessionState();

        $this->callWithCookies(
            'POST',
            route('filament.'.$panelId.'.auth.logout'),
            [$sessionCookie => $sessionId],
        )->assertRedirect(route('filament.'.$panelId.'.auth.login'));

        $this->assertGuest();

        $store = $this->app['session']->driver();
        $postLogoutSessionId = (string) $store->getId();
        $postLogoutToken = (string) $store->token();

        $this->assertNotSame($sessionId, $postLogoutSessionId);
        $this->assertNotSame('', $postLogoutToken);
        $this->assertNotSame($csrfToken, $postLogoutToken);
        $this->assertSame([], $this->authenticationSessionKeys($store->all()));

        $this->resetSessionState();

        $this->callWithCookies('GET', $protectedPath, [$sessionCookie => $sessionId])
            ->assertRedirect(route('filament.'.$panelId.'.auth.login'));

        $this->assertGuest();

        $logoutRows = DB::table('activity_log')
            ->where('description', 'authentication.logout')
            ->get();
        $this->assertCount(1, $logoutRows);
        $this->assertSame(
            (int) $user->getKey(),
            (int) $logoutRows->firstOrFail()->causer_id,
        );
    }

    #[DataProvider('panels')]
    public function test_logout_audit_failure_propagates_and_still_invalidates_session_and_remember_cookie(
        string $panelId,
        SystemRole $role,
        string $loginPath,
        string $protectedPath,
    ): void {
        $user = $this->userWithRole($role, $panelId.'-logout-audit-failure@example.test');
        $sessionCookie = (string) config('session.cookie');

        $this->get($loginPath)->assertOk();
        $this->loginViaFilament($user, $panelId, remember: true);

        $recaller = $this->queuedRememberCookie();
        $recallerName = $recaller->getName();
        $recallerValue = (string) $recaller->getValue();

        $this->app['cookie']->unqueue($recallerName);

        $oldRememberToken = (string) DB::table('users')
            ->where('id', $user->getKey())
            ->value('remember_token');

        $this->assertNotSame('', $oldRememberToken);

        ['id' => $sessionId, 'token' => $csrfToken] = $this->persistAndResetSession();

        $this->app->instance(AuditLogger::class, new class implements AuditLogger
        {
            public function record(AuditEventData $event): void
            {
                throw new RuntimeException('Audit indisponible');
            }
        });

        $response = $this->callWithCookies(
            'POST',
            route('filament.'.$panelId.'.auth.logout'),
            [
                $sessionCookie => $sessionId,
                $recallerName => $recallerValue,
            ],
        );

        $response->assertStatus(500);
        $response->assertCookieExpired($recallerName);

        $this->assertGuest();

        $store = $this->app['session']->driver();
        $postLogoutSessionId = (string) $store->getId();
        $postLogoutToken = (string) $store->token();

        $this->assertNotSame($sessionId, $postLogoutSessionId);
        $this->assertNotSame('', $postLogoutToken);
        $this->assertNotSame($csrfToken, $postLogoutToken);
        $this->assertSame([], $this->authenticationSessionKeys($store->all()));

        $newRememberToken = (string) DB::table('users')
            ->where('id', $user->getKey())
            ->value('remember_token');

        $this->assertNotSame('', $newRememberToken);
        $this->assertNotSame($oldRememberToken, $newRememberToken);
        $this->assertSame(
            ['authentication.login_succeeded'],
            DB::table('activity_log')->orderBy('id')->pluck('description')->all(),
        );

        $this->resetSessionState();

        $this->callWithCookies('GET', $protectedPath, [$sessionCookie => $sessionId])
            ->assertRedirect(route('filament.'.$panelId.'.auth.login'));

        $this->assertGuest();

        $this->resetSessionState();

        $this->callWithCookies('GET', $protectedPath, [$recallerName => $recallerValue])
            ->assertRedirect(route('filament.'.$panelId.'.auth.login'));

        $this->assertGuest();
    }

    #[DataProvider('panels')]
    public function test_logout_clears_remember_cookie_and_prevents_reauthentication(
        string $panelId,
        SystemRole $role,
        string $loginPath,
        string $protectedPath,
    ): void {
        $user = $this->userWithRole($role, $panelId.'-remember@example.test');
        $sessionCookie = (string) config('session.cookie');

        $this->get($loginPath)->assertOk();
        $this->loginViaFilament($user, $panelId, remember: true);

        $recaller = $this->queuedRememberCookie();
        $recallerName = $recaller->getName();
        $recallerValue = (string) $recaller->getValue();

        $this->app['cookie']->unqueue($recallerName);

        $oldRememberToken = (string) DB::table('users')
            ->where('id', $user->getKey())
            ->value('remember_token');

        $this->assertNotSame('', $oldRememberToken);
        $this->assertStringContainsString($oldRememberToken, $recallerValue);

        ['id' => $sessionId] = $this->persistAndResetSession();

        $response = $this->callWithCookies(
            'POST',
            route('filament.'.$panelId.'.auth.logout'),
            [
                $sessionCookie => $sessionId,
                $recallerName => $recallerValue,
            ],
        );

        $response->assertRedirect(route('filament.'.$panelId.'.auth.login'));
        $response->assertCookieExpired($recallerName);
        $this->assertGuest();

        $newRememberToken = (string) DB::table('users')
            ->where('id', $user->getKey())
            ->value('remember_token');

        $this->assertNotSame('', $newRememberToken);
        $this->assertNotSame($oldRememberToken, $newRememberToken);

        $this->resetSessionState();

        $this->callWithCookies('GET', $protectedPath, [$sessionCookie => $sessionId])
            ->assertRedirect(route('filament.'.$panelId.'.auth.login'));

        $this->assertGuest();

        $this->resetSessionState();

        $this->callWithCookies('GET', $protectedPath, [$recallerName => $recallerValue])
            ->assertRedirect(route('filament.'.$panelId.'.auth.login'));

        $this->assertGuest();
    }

    #[DataProvider('panels')]
    public function test_authenticate_session_rejects_session_after_password_change(
        string $panelId,
        SystemRole $role,
        string $loginPath,
        string $protectedPath,
    ): void {
        $user = $this->userWithRole($role, $panelId.'-password-change@example.test');
        $sessionCookie = (string) config('session.cookie');

        $this->get($loginPath)->assertOk();
        $this->loginViaFilament($user, $panelId);

        ['id' => $sessionId] = $this->persistAndResetSession();

        DB::table('users')
            ->where('id', $user->getKey())
            ->update(['password' => Hash::make('MotDePasseModifie-9482!')]);

        $this->callWithCookies('GET', $protectedPath, [$sessionCookie => $sessionId])
            ->assertRedirect(route('filament.'.$panelId.'.auth.login'));

        $this->assertGuest();
        $this->assertSame(
            [],
            $this->authenticationSessionKeys($this->app['session']->driver()->all()),
        );

        $logoutRows = DB::table('activity_log')
            ->where('description', 'authentication.logout')
            ->get();

        $this->assertCount(1, $logoutRows);
        $this->assertSame(
            (int) $user->getKey(),
            (int) $logoutRows->firstOrFail()->causer_id,
        );

        $this->resetSessionState();

        $this->callWithCookies('GET', $protectedPath, [$sessionCookie => $sessionId])
            ->assertRedirect(route('filament.'.$panelId.'.auth.login'));

        $this->assertGuest();
    }

    #[DataProvider('panels')]
    public function test_expired_session_is_rejected_without_authentication_event(
        string $panelId,
        SystemRole $role,
        string $loginPath,
        string $protectedPath,
    ): void {
        $user = $this->userWithRole($role, $panelId.'-expired@example.test');
        $sessionCookie = (string) config('session.cookie');

        $this->get($loginPath)->assertOk();
        $this->loginViaFilament($user, $panelId);

        ['id' => $sessionId] = $this->persistAndResetSession();

        $this->assertSame(1, DB::table('activity_log')->count());

        try {
            $this->travel(((int) config('session.lifetime') + 1))->minutes();

            $this->callWithCookies('GET', $protectedPath, [$sessionCookie => $sessionId])
                ->assertRedirect(route('filament.'.$panelId.'.auth.login'));

            $this->assertGuest();
            $this->assertSame(1, DB::table('activity_log')->count());
        } finally {
            $this->travelBack();
        }
    }

    #[DataProvider('panels')]
    public function test_invalid_session_cookie_is_rejected(
        string $panelId,
        SystemRole $role,
        string $loginPath,
        string $protectedPath,
    ): void {
        $sessionCookie = (string) config('session.cookie');

        foreach (['invalid-session-cookie', Str::random(40)] as $invalidSessionId) {
            $this->resetSessionState();

            $this->callWithCookies('GET', $protectedPath, [$sessionCookie => $invalidSessionId])
                ->assertRedirect(route('filament.'.$panelId.'.auth.login'));

            $this->assertGuest();
        }

        $this->assertSame(0, DB::table('activity_log')->count());
    }

    #[DataProvider('panels')]
    public function test_login_and_logout_audit_events_do_not_leak_secrets(
        string $panelId,
        SystemRole $role,
        string $loginPath,
        string $protectedPath,
    ): void {
        $password = 'MotDePasseSecret-7391!';
        $user = $this->userWithRole($role, $panelId.'-secrets@example.test', $password);
        $storedHash = (string) DB::table('users')->where('id', $user->getKey())->value('password');
        $sessionCookie = (string) config('session.cookie');

        /** @var list<array{message: string, context: array<string, mixed>}> $logs */
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logs): void {
            $logs[] = [
                'message' => $event->message,
                'context' => $event->context,
            ];
        });

        $this->get($loginPath)->assertOk();
        $this->loginViaFilament($user, $panelId, $password, remember: true);

        $recaller = $this->queuedRememberCookie();
        $recallerName = $recaller->getName();
        $recallerValue = (string) $recaller->getValue();
        $this->app['cookie']->unqueue($recallerName);

        $rememberToken = (string) DB::table('users')
            ->where('id', $user->getKey())
            ->value('remember_token');

        ['id' => $sessionId, 'token' => $csrfToken] = $this->persistAndResetSession();

        $this->assertNotSame('', $sessionId);
        $this->assertNotSame('', $csrfToken);
        $this->assertNotSame('', $rememberToken);

        $this->callWithCookies(
            'POST',
            route('filament.'.$panelId.'.auth.logout'),
            [
                $sessionCookie => $sessionId,
                $recallerName => $recallerValue,
            ],
        )->assertRedirect(route('filament.'.$panelId.'.auth.login'));

        $newRememberToken = (string) DB::table('users')
            ->where('id', $user->getKey())
            ->value('remember_token');

        $rows = DB::table('activity_log')->orderBy('id')->get();
        $descriptions = $rows->pluck('description')->all();

        $this->assertSame(
            ['authentication.login_succeeded', 'authentication.logout'],
            $descriptions,
        );

        $serializedRows = json_encode(
            $rows->map(static fn (object $row): array => (array) $row)->all(),
            JSON_THROW_ON_ERROR,
        );
        $serializedLogs = json_encode($logs, JSON_THROW_ON_ERROR);

        $secrets = array_filter([
            $user->email,
            $password,
            $storedHash,
            $rememberToken,
            $recallerValue,
            $sessionId,
            $csrfToken,
            (string) $this->app['session']->driver()->getId(),
            (string) $this->app['session']->driver()->token(),
            $newRememberToken,
        ], static fn (string $value): bool => $value !== '');

        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $serializedRows);
            $this->assertStringNotContainsString($secret, $serializedLogs);
        }
    }

    public function test_logout_without_authenticated_user_is_safe_and_not_audited(): void
    {
        $this->assertGuest();

        event(new Logout('web', null));
        event(new CurrentDeviceLogout('web', null));
        Auth::logout();

        $this->assertGuest();
        $this->assertSame(0, DB::table('activity_log')->count());
    }

    #[DataProvider('panels')]
    public function test_guest_logout_request_redirects_to_panel_login_without_error(
        string $panelId,
        SystemRole $role,
        string $loginPath,
        string $protectedPath,
    ): void {
        $this->assertGuest();

        $this->post(route('filament.'.$panelId.'.auth.logout'))
            ->assertRedirect(route('filament.'.$panelId.'.auth.login'));

        $this->assertGuest();
        $this->assertSame(0, DB::table('activity_log')->count());
    }

    public function test_both_panels_apply_identical_session_csrf_and_logout_protections(): void
    {
        $persistentMiddleware = app(PersistentMiddleware::class)->getPersistentMiddleware();

        $this->assertContains(FilamentAuthenticate::class, $persistentMiddleware);
        $this->assertContains(FilamentAuthenticateSession::class, $persistentMiddleware);

        foreach ([PanelAccess::ADMIN, PanelAccess::EMPLOYEE] as $panelId) {
            $panel = app(PanelRegistry::class)->get($panelId);
            $middleware = $panel->getMiddleware();

            $this->assertSame($panelId, $panel->getId());
            $this->assertContains(EncryptCookies::class, $middleware);
            $this->assertContains(AddQueuedCookiesToResponse::class, $middleware);
            $this->assertContains(StartSession::class, $middleware);
            $this->assertContains(ShareErrorsFromSession::class, $middleware);
            $this->assertContains(PreventRequestForgery::class, $middleware);
            $this->assertContains(FilamentAuthenticateSession::class, $middleware);
            $this->assertSame([FilamentAuthenticate::class], $panel->getAuthMiddleware());
            $this->assertSame(AuditLogin::class, $panel->getLoginRouteAction());

            $logoutRoute = RouteFacade::getRoutes()->getByName('filament.'.$panelId.'.auth.logout');

            $this->assertInstanceOf(Route::class, $logoutRoute);
            $this->assertContains('POST', $logoutRoute->methods());
            $this->assertSame(LogoutController::class, $logoutRoute->getActionName());
        }
    }

    public function test_authorization_denial_keeps_valid_session_without_logout_event(): void
    {
        $user = $this->userWithRole(SystemRole::Employee, 'session-authorization@example.test');
        $sessionCookie = (string) config('session.cookie');

        $this->get('/employee/login')->assertOk();
        $this->loginViaFilament($user, PanelAccess::EMPLOYEE);

        ['id' => $sessionId] = $this->persistAndResetSession();

        $this->callWithCookies('GET', '/admin', [$sessionCookie => $sessionId])
            ->assertForbidden();

        $this->assertSame(
            ['authentication.login_succeeded'],
            DB::table('activity_log')->orderBy('id')->pluck('description')->all(),
        );

        $this->resetSessionState();

        $this->callWithCookies('GET', '/employee', [$sessionCookie => $sessionId])
            ->assertOk();

        $this->assertAuthenticatedAs($user);
    }

    private function userWithRole(
        SystemRole $role,
        string $email,
        string $password = 'password',
    ): User {
        $roleModel = Role::query()->where('code', $role->value)->firstOrFail();

        $user = User::factory()->create([
            'email' => $email,
            'password' => Hash::make($password),
        ]);

        $user->role()->associate($roleModel);
        $user->save();

        return $user;
    }

    private function loginViaFilament(
        User $user,
        string $panelId,
        string $password = 'password',
        bool $remember = false,
    ): void {
        Filament::setCurrentPanel(app(PanelRegistry::class)->get($panelId));

        Livewire::test(AuditLogin::class)
            ->fillForm([
                'email' => $user->email,
                'password' => $password,
                'remember' => $remember,
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors();
    }

    /**
     * @return array{id: string, token: string}
     */
    private function persistAndResetSession(): array
    {
        $store = $this->app['session']->driver();

        $store->save();

        $id = (string) $store->getId();
        $token = (string) $store->token();

        $store->flush();
        Auth::forgetGuards();

        return ['id' => $id, 'token' => $token];
    }

    private function resetSessionState(): void
    {
        $this->app['session']->driver()->flush();
        Auth::forgetGuards();
    }

    /**
     * @param  array<string, string>  $cookies
     */
    private function callWithCookies(string $method, string $uri, array $cookies): TestResponse
    {
        $encryptedCookies = [];

        foreach ($cookies as $name => $value) {
            $encryptedCookies[$name] = encrypt(
                CookieValuePrefix::create($name, app('encrypter')->getKey()).$value,
                false,
            );
        }

        return $this->call($method, $uri, [], $encryptedCookies);
    }

    private function queuedRememberCookie(): Cookie
    {
        $cookie = collect($this->app['cookie']->getQueuedCookies())
            ->first(static fn (Cookie $cookie): bool => str_starts_with($cookie->getName(), 'remember_'));

        $this->assertInstanceOf(Cookie::class, $cookie);

        return $cookie;
    }

    /**
     * @param  array<string, mixed>  $sessionData
     * @return list<string>
     */
    private function authenticationSessionKeys(array $sessionData): array
    {
        return array_values(array_filter(
            array_keys($sessionData),
            static fn (string $key): bool => str_starts_with($key, 'login_')
                || str_starts_with($key, 'password_hash_'),
        ));
    }
}
