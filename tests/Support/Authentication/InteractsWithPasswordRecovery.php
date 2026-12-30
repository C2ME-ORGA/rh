<?php

namespace Tests\Support\Authentication;

use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Role;
use App\Support\Filament\Auth\AuditLogin;
use App\Support\Filament\Auth\ResetPassword;
use App\Support\Filament\PanelAccess;
use Filament\Facades\Filament;
use Filament\PanelRegistry;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Cookie;

trait InteractsWithPasswordRecovery
{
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

    protected function activatePanel(string $panelId): void
    {
        Filament::setCurrentPanel(app(PanelRegistry::class)->get($panelId));
    }

    protected function userWithRole(
        SystemRole $role,
        string $email,
        string $password = 'password',
    ): User {
        $roleModel = Role::query()
            ->where('code', $role->value)
            ->firstOrFail();

        $user = User::factory()->create([
            'email' => $email,
            'password' => Hash::make($password),
        ]);

        $user->role()->associate($roleModel);
        $user->save();

        return $user;
    }

    protected function trustedResetUrlFor(string $panelId, User $user, string $token): string
    {
        $trustedRoot = rtrim((string) config('app.url'), '/');
        $generator = clone app('url');
        $generator->setRequest(Request::create($trustedRoot));

        $panel = app(PanelRegistry::class)->get($panelId);

        return $generator->signedRoute(
            $panel->generateRouteName('auth.password-reset.reset'),
            [
                'email' => $user->getEmailForPasswordReset(),
                'token' => $token,
            ],
        );
    }

    protected function resetViaLivewire(
        string $panelId,
        string $email,
        string $token,
        string $password,
        string $passwordConfirmation,
    ): Testable {
        $this->activatePanel($panelId);

        return Livewire::test(ResetPassword::class, [
            'email' => $email,
            'token' => $token,
        ])
            ->fillForm([
                'password' => $password,
                'passwordConfirmation' => $passwordConfirmation,
            ])
            ->call('resetPassword');
    }

    protected function loginViaFilament(
        User $user,
        string $panelId,
        string $password = 'password',
        bool $remember = false,
    ): void {
        $this->activatePanel($panelId);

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
    protected function persistAndResetSession(): array
    {
        $store = $this->app['session']->driver();

        $store->save();

        $id = (string) $store->getId();
        $token = (string) $store->token();

        $store->flush();
        Auth::forgetGuards();

        return ['id' => $id, 'token' => $token];
    }

    protected function resetSessionState(): void
    {
        $this->app['session']->driver()->flush();
        Auth::forgetGuards();
    }

    /**
     * @param  array<string, string>  $cookies
     */
    protected function callWithCookies(string $method, string $uri, array $cookies): TestResponse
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

    protected function queuedRememberCookie(): Cookie
    {
        $cookie = collect($this->app['cookie']->getQueuedCookies())
            ->first(static fn (Cookie $cookie): bool => str_starts_with($cookie->getName(), 'remember_'));

        $this->assertInstanceOf(Cookie::class, $cookie);

        return $cookie;
    }
}
