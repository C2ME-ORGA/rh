<?php

namespace Tests\Feature\Shared\Audit;

use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AuditIncidentsCommandTest extends TestCase
{
    public function test_command_explicitly_documents_the_absence_of_reliable_incident_history(): void
    {
        Mail::fake();

        $this->artisan('audit:incidents')
            ->expectsOutputToContain('Limitation : aucun historique persistant')
            ->expectsOutputToContain('activity_log')
            ->expectsOutputToContain('états de déduplication')
            ->expectsOutputToContain('Aucun incident technique fiable')
            ->assertSuccessful();

        Mail::assertNothingSent();
    }
}
