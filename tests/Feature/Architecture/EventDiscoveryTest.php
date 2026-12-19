<?php

namespace Tests\Feature\Architecture;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\DiscoverEvents;
use Illuminate\Foundation\Support\Providers\EventServiceProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Tests\Fixtures\Architecture\Events\SampleDomainEvent;
use Tests\Fixtures\Architecture\Listeners\SampleDomainEventListener;
use Tests\Fixtures\Architecture\Support\SampleEventRecorder;
use Tests\TestCase;

class EventDiscoveryTest extends TestCase
{
    private function fixtureListenerPath(): string
    {
        return base_path('tests/Fixtures/Architecture/Listeners');
    }

    private function configuredDomainListenersPattern(): string
    {
        return str_replace('\\', '/', app_path('Domains')).'/*/Listeners';
    }

    private function useIsolatedSqliteMemoryConnection(): void
    {
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');

        DB::purge('sqlite');

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    public function test_bootstrap_configures_native_domain_listener_discovery_paths(): void
    {
        $property = new ReflectionProperty(EventServiceProvider::class, 'eventDiscoveryPaths');
        $paths = $property->getValue(null);

        $this->assertIsArray($paths);
        $this->assertContains(app_path('Listeners'), $paths);
        $this->assertContains($this->configuredDomainListenersPattern(), $paths);
        $this->assertSame(count(array_unique($paths)), count($paths));
    }

    public function test_configured_discovery_paths_stay_safe_without_domain_listeners(): void
    {
        $matchedDirectories = glob($this->configuredDomainListenersPattern(), GLOB_ONLYDIR);

        $this->assertIsArray($matchedDirectories);

        $provider = new EventServiceProvider($this->app);
        $discoveredEvents = $provider->discoverEvents();

        $this->assertIsArray($discoveredEvents);
    }

    public function test_native_event_discovery_discovers_fixture_listener(): void
    {
        $discoveredEvents = DiscoverEvents::within([$this->fixtureListenerPath()], base_path());

        $this->assertArrayHasKey(SampleDomainEvent::class, $discoveredEvents);
        $this->assertContains(
            SampleDomainEventListener::class.'@handle',
            $discoveredEvents[SampleDomainEvent::class],
        );
        $this->assertCount(
            1,
            array_unique($discoveredEvents[SampleDomainEvent::class]),
        );
    }

    public function test_discovered_listener_is_registered_once_and_handles_published_event(): void
    {
        $recorder = new SampleEventRecorder;
        $this->app->instance(SampleEventRecorder::class, $recorder);

        $property = new ReflectionProperty(EventServiceProvider::class, 'eventDiscoveryPaths');
        $originalPaths = $property->getValue(null);

        try {
            EventServiceProvider::setEventDiscoveryPaths([$this->fixtureListenerPath()]);

            $provider = new EventServiceProvider($this->app);
            $provider->register();
            $provider->callBootingCallbacks();

            $this->assertCount(1, Event::getListeners(SampleDomainEvent::class));

            SampleDomainEvent::dispatch('published');

            $this->assertSame(['published'], $recorder->handled);
        } finally {
            $property->setValue(null, $originalPaths);
            Event::forget(SampleDomainEvent::class);
        }
    }

    public function test_fixture_event_is_immutable_and_dispatched_after_commit(): void
    {
        $reflection = new ReflectionClass(SampleDomainEvent::class);

        $this->assertTrue($reflection->isFinal());
        $this->assertTrue($reflection->isReadOnly());
        $this->assertTrue($reflection->implementsInterface(ShouldDispatchAfterCommit::class));
    }

    public function test_event_is_processed_after_a_committed_transaction_on_sqlite_memory(): void
    {
        $this->useIsolatedSqliteMemoryConnection();

        $recorder = new SampleEventRecorder;
        $this->app->instance(SampleEventRecorder::class, $recorder);
        Event::listen(SampleDomainEvent::class, SampleDomainEventListener::class);

        DB::connection('sqlite')->transaction(function () use ($recorder): void {
            SampleDomainEvent::dispatch('committed');

            $this->assertSame([], $recorder->handled);
        });

        $this->assertSame(['committed'], $recorder->handled);
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    public function test_event_is_not_processed_when_transaction_rolls_back_on_sqlite_memory(): void
    {
        $this->useIsolatedSqliteMemoryConnection();

        $recorder = new SampleEventRecorder;
        $this->app->instance(SampleEventRecorder::class, $recorder);
        Event::listen(SampleDomainEvent::class, SampleDomainEventListener::class);

        $rolledBack = false;

        try {
            DB::connection('sqlite')->transaction(function (): void {
                SampleDomainEvent::dispatch('rolled-back');

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException $exception) {
            $rolledBack = $exception->getMessage() === 'rollback';
        }

        $this->assertTrue($rolledBack);
        $this->assertSame([], $recorder->handled);
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }
}
