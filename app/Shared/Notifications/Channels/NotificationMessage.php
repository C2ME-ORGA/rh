<?php

namespace App\Shared\Notifications\Channels;

use App\Shared\Notifications\Data\NotificationContentData;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Notification Laravel native rendue de façon synchrone par le worker.
 */
final class NotificationMessage extends Notification
{
    public function __construct(
        public readonly string $notificationType,
        public readonly NotificationContentData $content,
    ) {}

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

        $message = (new MailMessage)
            ->theme('c2me')
            ->subject($content->title)
            ->greeting($content->title);

        foreach ($this->bodyLines($content->body) as $line) {
            $message->line($line);
        }

        if ($content->actionLabel !== null && $content->actionUrl !== null) {
            $message->action($content->actionLabel, $content->actionUrl);
        }

        return $message->salutation('L’équipe RH C2ME');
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
