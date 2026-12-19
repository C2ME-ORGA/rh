<?php

namespace Tests\Fixtures\Architecture\Listeners;

use Tests\Fixtures\Architecture\Events\SampleDomainEvent;
use Tests\Fixtures\Architecture\Support\SampleEventRecorder;

final class SampleDomainEventListener
{
    public function __construct(
        private readonly SampleEventRecorder $recorder,
    ) {}

    public function handle(SampleDomainEvent $event): void
    {
        $this->recorder->record($event->label);
    }
}
