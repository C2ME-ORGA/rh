<?php

namespace App\Shared\Notifications\Services;

use App\Shared\Notifications\Data\NotificationDistributionData;
use App\Shared\Notifications\Data\NotificationRequestData;
use App\Shared\Notifications\Data\NotificationRequestResultData;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Enums\NotificationRequestOutcome;
use App\Shared\Notifications\Exceptions\NotificationIdempotencyConflictException;
use App\Shared\Notifications\Models\NotificationDistribution;
use App\Shared\Notifications\Models\NotificationRequest;
use App\Shared\Notifications\Support\NotificationCryptographicException;
use App\Shared\Notifications\Support\NotificationKey;
use App\Shared\Notifications\Support\NotificationKeyRing;
use App\Shared\Notifications\Support\NotificationPayloadCipher;
use App\Shared\Notifications\Support\NotificationRequestFingerprint;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Registre technique persistant des demandes et de leurs distributions.
 *
 * Le registre reste interne au service Notifications : les domaines
 * producteurs ne manipulent que les contrats publics.
 */
final class NotificationRegistry
{
    public function __construct(
        private readonly NotificationKeyRing $keyRing,
        private readonly NotificationRequestFingerprint $fingerprint,
        private readonly NotificationPayloadCipher $cipher,
    ) {}

    public function register(
        NotificationRequestData $request,
        ?string $normalizedRecipientEmail,
    ): NotificationRequestResultData {
        $keys = $this->keyRing->all();
        $currentKey = $keys[0];
        $canonicalJson = $this->fingerprint->canonicalJson($request, $normalizedRecipientEmail);
        $candidateHashes = $this->candidateIdempotencyKeyHashes($request, $keys);

        $existing = $this->findExistingByCandidateHashes(
            $request->producer->code,
            $candidateHashes,
            false,
        );

        if ($existing instanceof NotificationRequest) {
            return $this->resolveExisting($existing, $canonicalJson, $keys);
        }

        if ($this->producerHasUnverifiableRequests($request->producer->code, $keys)) {
            throw NotificationCryptographicException::fingerprintVerificationFailed();
        }

        $recipientPayload = $this->recipientPayload($request, $normalizedRecipientEmail);
        $contentPayload = $this->contentPayload($request);
        $encryptedRecipientPayload = $this->cipher->encrypt($recipientPayload);
        $encryptedContentPayload = $this->cipher->encrypt($contentPayload);
        $fingerprint = $currentKey->fingerprintHash($canonicalJson);

        try {
            $created = DB::transaction(function () use (
                $request,
                $currentKey,
                $fingerprint,
                $encryptedRecipientPayload,
                $encryptedContentPayload,
            ): NotificationRequest {
                $record = NotificationRequest::query()->create([
                    'id' => (string) Str::uuid(),
                    'producer' => $request->producer->code,
                    'idempotency_key_hash' => $currentKey->idempotencyKeyHash($request->idempotencyKey),
                    'fingerprint' => $fingerprint,
                    'key_id' => $currentKey->id,
                    'notification_type' => $request->notificationType,
                    'recipient_payload' => $encryptedRecipientPayload,
                    'content_payload' => $encryptedContentPayload,
                ]);

                foreach ($request->channels as $position => $channel) {
                    NotificationDistribution::query()->create([
                        'id' => (string) Str::uuid(),
                        'notification_request_id' => $record->id,
                        'channel' => $channel,
                        'position' => $position,
                        'status' => NotificationDistributionStatus::Planned,
                        'attempt_count' => 0,
                    ]);
                }

                return $record;
            });
        } catch (UniqueConstraintViolationException) {
            $existing = $this->findConcurrentExisting($request->producer->code, $candidateHashes);

            if (! $existing instanceof NotificationRequest) {
                throw new RuntimeException('Le registre de notifications est indisponible.');
            }

            return $this->resolveExisting($existing, $canonicalJson, $keys);
        } catch (Throwable) {
            throw new RuntimeException('Le registre de notifications est indisponible.');
        }

        try {
            $created->load('distributions');
        } catch (Throwable) {
            throw new RuntimeException('Le registre de notifications est indisponible.');
        }

        return $this->toResult($created, NotificationRequestOutcome::Accepted);
    }

    /**
     * @param  list<NotificationKey>  $keys
     * @return list<string>
     */
    private function candidateIdempotencyKeyHashes(NotificationRequestData $request, array $keys): array
    {
        $hashes = [];

        foreach ($keys as $key) {
            $hashes[$key->idempotencyKeyHash($request->idempotencyKey)] = true;
        }

        return array_keys($hashes);
    }

