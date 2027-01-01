<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Support\NotificationSchedule;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class NotificationScheduleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'notifications.schedule.enabled' => true,
            'notifications.schedule.maintenance_cron' => '* * * * *',
            'notifications.schedule.status_cron' => '*/15 * * * *',
            'notifications.operations.schedule_lock_store' => null,
            'notifications.operations.schedule_on_one_server' => false,
            'notifications.operations.schedule_overlap_expires_minutes' => 10,
        ]);
    }

    /**
     * @return list<Event>
     */
    private function notificationEvents(Schedule $schedule): array
    {
        return array_values(array_filter(
            $schedule->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'notifications:'),
        ));
    }

    public function test_default_schedule_contains_only_non_duplicating_maintenance_and_status_tasks(): void
    {
        $events = $this->notificationEvents($this->app->make(Schedule::class));
        $commands = array_map(static fn (Event $event): string => (string) $event->command, $events);

        $this->assertCount(2, $events);
        $this->assertSame(1, count(array_filter($commands, static fn (string $c): bool => str_contains($c, 'notifications:maintenance'))));
        $this->assertSame(1, count(array_filter($commands, static fn (string $c): bool => str_contains($c, 'notifications:status'))));

        foreach (['notifications:dispatch-due', 'notifications:expire-retries', 'notifications:reconcile'] as $notScheduled) {
            $this->assertSame(0, count(array_filter($commands, static fn (string $c): bool => str_contains($c, $notScheduled))));
        }

        $maintenance = $events[0]->command !== null && str_contains((string) $events[0]->command, 'notifications:maintenance')
            ? $events[0]
            : $events[1];
        $status = $events[0] === $maintenance ? $events[1] : $events[0];

        $this->assertSame('* * * * *', $maintenance->expression);
        $this->assertSame('*/15 * * * *', $status->expression);
        $this->assertTrue($maintenance->withoutOverlapping);
        $this->assertTrue($status->withoutOverlapping);
        $this->assertSame(10, $maintenance->expiresAt);
        $this->assertSame(10, $status->expiresAt);
        $this->assertFalse($maintenance->onOneServer);
        $this->assertFalse($status->onOneServer);
    }

    public function test_schedule_is_configurable_and_can_be_disabled(): void
    {
        config()->set([
            'notifications.schedule.maintenance_cron' => '*/2 * * * *',
            'notifications.schedule.status_cron' => '0 * * * *',
            'notifications.operations.schedule_overlap_expires_minutes' => 25,
        ]);

        $schedule = new Schedule;
        NotificationSchedule::register($schedule);
        $events = $this->notificationEvents($schedule);

        $this->assertCount(2, $events);
        $this->assertContains('*/2 * * * *', array_map(static fn (Event $e): string => $e->expression, $events));
        $this->assertContains('0 * * * *', array_map(static fn (Event $e): string => $e->expression, $events));
        $this->assertSame([25, 25], array_map(static fn (Event $e): int => $e->expiresAt, $events));

        config()->set('notifications.schedule.enabled', false);
        $disabled = new Schedule;
        NotificationSchedule::register($disabled);
        $this->assertSame([], $this->notificationEvents($disabled));
    }

    public function test_on_one_server_is_enabled_only_with_an_explicit_shared_lock_store(): void
    {
        config()->set([
            'notifications.operations.schedule_lock_store' => 'database',
            'notifications.operations.schedule_on_one_server' => true,
        ]);

        $shared = new Schedule;
        NotificationSchedule::register($shared);
        $sharedEvents = $this->notificationEvents($shared);

        $this->assertCount(2, $sharedEvents);

        foreach ($sharedEvents as $event) {
            $this->assertTrue($event->onOneServer);
            $this->assertSame('database', $event->mutex->store);
        }

        foreach ([
            ['store' => 'array', 'on_one_server' => true],
            ['store' => 'file', 'on_one_server' => true],
            ['store' => 'missing_store', 'on_one_server' => true],
            ['store' => 'database', 'on_one_server' => false],
            ['store' => null, 'on_one_server' => true],
        ] as $case) {
            config()->set([
                'notifications.operations.schedule_lock_store' => $case['store'],
                'notifications.operations.schedule_on_one_server' => $case['on_one_server'],
            ]);

            $schedule = new Schedule;
            NotificationSchedule::register($schedule);

            foreach ($this->notificationEvents($schedule) as $event) {
                $this->assertFalse($event->onOneServer, var_export($case, true));
            }
        }
    }

    public function test_overlap_mutex_blocks_concurrent_local_execution_and_uses_configured_expiration(): void
    {
        config()->set('notifications.operations.schedule_overlap_expires_minutes', 15);

        $schedule = new Schedule;
        NotificationSchedule::register($schedule);
        $event = $this->notificationEvents($schedule)[0];

        $this->assertSame(15, $event->expiresAt);

        try {
            $this->assertTrue($event->mutex->create($event));
            $this->assertTrue($event->mutex->exists($event));
            $this->assertFalse($event->mutex->create($event));
        } finally {
            $event->mutex->forget($event);
        }

        $this->assertFalse($event->mutex->exists($event));
    }

    public function test_invalid_runtime_overlap_expiration_falls_back_to_safe_default(): void
    {
        foreach ([0, -5, 'abc', null] as $invalidExpiration) {
            config()->set('notifications.operations.schedule_overlap_expires_minutes', $invalidExpiration);

            $schedule = new Schedule;
            NotificationSchedule::register($schedule);

            foreach ($this->notificationEvents($schedule) as $event) {
                $this->assertSame(10, $event->expiresAt, var_export($invalidExpiration, true));
            }
        }
    }
}
