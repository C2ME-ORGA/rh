<?php

namespace Tests\Feature\Filament;

use App\Models\User;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Role;
use App\Support\Filament\PanelAccess;
use App\Support\Filament\PanelDefaults;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Filament\Enums\ThemeMode;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FilamentThemeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AuthorizationSeeder::class);
    }

    public function test_both_panels_share_the_c2me_vite_theme(): void
    {
        foreach ([PanelAccess::ADMIN, PanelAccess::EMPLOYEE] as $panelId) {
            $panel = $this->panel($panelId);

            $this->assertSame(PanelDefaults::VITE_THEME, $panel->getViteTheme());
        }

        $this->assertFileExists(resource_path('css/filament/c2me/theme.css'));

        $viteConfig = file_get_contents(base_path('vite.config.js'));

        $this->assertIsString($viteConfig);
        $this->assertStringContainsString('resources/css/filament/c2me/theme.css', $viteConfig);
    }

    public function test_both_panels_share_the_same_c2me_primary_palette(): void
    {
        $adminPrimary = $this->panel(PanelAccess::ADMIN)->getColors()['primary'];
        $employeePrimary = $this->panel(PanelAccess::EMPLOYEE)->getColors()['primary'];

        $this->assertSame($adminPrimary, $employeePrimary);
        $this->assertSame(PanelDefaults::PRIMARY_PALETTE, $adminPrimary);
        $this->assertSame('#0050D7', $adminPrimary[600]);
    }

    public function test_theme_starts_in_system_mode_and_exposes_light_and_dark_modes(): void
    {
        foreach ([PanelAccess::ADMIN, PanelAccess::EMPLOYEE] as $panelId) {
            $panel = $this->panel($panelId);

            $this->assertSame(ThemeMode::System, $panel->getDefaultThemeMode());
            $this->assertTrue($panel->hasDarkMode());
            $this->assertFalse($panel->isDarkModeForced());
        }
    }

    public function test_both_panels_show_the_theme_switcher(): void
    {
        foreach ([PanelAccess::ADMIN, PanelAccess::EMPLOYEE] as $panelId) {
            $this->assertTrue($this->panel($panelId)->hasThemeSwitcher());
        }

        $admin = $this->userWithRole(SystemRole::TechnicalAdmin);

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertSee('fi-theme-switcher', false)
            ->assertSee('fi-theme-switcher-btn', false);
    }

    public function test_both_panels_have_a_collapsible_sidebar_on_desktop(): void
    {
        foreach ([PanelAccess::ADMIN, PanelAccess::EMPLOYEE] as $panelId) {
            $this->assertTrue($this->panel($panelId)->isSidebarCollapsibleOnDesktop());
        }
    }

    public function test_both_panels_use_the_light_and_dark_c2me_horizontal_logos(): void
    {
        foreach ([PanelAccess::ADMIN, PanelAccess::EMPLOYEE] as $panelId) {
            $panel = $this->panel($panelId);

            $this->assertSame('images/logo_wide.png', PanelDefaults::LOGO_LIGHT);
            $this->assertSame('images/logo_wide_white.png', PanelDefaults::LOGO_DARK);
            $this->assertSame(asset(PanelDefaults::LOGO_LIGHT), $panel->getBrandLogo());
            $this->assertSame(asset(PanelDefaults::LOGO_DARK), $panel->getDarkModeBrandLogo());
            $this->assertSame(PanelDefaults::LOGO_HEIGHT, $panel->getBrandLogoHeight());
        }

        $this->assertFileExists(public_path(PanelDefaults::LOGO_LIGHT));
        $this->assertFileExists(public_path(PanelDefaults::LOGO_DARK));
    }

    public function test_four_official_png_logos_are_available_with_expected_dimensions(): void
    {
        $expected = [
            'logo_wide.png' => [512, 200],
            'logo_wide_white.png' => [512, 200],
            'logo_carre.png' => [320, 320],
            'logo_carre_white.png' => [320, 320],
        ];

        foreach ($expected as $file => [$width, $height]) {
            $path = public_path('images/'.$file);

            $this->assertFileExists($path);

            $imageInfo = getimagesize($path);
            $this->assertIsArray($imageInfo);
            $this->assertSame(IMAGETYPE_PNG, $imageInfo[2]);
            $this->assertSame($width, $imageInfo[0]);
            $this->assertSame($height, $imageInfo[1]);

            $header = file_get_contents($path, false, null, 0, 26);
            $this->assertIsString($header);
            $this->assertSame(6, ord($header[25]), "{$file} doit être un PNG RGBA avec transparence.");
        }
    }

    public function test_dark_logo_uses_a_white_support_only_in_dark_mode(): void
    {
        $themeCss = file_get_contents(base_path(PanelDefaults::VITE_THEME));

        $this->assertIsString($themeCss);
        $this->assertMatchesRegularExpression(
            '/:root\.dark\s+\.fi-logo-dark\s*\{[^}]*background-color:\s*#FFFFFF;/s',
            $themeCss,
        );
        $this->assertStringContainsString('box-sizing: content-box;', $themeCss);
        $this->assertDoesNotMatchRegularExpression(
            '/(?<!:root\.dark\s)\.fi-logo-dark\s*\{[^}]*background-color:/s',
            $themeCss,
        );
        $this->assertDoesNotMatchRegularExpression(
            '/\.fi-logo-light\s*\{[^}]*background-color:/s',
            $themeCss,
        );
    }

    public function test_theme_tailwind_sources_cover_panel_components_without_frontend_templates(): void
    {
        $themeCss = file_get_contents(base_path(PanelDefaults::VITE_THEME));

        $this->assertIsString($themeCss);

        foreach ([
            "@source '../../../../app/Domains/**/*.php';",
            "@source '../../../../app/Domains/**/*.blade.php';",
            "@source '../../../../app/Shared/**/*.php';",
            "@source '../../../../app/Shared/**/*.blade.php';",
            "@source '../../../../app/Support/Filament/**/*.php';",
            "@source '../../../../app/Support/Filament/**/*.blade.php';",
            "@source '../../../../resources/views/filament/**/*.blade.php';",
            "@source '../../../../resources/views/livewire/**/*.blade.php';",
            "@source '../../../../resources/views/components/**/*.blade.php';",
        ] as $source) {
            $this->assertStringContainsString($source, $themeCss);
        }

        $this->assertStringNotContainsString("@source '../../../../resources/views/**/*.blade.php';", $themeCss);
        $this->assertStringNotContainsString("@source '../../../../vendor/", $themeCss);
    }

    public function test_both_login_pages_render_the_shared_theme_and_horizontal_logos(): void
    {
        foreach (['/admin/login', '/employee/login'] as $loginPath) {
            $response = $this->get($loginPath);

            $response->assertOk();
            $response->assertSee('--default-theme-mode: system;', false);
            $response->assertSee('fi-logo-light', false);
            $response->assertSee('fi-logo-dark', false);
            $response->assertSee('images/logo_wide.png', false);
            $response->assertSee('images/logo_wide_white.png', false);
            $response->assertSee('height: '.PanelDefaults::LOGO_HEIGHT, false);
            $response->assertSee('filament:theme:mode', false);
        }
    }

    private function panel(string $panelId): Panel
    {
        return app(PanelRegistry::class)->get($panelId);
    }

    private function userWithRole(SystemRole $role): User
    {
        $roleModel = Role::query()->where('code', $role->value)->firstOrFail();
        $user = User::factory()->create([
            'email' => $role->value.'@example.test',
        ]);

        $user->role()->associate($roleModel);
        $user->save();

        return $user;
    }
}