    /**
     * Si une demande du producteur a été créée avec une clé absente du
     * trousseau, aucune collision historique ne peut être exclue avec
     * certitude : le service échoue alors en mode fermé.
     *
     * @param  list<NotificationKey>  $keys
     */
    private function producerHasUnverifiableRequests(string $producer, array $keys): bool
    {
        $keyIds = array_map(
            static fn (NotificationKey $key): string => $key->id,
            $keys,
        );

        try {
            return NotificationRequest::query()
                ->where('producer', $producer)
                ->whereNotIn('key_id', $keyIds)
                ->exists();
        } catch (Throwable) {
            throw new RuntimeException('Le registre de notifications est indisponible.');
        }
    }

    /**
     * @param  list<string>  $hashes
     */
    private function findExistingByCandidateHashes(
        string $producer,
        array $hashes,
        bool $lockForUpdate,
    ): ?NotificationRequest {
        if ($hashes === []) {
            return null;
        }

        try {
            $query = NotificationRequest::query()
                ->where('producer', $producer)
                ->whereIn('idempotency_key_hash', $hashes);

            if ($lockForUpdate) {
                $query->lockForUpdate();
            }

            $record = $query->first();

            return $record instanceof NotificationRequest ? $record : null;
        } catch (Throwable) {
            throw new RuntimeException('Le registre de notifications est indisponible.');
        }
    }

    /**
     * @param  list<string>  $hashes
     */
    private function findConcurrentExisting(string $producer, array $hashes): ?NotificationRequest
    {
        try {
            return DB::transaction(
                fn (): ?NotificationRequest => $this->findExistingByCandidateHashes(
                    $producer,
                    $hashes,
                    true,
                ),
            );
        } catch (Throwable) {
            throw new RuntimeException('Le registre de notifications est indisponible.');
        }
    }

    /**
     * @param  list<NotificationKey>  $keys
     */
    private function resolveExisting(
        NotificationRequest $existing,
        string $canonicalJson,
        array $keys,
    ): NotificationRequestResultData {
        $matchingKey = null;

        foreach ($keys as $key) {
            if (hash_equals($key->id, $existing->key_id)) {
                $matchingKey = $key;

                break;
            }
        }

        if (! $matchingKey instanceof NotificationKey) {
            throw NotificationCryptographicException::fingerprintVerificationFailed();
        }

        $expectedFingerprint = $matchingKey->fingerprintHash($canonicalJson);

        if (! hash_equals($existing->fingerprint, $expectedFingerprint)) {
            throw new NotificationIdempotencyConflictException(
                'Une demande de notification avec la même clé d’idempotence et un contenu différent existe déjà.',
            );
        }

        try {
            $existing->loadMissing('distributions');
        } catch (Throwable) {
            throw new RuntimeException('Le registre de notifications est indisponible.');
        }

        return $this->toResult($existing, NotificationRequestOutcome::Existing);
    }

    /**
     * @return array{type: string, id: int, email?: string}
     */
    private function recipientPayload(
        NotificationRequestData $request,
        ?string $normalizedRecipientEmail,
    ): array {
        $payload = [
            'type' => 'user',
            'id' => $request->recipient->userId,
        ];

        if (
            in_array(NotificationChannel::Email, $request->channels, true)
            && $normalizedRecipientEmail !== null
        ) {
            $payload['email'] = strtolower(trim($normalizedRecipientEmail));
        }

        return $payload;
    }

    /**
     * @return array{
     *     title: string,
     *     body: string,
     *     action_label: string|null,
     *     action_url: string|null
     * }
     */
    private function contentPayload(NotificationRequestData $request): array
    {
        return [
            'title' => $request->content->title,
            'body' => $request->content->body,
            'action_label' => $request->content->actionLabel,
            'action_url' => $request->content->actionUrl,
        ];
    }

    private function toResult(
        NotificationRequest $request,
        NotificationRequestOutcome $outcome,
    ): NotificationRequestResultData {
        $distributions = [];

        foreach ($request->distributions as $distribution) {
            $createdAt = $distribution->created_at;

            if (! $createdAt instanceof DateTimeInterface) {
                throw new RuntimeException('Le registre de notifications est indisponible.');
            }

            $distributions[] = new NotificationDistributionData(
                distributionId: $distribution->id,
                channel: $distribution->channel,
                status: $distribution->status,
                attempts: $distribution->attempt_count,
                createdAt: DateTimeImmutable::createFromInterface($createdAt),
                lastAttemptAt: $distribution->last_attempt_at === null
                    ? null
                    : DateTimeImmutable::createFromInterface($distribution->last_attempt_at),
                processedAt: $distribution->processed_at === null
                    ? null
                    : DateTimeImmutable::createFromInterface($distribution->processed_at),
            );
        }

        return new NotificationRequestResultData(
            requestId: $request->id,
            outcome: $outcome,
            distributions: $distributions,
        );
    }
}
