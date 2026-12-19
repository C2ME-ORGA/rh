<?php

namespace Tests\Feature;

use App\Domains\Contracts\Providers\ContractsServiceProvider;
use App\Domains\Documents\Providers\DocumentsServiceProvider;
use App\Domains\Employees\Providers\EmployeesServiceProvider;
use App\Domains\Leave\Providers\LeaveServiceProvider;
use App\Domains\PayrollPreparation\Providers\PayrollPreparationServiceProvider;
use App\Domains\Planning\Providers\PlanningServiceProvider;
use App\Domains\Sites\Providers\SitesServiceProvider;
use App\Domains\SocialRules\Providers\SocialRulesServiceProvider;
use App\Domains\TimeTracking\Providers\TimeTrackingServiceProvider;
use App\Domains\Travel\Providers\TravelServiceProvider;
use Illuminate\Support\ServiceProvider;
use Tests\TestCase;

class DomainProvidersTest extends TestCase
{
    /**
     * @return list<class-string<ServiceProvider>>
     */
    private function domainProviders(): array
    {
        return [
            EmployeesServiceProvider::class,
            ContractsServiceProvider::class,
            SocialRulesServiceProvider::class,
            PlanningServiceProvider::class,
            SitesServiceProvider::class,
            TimeTrackingServiceProvider::class,
            LeaveServiceProvider::class,
            TravelServiceProvider::class,
            PayrollPreparationServiceProvider::class,
            DocumentsServiceProvider::class,
        ];
    }

    public function test_all_domain_providers_exist_and_extend_service_provider(): void
    {
        foreach ($this->domainProviders() as $provider) {
            $this->assertTrue(class_exists($provider), "Missing provider class: {$provider}");
            $this->assertTrue(is_subclass_of($provider, ServiceProvider::class), "Provider does not extend ServiceProvider: {$provider}");
        }
    }

    public function test_all_domain_providers_are_registered_in_the_application(): void
    {
        $loadedProviders = array_keys($this->app->getLoadedProviders());

        foreach ($this->domainProviders() as $provider) {
            $this->assertContains($provider, $loadedProviders, "Provider not registered: {$provider}");
        }
    }

    public function test_domain_providers_are_registered_without_duplicates(): void
    {
        $loadedProviders = array_keys($this->app->getLoadedProviders());
        $loadedDomainProviders = array_values(array_filter(
            $loadedProviders,
            fn (string $provider): bool => str_starts_with($provider, 'App\\Domains\\'),
        ));

        $this->assertCount(10, $loadedDomainProviders);
        $this->assertCount(10, array_unique($loadedDomainProviders));

        foreach ($this->domainProviders() as $provider) {
            $this->assertSame(1, count(array_keys($loadedProviders, $provider, true)), "Provider registered more than once: {$provider}");
        }
    }

    public function test_legacy_employees_tests_provider_is_removed_and_not_registered(): void
    {
        $legacyProvider = 'App\\Domains\\Employees\\Tests\\EmployeesServiceProvider';

        $this->assertFalse(class_exists($legacyProvider), 'Legacy provider class should not exist.');
        $this->assertNotContains($legacyProvider, array_keys($this->app->getLoadedProviders()));
        $this->assertFileDoesNotExist(app_path('Domains/Employees/Tests/EmployeesServiceProvider.php'));
    }
}
