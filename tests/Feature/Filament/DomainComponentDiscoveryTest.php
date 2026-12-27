<?php

namespace Tests\Feature\Filament;

use App\Support\Filament\DomainComponentDiscovery;
use App\Support\Filament\Pages\AdminDashboard;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Tests\Fixtures\FilamentDomains\Alpha\Filament\Pages\AlphaPage;
use Tests\Fixtures\FilamentDomains\Alpha\Filament\Resources\AlphaResource;
use Tests\Fixtures\FilamentDomains\Alpha\Filament\Widgets\AlphaWidget;
use Tests\Fixtures\FilamentDomains\Beta\Filament\Pages\BetaPage;
use Tests\Fixtures\FilamentDomains\Beta\Filament\Resources\BetaResource;
use Tests\Fixtures\FilamentDomains\Beta\Filament\Widgets\BetaWidget;
use Tests\Fixtures\FilamentDomains\PagesOnly\Filament\Pages\PagesOnlyPage;
use Tests\TestCase;

class DomainComponentDiscoveryTest extends TestCase
{
    private function fixtureDomainsPath(): string
    {
        return base_path('tests/Fixtures/FilamentDomains');
    }

    private function fixtureNamespacePrefix(): string
    {
        return 'Tests\\Fixtures\\FilamentDomains';
    }

    private function discoverFixturePanel(?string $panelId = 'fixtures'): Panel
    {
        $panel = Panel::make()->id($panelId);

        return app(DomainComponentDiscovery::class)->discover(
            $panel,
            $this->fixtureDomainsPath(),
            $this->fixtureNamespacePrefix(),
        );
    }

    public function test_it_discovers_resources_from_multiple_domains(): void
    {
        $panel = $this->discoverFixturePanel();

        $this->assertContains(AlphaResource::class, $panel->getResources());
        $this->assertContains(BetaResource::class, $panel->getResources());
        $this->assertCount(2, $panel->getResources());
    }

    public function test_it_discovers_pages_from_multiple_domains(): void
    {
        $panel = $this->discoverFixturePanel();

        $this->assertContains(AlphaPage::class, $panel->getPages());
        $this->assertContains(BetaPage::class, $panel->getPages());
        $this->assertContains(PagesOnlyPage::class, $panel->getPages());
        $this->assertCount(3, $panel->getPages());
    }

    public function test_it_discovers_widgets_from_multiple_domains(): void
    {
        $panel = $this->discoverFixturePanel();

        $this->assertContains(AlphaWidget::class, $panel->getWidgets());
        $this->assertContains(BetaWidget::class, $panel->getWidgets());
        $this->assertCount(2, $panel->getWidgets());
    }

    public function test_it_ignores_domains_without_filament_directory(): void
    {
        $panel = $this->discoverFixturePanel();

        $this->assertDirectoryExists($this->fixtureDomainsPath().DIRECTORY_SEPARATOR.'NoFilament');
        $this->assertSame([], array_values(array_filter(
            $panel->getResourceDirectories(),
            fn (string $directory): bool => str_contains($directory, DIRECTORY_SEPARATOR.'NoFilament'.DIRECTORY_SEPARATOR),
        )));
        $this->assertSame([], array_values(array_filter(
            $panel->getPageDirectories(),
            fn (string $directory): bool => str_contains($directory, DIRECTORY_SEPARATOR.'NoFilament'.DIRECTORY_SEPARATOR),
        )));
        $this->assertSame([], array_values(array_filter(
            $panel->getWidgetDirectories(),
            fn (string $directory): bool => str_contains($directory, DIRECTORY_SEPARATOR.'NoFilament'.DIRECTORY_SEPARATOR),
        )));
    }

