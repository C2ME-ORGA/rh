<?php

namespace Tests\Fixtures\Architecture\Support;

final class SampleEventRecorder
{
    /**
     * @var list<string>
     */
    public array $handled = [];

    public function record(string $label): void
    {
        $this->handled[] = $label;
    }
}
