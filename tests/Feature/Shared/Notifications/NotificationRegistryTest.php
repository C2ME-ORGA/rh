<?php

namespace Tests\Feature\Shared\Notifications;

use App\Models\User;
use App\Shared\Notifications\Data\NotificationRequestData;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Enums\NotificationRequestOutcome;
use App\Shared\Notifications\Exceptions\NotificationIdempotencyConflictException;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use App\Shared\Notifications\Support\NotificationCryptographicException;
use App\Shared\Notifications\Support\NotificationPayloadCipher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;

class NotificationRegistryTest extends NotificationDeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.key' => $this->encodedKey('a'),
            'app.previous_keys' => [],
        ]);
    }

    private function encodedKey(string $byte): string
    {
        return 'base64:'.base64_encode(str_repeat($byte, 32));
    }

    public function test_new_request_persists_encrypted_registry_and_distributions(): void
    {
        Queue::fake();

        $recipient = $this->createRecipient('native.recipient@example.test');
        $request = $this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal, NotificationChannel::Email],
            idempotencyKey: 'idem-secret-key-0001',
            title: 'Titre RH confidentiel',
            body: 'Corps confidentiel RH',
            actionLabel: 'Ouvrir le dossier',
            actionUrl: 'https://rh.test/dossier',
        );

        $result = $this->dispatch($request);

        $this->assertSame(NotificationRequestOutcome::Accepted, $result->outcome);
        $this->assertDatabaseCount('notification_requests', 1);
        $this->assertDatabaseCount('notification_distributions', 2);

        $row = DB::table('notification_requests')->first();
        $this->assertNotNull($row);
        $this->assertSame($row->id, $result->requestId);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $row->idempotency_key_hash);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $row->fingerprint);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $row->key_id);
        $this->assertSame('employees', $row->producer);
        $this->assertSame('employees.contract_expiring', $row->notification_type);

        $serializedRow = json_encode((array) $row, JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('idem-secret-key-0001', $serializedRow);
        $this->assertStringNotContainsString('Titre RH confidentiel', $serializedRow);
        $this->assertStringNotContainsString('Corps confidentiel RH', $serializedRow);
        $this->assertStringNotContainsString('native.recipient@example.test', $serializedRow);
        $this->assertStringNotContainsString('Ouvrir le dossier', $serializedRow);
        $this->assertStringNotContainsString('/dossier', $serializedRow);

        $cipher = $this->app->make(NotificationPayloadCipher::class);

        $this->assertSame([
            'type' => 'user',
            'id' => $recipient->id,
            'email' => 'native.recipient@example.test',
        ], $cipher->decrypt($row->recipient_payload));

        $this->assertSame([
            'title' => 'Titre RH confidentiel',
            'body' => 'Corps confidentiel RH',
            'action_label' => 'Ouvrir le dossier',
            'action_url' => 'https://rh.test/dossier',
        ], $cipher->decrypt($row->content_payload));

        $distributions = DB::table('notification_distributions')
            ->orderBy('position')
            ->get();

        $this->assertSame(['internal', 'email'], $distributions->pluck('channel')->all());
        $this->assertSame(['planned', 'planned'], $distributions->pluck('status')->all());
        $this->assertSame([0, 0], $distributions->pluck('attempt_count')->map(static fn ($value): int => (int) $value)->all());
        $this->assertSame(
            $distributions->pluck('id')->all(),
            array_map(
                static fn ($distribution): string => $distribution->distributionId,
                $result->distributions,
            ),
        );

        foreach ($result->distributions as $distribution) {
            $this->assertSame(NotificationDistributionStatus::Planned, $distribution->status);
            $this->assertSame(0, $distribution->attempts);
            $this->assertNull($distribution->lastAttemptAt);
            $this->assertNull($distribution->processedAt);
        }

        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);
    }

    public function test_identical_request_returns_existing_without_new_distribution_or_dispatch(): void
    {
        Queue::fake();

        $recipient = $this->createRecipient('same@example.test');
        $first = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Internal, NotificationChannel::Email],
            idempotencyKey: 'identical-key-0001',
            title: 'Titre identique',
            body: 'Corps identique',
        ));

        $second = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email, NotificationChannel::Internal],
            idempotencyKey: 'identical-key-0001',
            title: 'Titre identique',
            body: 'Corps identique',
        ));

        $this->assertSame(NotificationRequestOutcome::Existing, $second->outcome);
        $this->assertSame($first->requestId, $second->requestId);
        $this->assertSame(
            array_map(static fn ($distribution): string => $distribution->distributionId, $first->distributions),
            array_map(static fn ($distribution): string => $distribution->distributionId, $second->distributions),
        );
        $this->assertSame(
            NotificationDistributionStatus::Planned,
            $second->distributions[0]->status,
        );

        $this->assertDatabaseCount('notification_requests', 1);
        $this->assertDatabaseCount('notification_distributions', 2);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);
    }

    public function test_same_key_with_any_different_canonical_dimension_is_a_conflict(): void
    {
        Queue::fake();

        $recipient = $this->createRecipient('conflict@example.test');
        $otherRecipient = $this->createRecipient('other-conflict@example.test');

        $variants = [
            'title' => fn (int $userId, string $key): NotificationRequestData => $this->request(
                userId: $userId,
                idempotencyKey: $key,
                title: 'Autre titre',
            ),
            'body' => fn (int $userId, string $key): NotificationRequestData => $this->request(
                userId: $userId,
                idempotencyKey: $key,
                body: 'Autre corps',
            ),
            'type' => fn (int $userId, string $key): NotificationRequestData => $this->request(
                userId: $userId,
                idempotencyKey: $key,
                notificationType: 'employees.contract_signed',
            ),
            'recipient' => fn (int $userId, string $key): NotificationRequestData => $this->request(
                userId: $otherRecipient->id,
                idempotencyKey: $key,
            ),
            'channels' => fn (int $userId, string $key): NotificationRequestData => $this->request(
                userId: $userId,
                channels: [NotificationChannel::Internal, NotificationChannel::Email],
                idempotencyKey: $key,
            ),
        ];

        foreach ($variants as $name => $variantFactory) {
            $key = 'conflict-key-'.$name;

            $first = $this->dispatch($this->request(
                userId: $recipient->id,
                idempotencyKey: $key,
                title: 'Titre initial '.$name,
                body: 'Corps initial '.$name,
            ));

            $this->assertSame(NotificationRequestOutcome::Accepted, $first->outcome);

            $before = (array) DB::table('notification_requests')
                ->where('id', $first->requestId)
                ->first();

            try {
                $this->dispatch($variantFactory($recipient->id, $key));
                $this->fail("La variante {$name} doit produire un conflit d’idempotence.");
            } catch (NotificationIdempotencyConflictException $exception) {
                $this->assertStringNotContainsString($key, $exception->getMessage());
                $this->assertStringNotContainsString('Titre', $exception->getMessage());
                $this->assertStringNotContainsString('Corps', $exception->getMessage());
                $this->assertStringNotContainsString('conflict@example.test', $exception->getMessage());
            }

            $after = (array) DB::table('notification_requests')
                ->where('id', $before['id'])
                ->first();

            $this->assertSame($before, $after);
        }

        $this->assertDatabaseCount('notification_requests', 5);
        $this->assertDatabaseCount('notification_distributions', 5);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 5);
    }

    public function test_same_key_can_be_used_by_different_producers(): void
    {
        Queue::fake();

        $recipient = $this->createRecipient();
        $key = 'shared-producer-key-0001';

        $employees = $this->dispatch($this->request(
            userId: $recipient->id,
            producer: 'employees',
            idempotencyKey: $key,
        ));
        $contracts = $this->dispatch($this->request(
            userId: $recipient->id,
            producer: 'contracts',
            idempotencyKey: $key,
        ));

        $this->assertSame(NotificationRequestOutcome::Accepted, $employees->outcome);
        $this->assertSame(NotificationRequestOutcome::Accepted, $contracts->outcome);
        $this->assertNotSame($employees->requestId, $contracts->requestId);
        $this->assertDatabaseCount('notification_requests', 2);
        $this->assertDatabaseCount('notification_distributions', 2);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 2);
    }

    public function test_existing_request_remains_verifiable_with_previous_key_then_fails_closed(): void
    {
        Queue::fake();

        $firstKey = $this->encodedKey('b');
        $secondKey = $this->encodedKey('c');
        config()->set([
            'app.key' => $firstKey,
            'app.previous_keys' => [],
        ]);

        $recipient = $this->createRecipient();
        $request = $this->request(
            userId: $recipient->id,
            idempotencyKey: 'rotation-key-0001',
        );
        $first = $this->dispatch($request);

        config()->set([
            'app.key' => $secondKey,
            'app.previous_keys' => [$firstKey],
        ]);

        $existing = $this->dispatch($this->request(
            userId: $recipient->id,
            idempotencyKey: 'rotation-key-0001',
        ));

        $this->assertSame(NotificationRequestOutcome::Existing, $existing->outcome);
        $this->assertSame($first->requestId, $existing->requestId);
        $this->assertDatabaseCount('notification_requests', 1);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);

        config()->set([
            'app.key' => $secondKey,
            'app.previous_keys' => [],
        ]);

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                idempotencyKey: 'rotation-key-0001',
            ));
            $this->fail('L’absence de la clé historique doit échouer en mode fermé.');
        } catch (RuntimeException $exception) {
            $this->assertNotInstanceOf(NotificationIdempotencyConflictException::class, $exception);
            $this->assertSame(
                'La vérification d’idempotence de la notification est indisponible.',
                $exception->getMessage(),
            );
        }

        $this->assertDatabaseCount('notification_requests', 1);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_missing_application_key_fails_closed_without_persisting_or_exposing_key(): void
    {
        Queue::fake();
        config()->set([
            'app.key' => null,
            'app.previous_keys' => [],
        ]);

        $recipient = $this->createRecipient();

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                idempotencyKey: 'missing-key-0001',
            ));
            $this->fail('Une clé applicative absente doit empêcher toute persistance.');
        } catch (RuntimeException $exception) {
            $this->assertNotInstanceOf(NotificationIdempotencyConflictException::class, $exception);
            $this->assertSame(
                'Le chiffrement des notifications est indisponible.',
                $exception->getMessage(),
            );
        }

        $this->assertDatabaseCount('notification_requests', 0);
        $this->assertDatabaseCount('notification_distributions', 0);
        Queue::assertNothingPushed();
    }

    public function test_conflict_inside_business_transaction_preserves_outer_transaction_and_registry(): void
    {
        Queue::fake();

        $recipient = $this->createRecipient();
        $key = 'transaction-conflict-key';
        $this->dispatch($this->request(userId: $recipient->id, idempotencyKey: $key));

        DB::beginTransaction();

        $businessUser = User::factory()->create([
            'email' => 'business-transaction@example.test',
        ]);

        try {
            try {
                $this->dispatch($this->request(
                    userId: $recipient->id,
                    idempotencyKey: $key,
                    title: 'Contenu divergent',
                ));
                $this->fail('La demande divergente doit échouer en conflit.');
            } catch (NotificationIdempotencyConflictException) {
                $this->assertGreaterThan(0, DB::transactionLevel());
            }

            DB::commit();
        } catch (\Throwable $exception) {
            DB::rollBack();
            throw $exception;
        }

        $this->assertDatabaseHas('users', ['id' => $businessUser->id]);
        $this->assertDatabaseCount('notification_requests', 1);
        $this->assertDatabaseCount('notification_distributions', 1);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
    }

    public function test_unique_constraint_is_enforced_by_the_database(): void
    {
        Queue::fake();

        $recipient = $this->createRecipient();
        $this->dispatch($this->request(
            userId: $recipient->id,
            idempotencyKey: 'unique-constraint-key',
        ));

        $row = (array) DB::table('notification_requests')->first();
        $row['id'] = (string) Str::uuid();

        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('notification_requests')->insert($row);
    }

    public function test_existing_request_is_not_rescheduled_inside_business_transaction(): void
    {
        Queue::fake();

        $recipient = $this->createRecipient();
        $key = 'existing-transaction-key';
        $request = $this->request(userId: $recipient->id, idempotencyKey: $key);

        $this->dispatch($request);
        DB::beginTransaction();
        $existing = $this->dispatch($request);
        DB::commit();

        $this->assertSame(NotificationRequestOutcome::Existing, $existing->outcome);
        Queue::assertPushedTimes(SendNotificationDistribution::class, 1);
        $this->assertDatabaseCount('notification_requests', 1);
    }

    public function test_payload_encryption_is_randomized_and_decrypts_to_same_array(): void
    {
        $cipher = $this->app->make(NotificationPayloadCipher::class);
        $payload = [
            'title' => 'Titre sensible',
            'body' => 'Corps sensible',
            'action_label' => null,
            'action_url' => null,
        ];

        $first = $cipher->encrypt($payload);
        $second = $cipher->encrypt($payload);

        $this->assertNotSame($first, $second);
        $this->assertStringNotContainsString('Titre sensible', $first);
        $this->assertStringNotContainsString('Corps sensible', $first);
        $this->assertSame($payload, $cipher->decrypt($first));
        $this->assertSame($payload, $cipher->decrypt($second));
    }

    public function test_corrupted_registry_payload_cannot_be_read_as_success(): void
    {
        Queue::fake();

        $recipient = $this->createRecipient();
        $this->dispatch($this->request(
            userId: $recipient->id,
            idempotencyKey: 'corrupted-registry-key',
        ));

        $row = DB::table('notification_requests')->first();
        $this->assertNotNull($row);

        $cipher = $this->app->make(NotificationPayloadCipher::class);

        $this->assertSame([
            'title' => 'Titre de la notification',
            'body' => 'Corps de la notification',
            'action_label' => null,
            'action_url' => null,
        ], $cipher->decrypt((string) $row->content_payload));

        DB::table('notification_requests')->where('id', $row->id)->update([
            'content_payload' => '{"format":"c2me-notification-payload","version":1,"ciphertext":"corrupted"}',
        ]);

        try {
            $cipher->decrypt((string) DB::table('notification_requests')->where('id', $row->id)->value('content_payload'));
            $this->fail('Un payload corrompu doit échouer.');
        } catch (NotificationCryptographicException $exception) {
            $this->assertStringNotContainsString('corrupted', $exception->getMessage());
            $this->assertStringNotContainsString('Titre', $exception->getMessage());
        }
    }
}