    public function test_it_discovers_a_domain_with_only_pages(): void
    {
        $panel = $this->discoverFixturePanel();

        $this->assertContains(PagesOnlyPage::class, $panel->getPages());
        $this->assertNotContains(PagesOnlyPage::class, $panel->getResources());
        $this->assertNotContains(PagesOnlyPage::class, $panel->getWidgets());
        $this->assertSame([], array_values(array_filter(
            $panel->getResourceDirectories(),
            fn (string $directory): bool => str_contains($directory, DIRECTORY_SEPARATOR.'PagesOnly'.DIRECTORY_SEPARATOR),
        )));
        $this->assertSame([], array_values(array_filter(
            $panel->getWidgetDirectories(),
            fn (string $directory): bool => str_contains($directory, DIRECTORY_SEPARATOR.'PagesOnly'.DIRECTORY_SEPARATOR),
        )));
    }

    public function test_it_does_not_register_duplicates_when_discovery_runs_twice(): void
    {
        $panel = $this->discoverFixturePanel();

        app(DomainComponentDiscovery::class)->discover(
            $panel,
            $this->fixtureDomainsPath(),
            $this->fixtureNamespacePrefix(),
        );

        $resources = $panel->getResources();
        $pages = $panel->getPages();
        $widgets = $panel->getWidgets();

        $this->assertSame(array_values(array_unique($resources)), array_values($resources));
        $this->assertSame(array_values(array_unique($pages)), array_values($pages));
        $this->assertSame(array_values(array_unique($widgets)), array_values($widgets));

        $this->assertCount(2, $resources);
        $this->assertCount(3, $pages);
        $this->assertCount(2, $widgets);

        $this->assertCount(2, $panel->getResourceDirectories());
        $this->assertCount(3, $panel->getPageDirectories());
        $this->assertCount(2, $panel->getWidgetDirectories());
    }

    public function test_it_uses_the_expected_domain_namespaces(): void
    {
        $panel = $this->discoverFixturePanel();
        $prefix = $this->fixtureNamespacePrefix();

        $this->assertContains("{$prefix}\\Alpha\\Filament\\Resources", $panel->getResourceNamespaces());
        $this->assertContains("{$prefix}\\Beta\\Filament\\Resources", $panel->getResourceNamespaces());
        $this->assertCount(2, $panel->getResourceNamespaces());

        $this->assertContains("{$prefix}\\Alpha\\Filament\\Pages", $panel->getPageNamespaces());
        $this->assertContains("{$prefix}\\Beta\\Filament\\Pages", $panel->getPageNamespaces());
        $this->assertContains("{$prefix}\\PagesOnly\\Filament\\Pages", $panel->getPageNamespaces());
        $this->assertCount(3, $panel->getPageNamespaces());

        $this->assertContains("{$prefix}\\Alpha\\Filament\\Widgets", $panel->getWidgetNamespaces());
        $this->assertContains("{$prefix}\\Beta\\Filament\\Widgets", $panel->getWidgetNamespaces());
        $this->assertCount(2, $panel->getWidgetNamespaces());
    }

    public function test_it_returns_the_panel_unchanged_when_domains_directory_does_not_exist(): void
    {
        $panel = Panel::make()->id('missing-domains');

        $result = app(DomainComponentDiscovery::class)->discover(
            $panel,
            base_path('tests/Fixtures/DoesNotExist'),
            $this->fixtureNamespacePrefix(),
        );

        $this->assertSame($panel, $result);
        $this->assertSame([], $panel->getResources());
        $this->assertSame([], $panel->getPages());
        $this->assertSame([], $panel->getWidgets());
    }

    public function test_real_admin_panel_starts_and_keeps_global_components(): void
    {
        $panel = app(PanelRegistry::class)->get('admin');

        $this->assertInstanceOf(Panel::class, $panel);
        $this->assertSame('admin', $panel->getId());
        $this->assertSame('admin', $panel->getPath());
        $this->assertTrue($panel->isDefault());

        $this->assertContains(AdminDashboard::class, $panel->getPages());
        $this->assertContains(AccountWidget::class, $panel->getWidgets());
        $this->assertContains(FilamentInfoWidget::class, $panel->getWidgets());

        $this->assertNotContains(app_path('Filament/Resources'), $panel->getResourceDirectories());
        $this->assertNotContains(app_path('Filament/Pages'), $panel->getPageDirectories());
        $this->assertNotContains(app_path('Filament/Widgets'), $panel->getWidgetDirectories());
    }
}
