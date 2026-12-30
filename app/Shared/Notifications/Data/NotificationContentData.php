<?php

namespace App\Shared\Notifications\Data;

use App\Shared\Notifications\Exceptions\InvalidNotificationRequestException;

final readonly class NotificationContentData
{
    public const int MAX_TITLE_LENGTH = 160;

    public const int MAX_BODY_LENGTH = 4000;

    public const int MAX_ACTION_LABEL_LENGTH = 100;

    public const int MAX_ACTION_URL_LENGTH = 2048;

    public function __construct(
        public string $title,
        public string $body,
        public ?string $actionLabel = null,
        public ?string $actionUrl = null,
    ) {
        self::assertUtf8Text($title, 'Le titre', self::MAX_TITLE_LENGTH, false);
        self::assertUtf8Text($body, 'Le corps', self::MAX_BODY_LENGTH, true);

        if (($actionLabel === null) !== ($actionUrl === null)) {
            throw new InvalidNotificationRequestException(
                'Le libellé et l\'URL d\'action doivent être fournis ensemble ou omis ensemble.',
            );
        }

        if ($actionLabel !== null && $actionUrl !== null) {
            self::assertUtf8Text($actionLabel, 'Le libellé d\'action', self::MAX_ACTION_LABEL_LENGTH, false);
            self::assertActionUrl($actionUrl);
        }
    }

    private static function assertUtf8Text(
        string $value,
        string $label,
        int $maxLength,
        bool $allowLineBreaks,
    ): void {
        if (preg_match('//u', $value) !== 1) {
            throw new InvalidNotificationRequestException("{$label} doit être un texte UTF-8 valide.");
        }

        if (trim($value) === '') {
            throw new InvalidNotificationRequestException("{$label} ne peut pas être vide.");
        }

        if (mb_strlen($value) > $maxLength) {
            throw new InvalidNotificationRequestException(
                "{$label} ne peut pas dépasser {$maxLength} caractères.",
            );
        }

        $forbiddenControlPattern = $allowLineBreaks
            ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/'
            : '/[\x00-\x1F\x7F]/';

        if (preg_match($forbiddenControlPattern, $value) === 1) {
            throw new InvalidNotificationRequestException(
                "{$label} contient des caractères de contrôle interdits.",
            );
        }
    }

    private static function assertActionUrl(string $url): void
    {
        if (strlen($url) > self::MAX_ACTION_URL_LENGTH) {
            throw new InvalidNotificationRequestException(
                'L\'URL d\'action dépasse la longueur maximale autorisée.',
            );
        }

        if (preg_match('//u', $url) !== 1 || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            throw new InvalidNotificationRequestException(
                'L\'URL d\'action contient des caractères interdits.',
            );
        }

        if (str_starts_with($url, '/')) {
            if (str_starts_with($url, '//') || str_contains($url, '\\')) {
                throw new InvalidNotificationRequestException(
                    'L\'URL d\'action interne est invalide.',
                );
            }

            return;
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidNotificationRequestException(
                'L\'URL d\'action doit être une URL HTTP(S) valide ou un chemin interne.',
            );
        }

        $parts = parse_url($url);

        if (! is_array($parts)) {
            throw new InvalidNotificationRequestException(
                'L\'URL d\'action est invalide.',
            );
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');

        if (
            ! in_array($scheme, ['http', 'https'], true)
            || $host === ''
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            throw new InvalidNotificationRequestException(
                'L\'URL d\'action doit être une URL HTTP(S) sans identifiants intégrés.',
            );
        }
    }
}
