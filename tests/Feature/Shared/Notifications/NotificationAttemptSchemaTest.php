<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Services\NotificationDistributionClaimer;
use App\Shared\Notifications\Support\NotificationAttemptResult;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class NotificationAttemptSchemaTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('t', 32)),
            'app.previous_keys' => [],
        ]);
    }

    public function test_attempt_table_exposes_expected_columns_relations_and_casts(): void
    {
        Queue::fake();
        $recipient = $this->createRecipient();
        $result = $this->dispatch($this->request(userId: $recipient->id));
        $claim = $this->app->make(NotificationDistributionClaimer::class)
            ->claim($result->distributions[0]->distributionId);

        $this->assertNotNull($claim);

        $attempt = NotificationAttempt::query()
            ->with('distribution')
            ->findOrFail($claim->attemptId);
        $distribution = NotificationDistribution::query()
            ->with('attempts')
            ->findOrFail($claim->distributionId);

        $this->assertSame($distribution->id, $attempt->distribution_id);
        $this->assertSame(1, $attempt->attempt_number);
        $this->assertSame(NotificationAttemptStatus::Processing, $attempt->status);
        $this->assertNull($attempt->result);
        $this->assertNotNull($attempt->started_at);
        $this->assertNull($attempt->completed_at);
        $this->assertNull($attempt->result_code);
        $this->assertNull($attempt->result_message);
        $this->assertSame($distribution->id, $attempt->distribution->id);
        $this->assertCount(1, $distribution->attempts);
        $this->assertSame($attempt->id, $distribution->attempts[0]->id);

        $this->assertTrue(Schema::hasColumns('notification_attempts', [
            'id',
            'distribution_id',
            'attempt_number',
            'status',
            'result',
            'claim_token',
            'started_at',
            'execution_started_at',
            'completed_at',
            'failure_category',
            'result_code',
            'result_message',
            'provider_reference',
            'created_at',
            'updated_at',
        ]));
    }

    public function test_unique_constraint_prevents_same_attempt_number_for_one_distribution(): void
    {
        Queue::fake();
        $recipient = $this->createRecipient();
        $result = $this->dispatch($this->request(userId: $recipient->id, channels: [NotificationChannel::Internal]));
        $distributionId = $result->distributions[0]->distributionId;

        $claim = $this->app->make(NotificationDistributionClaimer::class)->claim($distributionId);
        $this->assertNotNull($claim);

        $now = now();

        $this->expectException(QueryException::class);

        DB::table('notification_attempts')->insert([
            'id' => (string) Str::uuid(),
            'distribution_id' => $distributionId,
            'attempt_number' => 1,
            'status' => NotificationAttemptStatus::Processing->value,
            'result' => null,
            'started_at' => $now,
            'completed_at' => null,
            'result_code' => null,
            'result_message' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function test_database_rejects_inconsistent_status_and_result_pairs(): void
    {
        Queue::fake();
        $recipient = $this->createRecipient();
        $result = $this->dispatch($this->request(userId: $recipient->id));
        $distributionId = $result->distributions[0]->distributionId;
        $now = now();

        $invalidPairs = [
            [NotificationAttemptStatus::Processing, NotificationAttemptResult::Succeeded],
            [NotificationAttemptStatus::Processing, NotificationAttemptResult::Failed],
            [NotificationAttemptStatus::Completed, null],
            ['completed', 'processing'],
        ];

        foreach ($invalidPairs as $index => [$status, $res]) {
            $statusValue = $status instanceof NotificationAttemptStatus ? $status->value : $status;
            $resultValue = $res instanceof NotificationAttemptResult ? $res->value : $res;

            try {
                DB::table('notification_attempts')->insert([
                    'id' => (string) Str::uuid(),
                    'distribution_id' => $distributionId,
                    'attempt_number' => $index + 1,
                    'status' => $statusValue,
                    'result' => $resultValue,
                    'started_at' => $now,
                    'completed_at' => null,
                    'result_code' => null,
                    'result_message' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->fail("Le couple {$statusValue}/{$resultValue} doit être refusé par la base.");
            } catch (QueryException) {
                $this->assertDatabaseMissing('notification_attempts', [
                    'distribution_id' => $distributionId,
                    'attempt_number' => $index + 1,
                ]);
            }
        }
    }

    public function test_database_rejects_inconsistent_status_result_update(): void
    {
        Queue::fake();
        $recipient = $this->createRecipient();
        $result = $this->dispatch($this->request(userId: $recipient->id));
        $distributionId = $result->distributions[0]->distributionId;
        $claim = $this->app->make(NotificationDistributionClaimer::class)->claim($distributionId);
        $this->assertNotNull($claim);

        try {
            DB::table('notification_attempts')
                ->where('id', $claim->attemptId)
                ->update([
                    'status' => NotificationAttemptStatus::Completed->value,
                    'result' => null,
                ]);

            $this->fail('Une mise à jour incohérente du statut/résultat doit être refusée par la base.');
        } catch (QueryException) {
            // Attendu.
        }

        $this->assertDatabaseHas('notification_attempts', [
            'id' => $claim->attemptId,
            'status' => NotificationAttemptStatus::Processing->value,
            'result' => null,
        ]);
    }

    public function test_restrictive_foreign_key_prevents_deleting_distribution_with_attempt(): void
    {
        Queue::fake();
        $recipient = $this->createRecipient();
        $result = $this->dispatch($this->request(userId: $recipient->id));
        $distributionId = $result->distributions[0]->distributionId;
        $claim = $this->app->make(NotificationDistributionClaimer::class)->claim($distributionId);
        $this->assertNotNull($claim);

        $this->expectException(QueryException::class);

        DB::table('notification_distributions')->where('id', $distributionId)->delete();
    }

    public function test_attempts_migration_can_be_rolled_back_and_reapplied(): void
    {
        $migration = require database_path('migrations/2026_12_19_000005_create_notification_attempts_table.php');
        $resilienceMigration = require database_path('migrations/2026_12_19_000006_add_resilience_fields_to_notification_processing.php');

        $resilienceMigration->down();
        $migration->down();
        $this->assertFalse(Schema::hasTable('notification_attempts'));

        $migration->up();
        $resilienceMigration->up();
        $this->assertTrue(Schema::hasTable('notification_attempts'));
        $this->assertTrue(Schema::hasColumn('notification_attempts', 'failure_category'));
    }
}
