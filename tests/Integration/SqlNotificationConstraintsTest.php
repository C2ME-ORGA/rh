<?php

namespace Tests\Integration;

use App\Shared\Notifications\Models\EncryptedDatabaseNotification;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Models\NotificationReconciliation;
use App\Shared\Notifications\Models\NotificationRequest;
use App\Shared\Notifications\Support\NotificationPayloadCipher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SqlNotificationConstraintsTest extends SqlNotificationTestCase
{
    public function test_foreign_keys_prevent_orphans_and_restrict_deletes(): void
    {
        $requestId = $this->insertRequest();
        $distributionId = $this->insertDistribution($requestId);
        $attemptId = $this->insertAttempt($distributionId);
        $reconciliationId = $this->insertReconciliation($distributionId, $attemptId);

        $request = NotificationRequest::query()
            ->with('distributions.attempts')
            ->findOrFail($requestId);
        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $attempt = NotificationAttempt::query()->findOrFail($attemptId);
        $reconciliation = NotificationReconciliation::query()
            ->with(['distribution', 'attempt'])
            ->findOrFail($reconciliationId);

        $this->assertSame($requestId, $request->id);
        $this->assertCount(1, $request->distributions);
        $this->assertSame($distributionId, $request->distributions[0]->id);
        $this->assertSame($requestId, $distribution->request->id);
        $this->assertCount(1, $request->distributions[0]->attempts);
        $this->assertSame($attemptId, $request->distributions[0]->attempts[0]->id);
        $this->assertSame($distributionId, $attempt->distribution->id);
        $this->assertSame($distributionId, $reconciliation->distribution->id);
        $this->assertSame($attemptId, $reconciliation->attempt->id);
        $this->assertSame($reconciliationId, $reconciliation->id);

        $this->assertQueryRejected(
            fn () => $this->insertDistribution((string) Str::uuid()),
            'Une distribution orpheline doit être refusée par la clé étrangère.',
        );
        $this->assertQueryRejected(
            fn () => $this->insertAttempt((string) Str::uuid()),
            'Une tentative orpheline doit être refusée par la clé étrangère.',
        );
        $this->assertQueryRejected(
            fn () => $this->insertReconciliation((string) Str::uuid(), $attemptId),
            'Une réconciliation avec distribution inexistante doit être refusée.',
        );
        $this->assertQueryRejected(
            fn () => $this->insertReconciliation($distributionId, (string) Str::uuid()),
            'Une réconciliation avec tentative inexistante doit être refusée.',
        );

        $this->assertQueryRejected(
            fn () => DB::table('notification_requests')->where('id', $requestId)->delete(),
            'La suppression d’une demande liée à des distributions doit être refusée.',
        );
        $this->assertQueryRejected(
            fn () => DB::table('notification_distributions')->where('id', $distributionId)->delete(),
            'La suppression d’une distribution liée à une tentative doit être refusée.',
        );
        $this->assertQueryRejected(
            fn () => DB::table('notification_attempts')->where('id', $attemptId)->delete(),
            'La suppression d’une tentative liée à une réconciliation doit être refusée.',
        );

        $this->assertSame(1, DB::table('notification_requests')->where('id', $requestId)->count());
        $this->assertSame(1, DB::table('notification_distributions')->where('id', $distributionId)->count());
        $this->assertSame(1, DB::table('notification_attempts')->where('id', $attemptId)->count());
        $this->assertSame(1, DB::table('notification_reconciliations')->where('id', $reconciliationId)->count());
    }

    public function test_unique_constraints_reject_duplicates_and_allow_expected_combinations(): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $sharedHash = hash('sha256', 'shared-idempotency-key');

        $requestId = $this->insertRequest([
            'producer' => 'employees',
            'idempotency_key_hash' => $sharedHash,
        ]);

        $this->assertQueryRejected(
            fn () => $this->insertRequest([
                'producer' => 'employees',
                'idempotency_key_hash' => $sharedHash,
            ]),
            'Le doublon producteur + hash d’idempotence doit être refusé.',
        );

        $otherProducerRequestId = $this->insertRequest([
            'producer' => 'contracts',
            'idempotency_key_hash' => $sharedHash,
        ]);
        $this->assertNotSame($requestId, $otherProducerRequestId);

        $internalDistributionId = $this->insertDistribution($requestId, [
            'channel' => 'internal',
            'position' => 0,
        ]);

        $this->assertQueryRejected(
            fn () => $this->insertDistribution($requestId, [
                'channel' => 'internal',
                'position' => 1,
            ]),
            'Le doublon demande + canal doit être refusé.',
        );

        $emailDistributionId = $this->insertDistribution($requestId, [
            'channel' => 'email',
            'position' => 1,
        ]);
        $this->assertNotSame($internalDistributionId, $emailDistributionId);

        $attemptId = $this->insertAttempt($internalDistributionId, ['attempt_number' => 1]);

        $this->assertQueryRejected(
            fn () => $this->insertAttempt($internalDistributionId, ['attempt_number' => 1]),
            'Le doublon distribution + numéro de tentative doit être refusé.',
        );

        $secondAttemptId = $this->insertAttempt($internalDistributionId, ['attempt_number' => 2]);
        $reconciliationId = $this->insertReconciliation($internalDistributionId, $attemptId);

        $this->assertQueryRejected(
            fn () => $this->insertReconciliation($internalDistributionId, $attemptId),
            'Le doublon de réconciliation par tentative doit être refusé.',
        );

        $secondReconciliationId = $this->insertReconciliation($internalDistributionId, $secondAttemptId);
        $this->assertNotSame($reconciliationId, $secondReconciliationId);

        $token = (string) Str::uuid();
        DB::table('notification_distributions')->where('id', $internalDistributionId)->update(['claim_token' => $token]);
        $this->assertQueryRejected(
            fn () => DB::table('notification_distributions')->where('id', $emailDistributionId)->update(['claim_token' => $token]),
            'Le doublon de claim token de distribution doit être refusé.',
        );

        DB::table('notification_attempts')->where('id', $attemptId)->update(['claim_token' => $token]);
        $this->assertQueryRejected(
            fn () => DB::table('notification_attempts')->where('id', $secondAttemptId)->update(['claim_token' => $token]),
            'Le doublon de claim token de tentative doit être refusé.',
        );

        $notificationId = $this->insertNotification();
        $this->assertQueryRejected(
            fn () => $this->insertNotification(['id' => $notificationId]),
            'Le doublon de clé primaire de notification doit être refusé.',
        );
        $this->assertSame(1, DB::table('notifications')->where('id', $notificationId)->count());
        $this->assertSame(2, DB::table('notification_requests')->where('idempotency_key_hash', $sharedHash)->count());
    }

    public function test_attempt_check_constraint_accepts_valid_states_and_rejects_invalid_states(): void
    {
        $requestId = $this->insertRequest();
        $distributionId = $this->insertDistribution($requestId);
        $now = now()->format('Y-m-d H:i:s');

        $validStates = [
            [1, 'processing', null, null],
            [2, 'completed', 'succeeded', null],
            [3, 'completed', 'failed', 'temporary'],
            [4, 'completed', 'failed', 'definitive'],
            [5, 'completed', 'failed', 'internal'],
            [6, 'completed', 'uncertain', 'uncertain'],
        ];

        foreach ($validStates as [$attemptNumber, $status, $result, $failureCategory]) {
            $this->insertAttempt($distributionId, [
                'attempt_number' => $attemptNumber,
                'status' => $status,
                'result' => $result,
                'failure_category' => $failureCategory,
                'completed_at' => $status === 'completed' ? $now : null,
            ]);
        }

        $this->assertSame(6, DB::table('notification_attempts')->where('distribution_id', $distributionId)->count());

        $invalidStates = [
            ['processing', 'succeeded', null],
            ['processing', null, 'temporary'],
            ['completed', null, null],
            ['completed', 'succeeded', 'temporary'],
            ['completed', 'failed', null],
            ['completed', 'failed', 'uncertain'],
            ['completed', 'uncertain', 'temporary'],
            ['completed', 'failed', 'bogus'],
            ['completed', 'bogus', null],
        ];

        foreach ($invalidStates as $index => [$status, $result, $failureCategory]) {
            $attemptNumber = 100 + $index;

            $this->assertQueryRejected(
                fn () => $this->insertAttempt($distributionId, [
                    'attempt_number' => $attemptNumber,
                    'status' => $status,
                    'result' => $result,
                    'failure_category' => $failureCategory,
                    'completed_at' => $status === 'completed' ? $now : null,
                ]),
                "Le couple {$status}/{$result}/{$failureCategory} doit être refusé par la contrainte CHECK.",
            );

            $this->assertFalse(
                DB::table('notification_attempts')
                    ->where('distribution_id', $distributionId)
                    ->where('attempt_number', $attemptNumber)
                    ->exists(),
            );
        }

        $processingAttemptId = DB::table('notification_attempts')
            ->where('distribution_id', $distributionId)
            ->where('attempt_number', 1)
            ->value('id');

        $this->assertQueryRejected(
            fn () => DB::table('notification_attempts')->where('id', $processingAttemptId)->update([
                'status' => 'completed',
                'result' => null,
            ]),
            'Une mise à jour incohérente doit être refusée par la contrainte CHECK.',
        );

        DB::table('notification_attempts')->where('id', $processingAttemptId)->update([
            'status' => 'completed',
            'result' => 'succeeded',
            'failure_category' => null,
            'completed_at' => $now,
        ]);

        $this->assertSame('completed', DB::table('notification_attempts')->where('id', $processingAttemptId)->value('status'));
        $this->assertSame('succeeded', DB::table('notification_attempts')->where('id', $processingAttemptId)->value('result'));

        $this->assertQueryRejected(
            fn () => DB::table('notification_attempts')->where('id', $processingAttemptId)->update([
                'status' => 'completed',
                'result' => 'failed',
                'failure_category' => null,
            ]),
            'Une mise à jour vers failed sans catégorie doit être refusée.',
        );

        $this->assertSame('succeeded', DB::table('notification_attempts')->where('id', $processingAttemptId)->value('result'));
    }

    public function test_notifications_table_stores_encrypted_payload_and_enforces_primary_key(): void
    {
        $payload = [
            'title' => 'Titre confidentiel SQL',
            'body' => 'Corps confidentiel SQL',
            'action_label' => 'Ouvrir',
            'action_url' => '/admin/employees',
        ];
        $cipher = app(NotificationPayloadCipher::class);
        $envelope = $cipher->encrypt($payload);

        $this->assertStringNotContainsString('Titre confidentiel SQL', $envelope);

        $notificationId = $this->insertNotification(['data' => $envelope]);
        $notification = EncryptedDatabaseNotification::query()->findOrFail($notificationId);

        $this->assertSame($payload, $notification->data);
        $this->assertSame(
            $envelope,
            DB::table('notifications')->where('id', $notificationId)->value('data'),
        );
    }
}
