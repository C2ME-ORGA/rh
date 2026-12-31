<?php

namespace Tests\Integration;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

abstract class SqlNotificationTestCase extends SqlIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->freshDatabase();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function insertRequest(array $overrides = []): string
    {
        $now = now()->format('Y-m-d H:i:s');
        $id = (string) Str::uuid();

        $values = array_merge([
            'id' => $id,
            'producer' => 'employees',
            'idempotency_key_hash' => hash('sha256', 'request-'.$id),
            'fingerprint' => hash('sha256', 'fingerprint-'.$id),
            'key_id' => hash('sha256', 'key-'.$id),
            'notification_type' => 'employees.contract_expiring',
            'recipient_payload' => 'encrypted-recipient-payload',
            'content_payload' => 'encrypted-content-payload',
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides);

        DB::table('notification_requests')->insert($values);

        return (string) $values['id'];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function insertDistribution(string $requestId, array $overrides = []): string
    {
        $now = now()->format('Y-m-d H:i:s');
        $id = (string) Str::uuid();

        $values = array_merge([
            'id' => $id,
            'notification_request_id' => $requestId,
            'channel' => 'internal',
            'position' => 0,
            'status' => 'planned',
            'attempt_count' => 0,
            'last_attempt_at' => null,
            'processed_at' => null,
            'next_attempt_at' => null,
            'claim_token' => null,
            'last_dispatched_at' => null,
            'dispatch_count' => 0,
            'dispatch_reserved_until' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides);

        DB::table('notification_distributions')->insert($values);

        return (string) $values['id'];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function insertAttempt(string $distributionId, array $overrides = []): string
    {
        $now = now()->format('Y-m-d H:i:s');
        $id = (string) Str::uuid();

        $values = array_merge([
            'id' => $id,
            'distribution_id' => $distributionId,
            'attempt_number' => 1,
            'status' => 'processing',
            'result' => null,
            'claim_token' => null,
            'started_at' => $now,
            'execution_started_at' => null,
            'completed_at' => null,
            'failure_category' => null,
            'result_code' => null,
            'result_message' => null,
            'provider_reference' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides);

        DB::table('notification_attempts')->insert($values);

        return (string) $values['id'];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function insertReconciliation(string $distributionId, string $attemptId, array $overrides = []): string
    {
        $now = now()->format('Y-m-d H:i:s');
        $id = (string) Str::uuid();

        $values = array_merge([
            'id' => $id,
            'distribution_id' => $distributionId,
            'attempt_id' => $attemptId,
            'detected_at' => $now,
            'detected_reason' => 'worker_interrupted_after_execution',
            'before_status' => 'processing',
            'after_status' => 'uncertain',
            'decision' => 'unresolved',
            'justification' => null,
            'evidence_reference' => null,
            'actor_type' => null,
            'actor_id' => null,
            'worker_quiescence_confirmed_at' => null,
            'worker_quiescence_reference' => null,
            'resolved_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides);

        DB::table('notification_reconciliations')->insert($values);

        return (string) $values['id'];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function insertNotification(array $overrides = []): string
    {
        $now = now()->format('Y-m-d H:i:s');
        $id = (string) Str::uuid();

        $values = array_merge([
            'id' => $id,
            'type' => 'employees.contract_expiring',
            'notifiable_type' => 'App.Models.User',
            'notifiable_id' => '1',
            'data' => '{}',
            'read_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides);

        DB::table('notifications')->insert($values);

        return (string) $values['id'];
    }

    protected function assertQueryRejected(callable $callback, string $message): void
    {
        try {
            $callback();
            $this->fail($message);
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
