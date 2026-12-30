<?php

namespace Tests\Feature\Filament;

use App\Shared\Authorization\Enums\SystemRole;
use App\Support\Filament\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use App\Support\Filament\Auth\RequestPasswordReset;
use App\Support\Filament\Auth\ResetPassword;
use App\Support\Filament\PanelAccess;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Filament\Auth\Notifications\ResetPassword as FilamentResetPasswordNotification;
use Filament\PanelRegistry;
use Illuminate\Auth\Notifications\ResetPassword as LaravelResetPasswordNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\Support\Authentication\InteractsWithPasswordRecovery;
use Tests\TestCase;

class FilamentPasswordRecoveryTest extends TestCase
{
    use InteractsWithPasswordRecovery;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AuthorizationSeeder::class);
        $this->app->setLocale('fr');
    }

    public function test_both_panels_configure_shared_password_reset_pages_and_signed_reset_routes(): void
    {
        foreach ([PanelAccess::ADMIN, PanelAccess::EMPLOYEE] as $panelId) {
            $panel = app(PanelRegistry::class)->get($panelId);

            $this->assertTrue($panel->hasPasswordReset());
            $this->assertSame(RequestPasswordReset::class, $panel->getRequestPasswordResetRouteAction());
            $this->assertSame(ResetPassword::class, $panel->getResetPasswordRouteAction());

            $requestRoute = RouteFacade::getRoutes()->getByName('filament.'.$panelId.'.auth.password-reset.request');
            $resetRoute = RouteFacade::getRoutes()->getByName('filament.'.$panelId.'.auth.password-reset.reset');

            $this->assertInstanceOf(Route::class, $requestRoute);
            $this->assertInstanceOf(Route::class, $resetRoute);
            $this->assertContains('GET', $requestRoute->methods());
            $this->assertContains('GET', $resetRoute->methods());
            $this->assertContains('signed', $resetRoute->gatherMiddleware());
            $this->assertStringContainsString($panelId.'/password-reset/request', $requestRoute->uri());
            $this->assertStringContainsString($panelId.'/password-reset/reset', $resetRoute->uri());
        }
    }

    public function test_both_login_pages_display_the_forgot_password_action(): void
    {
        foreach ([
            PanelAccess::ADMIN => '/admin/login',
            PanelAccess::EMPLOYEE => '/employee/login',
        ] as $panelId => $loginPath) {
            $this->get($loginPath)
                ->assertOk()
                ->assertSee('Mot de passe oublié ?')
                ->assertSee(route('filament.'.$panelId.'.auth.password-reset.request'), false);
        }
    }

    public function test_request_and_reset_pages_render_c2me_theme_in_french_for_both_panels(): void
    {
        foreach ([
            PanelAccess::ADMIN => SystemRole::Management,
            PanelAccess::EMPLOYEE => SystemRole::Employee,
        ] as $panelId => $role) {
            $this->get(route('filament.'.$panelId.'.auth.password-reset.request'))
                ->assertOk()
                ->assertSee('Mot de passe oublié ?')
                ->assertSee("Envoyer l'email")
                ->assertSee('--default-theme-mode: system;', false)
                ->assertSee('fi-logo-light', false)
                ->assertSee('fi-logo-dark', false)
                ->assertSee('images/logo_wide.png', false)
                ->assertSee('images/logo_wide_white.png', false);

            $user = $this->userWithRole($role, $panelId.'-filament-page@example.test');
            $token = Password::broker()->createToken($user);

            $this->get($this->trustedResetUrlFor($panelId, $user, $token))
                ->assertOk()
                ->assertSee('Réinitialiser votre mot de passe')
                ->assertSee('Confirmer le mot de passe')
                ->assertSee('--default-theme-mode: system;', false)
                ->assertSee('fi-logo-light', false)
                ->assertSee('fi-logo-dark', false)
                ->assertSee('images/logo_wide.png', false)
                ->assertSee('images/logo_wide_white.png', false);
        }
    }

    public function test_reset_notification_is_native_french_and_uses_c2me_mail_theme(): void
    {
        $user = $this->userWithRole(
            SystemRole::Management,
            'notification-recovery@example.test',
        );
        $token = Password::broker()->createToken($user);
        $url = $this->trustedResetUrlFor(PanelAccess::ADMIN, $user, $token);

        $notification = new ResetPasswordNotification($token);
        $notification->url = $url;

        $this->assertInstanceOf(FilamentResetPasswordNotification::class, $notification);
        $this->assertInstanceOf(LaravelResetPasswordNotification::class, $notification);
        $this->assertContains(ShouldQueue::class, class_implements($notification));

        $mail = $notification->toMail($user);

        $this->assertSame('Réinitialisation de votre mot de passe — RH C2ME', $mail->subject);
        $this->assertSame('Réinitialiser mon mot de passe', $mail->actionText);
        $this->assertSame($url, $mail->actionUrl);
        $this->assertSame('c2me', $mail->theme);

        $body = implode("\n", [...$mail->introLines, ...$mail->outroLines]);

        $this->assertStringContainsString('demande de réinitialisation de mot de passe', $body);
        $this->assertStringContainsString('valable pendant 60 minutes', $body);
        $this->assertStringContainsString('ne peut être utilisé qu’une seule fois', $body);
        $this->assertStringContainsString('ignorer ce message', $body);
        $this->assertStringNotContainsString($user->name, $body);
        $this->assertStringNotContainsString($user->email, $body);

        $html = (string) $mail->render();

        $this->assertStringContainsString('#0050d7', strtolower($html));
        $this->assertStringContainsString('Inter', $html);
        $this->assertStringContainsString('RH C2ME', $html);
        $this->assertStringContainsString('Réinitialiser mon mot de passe', $html);
    }
}
