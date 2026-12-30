<?php

namespace App\Shared\Notifications\Support;

use App\Shared\Notifications\Data\NotificationRequestData;
use App\Shared\Notifications\Enums\NotificationChannel;
use InvalidArgumentException;

final class NotificationRequestFingerprint
{
    public function __construct(
        private readonly ?NotificationKeyRing $keyRing = null,
    ) {}

    /**
     * Construit la représentation canonique de la demande utilisée pour
     * détecter la réutilisation d'une clé d'idempotence avec une demande différente.
     *
     * @return array{
     *     producer: string,
     *     notification_type: string,
     *     recipient: array{type: string, id: int, email?: string},
     *     channels: list<string>,
     *     content: array{
     *         title: string,
     *         body: string,
     *         action_label: string|null,
     *         action_url: string|null
     *     }
     * }
     */
    public function canonicalPayload(
        NotificationRequestData $request,
        ?string $normalizedRecipientEmail = null,
    ): array {
        $channels = array_map(
            static fn (NotificationChannel $channel): string => $channel->value,
            $request->channels,
        );
        sort($channels, SORT_STRING);

        $recipient = [
            'type' => 'user',
            'id' => $request->recipient->userId,
        ];

        $emailChannelRequested = in_array(NotificationChannel::Email, $request->channels, true);

        if ($emailChannelRequested) {
            if ($normalizedRecipientEmail === null) {
                throw new InvalidArgumentException(
                    'Une adresse e-mail normalisée est requise lorsque le canal e-mail est demandé.',
                );
            }

            $normalized = strtolower(trim($normalizedRecipientEmail));

            if (filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
                throw new InvalidArgumentException(
                    'L\'adresse e-mail normalisée du destinataire est invalide.',
                );
            }

            $recipient['email'] = $normalized;
        } elseif ($normalizedRecipientEmail !== null) {
            throw new InvalidArgumentException(
                'Une adresse e-mail normalisée ne peut être fournie que pour une demande incluant le canal e-mail.',
            );
        }

        return [
            'producer' => $request->producer->code,
            'notification_type' => $request->notificationType,
            'recipient' => $recipient,
            'channels' => $channels,
            'content' => [
                'title' => $request->content->title,
                'body' => $request->content->body,
                'action_label' => $request->content->actionLabel,
                'action_url' => $request->content->actionUrl,
            ],
        ];
    }

    public function canonicalJson(
        NotificationRequestData $request,
        ?string $normalizedRecipientEmail = null,
    ): string {
        return json_encode(
            $this->canonicalPayload($request, $normalizedRecipientEmail),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    public function forRequest(
        NotificationRequestData $request,
        ?string $normalizedRecipientEmail = null,
    ): string {
        return $this->forRequestWithKey(
            $request,
            $normalizedRecipientEmail,
            $this->keyRing()->current(),
        );
    }

    public function forRequestWithKey(
        NotificationRequestData $request,
        ?string $normalizedRecipientEmail,
        NotificationKey $key,
    ): string {
        return $key->fingerprintHash(
            $this->canonicalJson($request, $normalizedRecipientEmail),
        );
    }

    private function keyRing(): NotificationKeyRing
    {
        return $this->keyRing ?? app(NotificationKeyRing::class);
    }
}
