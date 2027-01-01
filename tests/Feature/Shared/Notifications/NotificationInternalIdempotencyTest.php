<?php

namespace Tests\Feature\Shared\Notifications;

use App\Models\User;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use App\Shared\Notifications\Models\EncryptedDatabaseNotification;
use App\Shared\Notifications\Models\NotificationAttempt;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Services\NotificationChannelExecutor;
use App\Shared\Notifications\Services\NotificationDistributionClaimer;
use App\Shared\Notifications\Services\NotificationDistributionExecutionGuard;
use App\Shared\Notifications\Services\NotificationPayloadLoader;
use App\Shared\Notifications\Support\NotificationAttemptResult;
use App\Shared\Notifications\Support\NotificationAttemptStatus;
use App\Shared\Notifications\Support\NotificationDistributionClaim;
use App\Shared\Notifications\Support\NotificationExecutionResult;
use App\Shared\Notifications\Support\NotificationPayloadCipher;
use App\Shared\Notifications\Support\NotificationPreparedDelivery;
use App\Shared\Notifications\Support\NotificationProcessingException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;

class NotificationInternalIdempotencyTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('z', 32)),
            'app.previous_keys' => [],
        ]);
    }

    /**
     * @return array{
     *     recipient: User,
     *     distributionId: string,
     *     claim: NotificationDistributionClaim,
     *     prepared: NotificationPreparedDelivery
     * }
     */
    private function claimedInternalDistribution(
        string $title = 'Titre idempotent',
        string $body = 'Corps idempotent',
    ): array {
        Queue::fake();
        $recipient = $this->createRecipient((string) Str::uuid().'@example.test');
        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
            title: $title,
            body: $body,
        ));
        $distributionId = $result->distributions[0]->distributionId;
        $claim = $this->app->make(NotificationDistributionClaimer::class)->claim($distributionId);
        $this->assertInstanceOf(NotificationDistributionClaim::class, $claim);

        $payload = $this->app->make(NotificationPayloadLoader::class)->load($claim);
        $prepared = $this->app->make(NotificationChannelExecutor::class)->prepare($payload);
        $this->assertTrue(
            $this->app->make(NotificationDistributionExecutionGuard::class)->markExecutionStarted($claim),
        );

        return [
            'recipient' => $recipient,
            'distributionId' => $distributionId,
            'claim' => $claim,
            'prepared' => $prepared,
        ];
    }

    public function test_internal_notification_uses_attempt_id_and_remains_encrypted(): void
    {
        Queue::fake();
        $recipient = $this->createRecipient('internal-id@example.test');
        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal],
            title: 'Titre interne secret',
            body: 'Corps interne secret',
        ));
        $distributionId = $result->distributions[0]->distributionId;
        $job = Queue::pushed(SendNotificationDistribution::class)->first();
        $this->assertInstanceOf(SendNotificationDistribution::class, $job);
        $this->app->call([$job, 'handle']);

        $distribution = NotificationDistribution::query()->findOrFail($distributionId);
        $attempt = NotificationAttempt::query()->where('distribution_id', $distributionId)->firstOrFail();
        $raw = DB::table('notifications')->first();

        $this->assertSame(NotificationDistributionStatus::Succeeded, $distribution->status);
        $this->assertSame(NotificationAttemptStatus::Completed, $attempt->status);
        $this->assertSame(NotificationAttemptResult::Succeeded, $attempt->result);
        $this->assertSame($attempt->id, $attempt->provider_reference);
        $this->assertNotNull($raw);
        $this->assertSame($attempt->id, $raw->id);
        $this->assertStringNotContainsString('Titre interne secret', (string) $raw->data);
        $this->assertStringNotContainsString('Corps interne secret', (string) $raw->data);
        $this->assertStringNotContainsString('internal-id@example.test', (string) $raw->data);

        $envelope = json_decode((string) $raw->data, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(NotificationPayloadCipher::FORMAT, $envelope['format']);
        $this->assertSame(NotificationPayloadCipher::VERSION, $envelope['version']);

        $notification = $recipient->notifications()->firstOrFail();
        $this->assertSame($attempt->id, $notification->id);
        $this->assertSame('Titre interne secret', $notification->data['title']);
        $this->assertSame('Corps interne secret', $notification->data['body']);
    }

    public function test_same_attempt_insertion_is_idempotent_and_does_not_reencrypt(): void
    {
        $state = $this->claimedInternalDistribution();
        $executor = $this->app->make(NotificationChannelExecutor::class);

        $first = $executor->execute($state['claim'], $state['prepared']);
        $rawAfterFirst = DB::table('notifications')->value('data');
        $second = $executor->execute($state['claim'], $state['prepared']);

        $this->assertInstanceOf(NotificationExecutionResult::class, $first);
        $this->assertInstanceOf(NotificationExecutionResult::class, $second);
        $this->assertSame($state['claim']->attemptId, $first->providerReference);
        $this->assertSame($state['claim']->attemptId, $second->providerReference);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame($rawAfterFirst, DB::table('notifications')->value('data'));

        $notification = $state['recipient']->notifications()->firstOrFail();
        $this->assertSame('Titre idempotent', $notification->data['title']);
        $this->assertSame(
            NotificationDistributionStatus::Processing,
            NotificationDistribution::query()->findOrFail($state['distributionId'])->status,
        );
    }

    public function test_divergent_collision_is_rejected_without_overwriting_existing_notification(): void
    {
        $state = $this->claimedInternalDistribution();
        $existing = EncryptedDatabaseNotification::query()->create([
            'id' => $state['claim']->attemptId,
            'type' => 'employees.other_type',
            'notifiable_type' => $state['recipient']->getMorphClass(),
            'notifiable_id' => $state['recipient']->getKey(),
            'data' => [
                'title' => 'Autre titre',
                'body' => 'Autre corps',
                'action_label' => null,
                'action_url' => null,
            ],
            'read_at' => null,
        ]);

        try {
            $this->app->make(NotificationChannelExecutor::class)->execute($state['claim'], $state['prepared']);
            $this->fail('Une collision divergente doit être refusée.');
        } catch (NotificationProcessingException $exception) {
            $this->assertSame('internal_idempotency_conflict', $exception->failureCode);
        }

        $this->assertDatabaseCount('notifications', 1);
        $stored = EncryptedDatabaseNotification::query()->findOrFail($state['claim']->attemptId);
        $this->assertSame('employees.other_type', $stored->type);
        $this->assertSame('Autre titre', $stored->data['title']);
        $this->assertSame($existing->id, $stored->id);
    }

    public function test_collision_on_another_unique_index_is_not_recovered_as_idempotency(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->unique('type');
        });

        try {
            $state = $this->claimedInternalDistribution();
            $foreignId = (string) Str::uuid();
            EncryptedDatabaseNotification::query()->create([
                'id' => $foreignId,
                'type' => 'employees.contract_expiring',
                'notifiable_type' => $state['recipient']->getMorphClass(),
                'notifiable_id' => $state['recipient']->getKey(),
                'data' => [
                    'title' => 'Notification étrangère',
                    'body' => 'Contenu étranger',
                    'action_label' => null,
                    'action_url' => null,
                ],
                'read_at' => null,
            ]);

            try {
                $this->app->make(NotificationChannelExecutor::class)->execute(
                    $state['claim'],
                    $state['prepared'],
                );
                $this->fail('Une collision sur un autre index unique ne doit pas être récupérée.');
            } catch (UniqueConstraintViolationException $exception) {
                $this->assertSame(['type'], $exception->columns);
                $this->assertNull($exception->index);
            }

            $this->assertDatabaseCount('notifications', 1);
            $this->assertSame(
                $foreignId,
                DB::table('notifications')->value('id'),
            );
            $this->assertSame(
                NotificationDistributionStatus::Processing,
                NotificationDistribution::query()->findOrFail($state['distributionId'])->status,
            );
        } finally {
            Schema::table('notifications', function (Blueprint $table): void {
                $table->dropUnique(['type']);
            });
        }
    }

    public function test_invalid_claim_token_prevents_internal_channel_insertion(): void
    {
        $state = $this->claimedInternalDistribution();

        DB::table('notification_distributions')->where('id', $state['distributionId'])->update([
            'claim_token' => (string) Str::uuid(),
        ]);

        try {
            $this->app->make(NotificationChannelExecutor::class)->execute($state['claim'], $state['prepared']);
            $this->fail('Le canal interne ne doit pas insérer avec un token invalidé.');
        } catch (NotificationProcessingException $exception) {
            $this->assertSame(NotificationProcessingException::CODE_EXECUTION_FENCED, $exception->failureCode);
        }

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_email_message_id_is_deterministic_reference_not_anti_duplicate_guarantee(): void
    {
        $recipient = $this->createRecipient('message-id@example.test');
        $request = $this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
            idempotencyKey: 'message-id-key-0001',
        );

        $first = $this->dispatch($request);
        $second = $this->dispatch($request);

        $this->assertSame($first->requestId, $second->requestId);
        $messages = $this->sentMessages();
        $this->assertCount(1, $messages);

        $email = $messages[0]->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $header = $email->getHeaders()->get('Message-ID');
        $this->assertNotNull($header);

        $attempt = NotificationAttempt::query()
            ->where('distribution_id', $first->distributions[0]->distributionId)
            ->firstOrFail();
        $from = (string) config('mail.from.address');
        $domain = str_contains($from, '@') ? substr($from, strrpos($from, '@') + 1) : 'localhost';
        $expected = 'notification-'.$attempt->id.'@'.$domain;

        $this->assertSame($expected, $header->getId());
        $this->assertSame($expected, $attempt->provider_reference);
        $this->assertSame(
            NotificationDistributionStatus::Succeeded,
            NotificationDistribution::query()->findOrFail($attempt->distribution_id)->status,
        );
    }
}
