<?php

namespace App\Support\Filament;

use App\Support\Filament\Auth\AuditLogin;
use App\Support\Filament\Auth\RequestPasswordReset;
use App\Support\Filament\Auth\ResetPassword;
use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

final class PanelDefaults
{
    public const string VITE_THEME = 'resources/css/filament/c2me/theme.css';

    public const string LOGO_LIGHT = 'images/logo_wide.png';

    public const string LOGO_DARK = 'images/logo_wide_white.png';

    public const string LOGO_HEIGHT = '3rem';

    /**
     * Palette primaire C2ME ancrée sur #0050D7 (teinte 600) pour conserver
     * des boutons principaux conformes à la marque et accessibles (AA).
     *
     * @var array<int, string>
     */
    public const array PRIMARY_PALETTE = [
        50 => '#E8F1FF',
        100 => '#D0E2FF',
        200 => '#A6C8FF',
        300 => '#73A7FF',
        400 => '#3D7FF0',
        500 => '#1F66E0',
        600 => '#0050D7',
        700 => '#0042B3',
        800 => '#06358C',
        900 => '#0A2B69',
        950 => '#071D49',
    ];

    public static function configure(Panel $panel): Panel
    {
        return $panel
            ->viteTheme(self::VITE_THEME)
            ->colors([
                'primary' => self::PRIMARY_PALETTE,
            ])
            ->darkMode()
            ->themeSwitcher()
            ->defaultThemeMode(ThemeMode::System)
            ->sidebarCollapsibleOnDesktop()
            ->brandLogo(fn (): string => asset(self::LOGO_LIGHT))
            ->darkModeBrandLogo(fn (): string => asset(self::LOGO_DARK))
            ->brandLogoHeight(self::LOGO_HEIGHT)
            ->login(AuditLogin::class)
            ->passwordReset(RequestPasswordReset::class, ResetPassword::class)
            ->renderHook(
                PanelsRenderHook::SCRIPTS_AFTER,
                fn (): View => view('filament.partials.scroll-regions'),
            )
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
