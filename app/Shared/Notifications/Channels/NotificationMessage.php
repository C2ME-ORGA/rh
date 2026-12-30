<?php

namespace App\Shared\Notifications\Channels;

use App\Shared\Notifications\Data\NotificationContentData;
use App\Shared\Notifications\Support\NotificationTransportTrace;
use Illuminate\Mail\SentMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Symfony\Component\Mime\Email;

/**
 * Notification Laravel native rendue de façon synchrone par le worker.
 */
final class NotificationMessage extends Notification
{
    public function __construct(
        public readonly string $notificationType,
        public readonly NotificationContentData $content,
        public readonly string $distributionId,
        public readonly string $attemptId,
        public readonly string $claimToken,
        public readonly int $attemptNumber,
        public readonly NotificationTransportTrace $transportTrace,
    ) {
        $this->id = $attemptId;
    }

    public function databaseType(object $notifiable): string
    {
        return $this->notificationType;
    }

    /**
     * @return array{
     *     title: string,
     *     body: string,
     *     action_label: string|null,
     *     action_url: string|null
     * }
     */
    public function toDatabase(object $notifiable): array
    {
        $content = $this->content;

        return [
            'title' => $content->title,
            'body' => $content->body,
            'action_label' => $content->actionLabel,
            'action_url' => $content->actionUrl,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $content = $this->content;
        $messageId = $this->deterministicMessageId();

        $message = (new MailMessage)
            ->theme('c2me')
            ->subject($content->title)
            ->greeting($content->title)
            ->withSymfonyMessage(static function (Email $email) use ($messageId): void {
                $email->getHeaders()->addIdHeader('Message-ID', $messageId);
            });

        foreach ($this->bodyLines($content->body) as $line) {
            $message->line($line);
        }

        if ($content->actionLabel !== null && $content->actionUrl !== null) {
            $message->action($content->actionLabel, $content->actionUrl);
        }

        return $message->salutation('L’équipe RH C2ME');
    }

    public function afterSending(object $notifiable, string $channel, mixed $response): void
    {
        if ($channel !== 'mail' || ! $response instanceof SentMessage) {
            return;
        }

        $this->transportTrace->recordProviderReference(
            $response->getSymfonySentMessage()->getMessageId(),
        );
    }

    private function deterministicMessageId(): string
    {
        $from = config('mail.from.address');
        $domain = 'localhost';

        if (is_string($from) && str_contains($from, '@')) {
            $candidate = substr($from, strrpos($from, '@') + 1);

            if ($candidate !== '' && preg_match('/^[A-Za-z0-9.-]+$/D', $candidate) === 1) {
                $domain = $candidate;
            }
        }

        return 'notification-'.$this->attemptId.'@'.$domain;
    }

    /**
     * @return list<string>
     */
    private function bodyLines(string $body): array
    {
        $lines = preg_split('/\R/u', $body);

        if ($lines === false) {
            return [$body];
        }

        $result = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);

            if ($trimmed !== '') {
                $result[] = $trimmed;
            }
        }

        return $result;
    }
}
