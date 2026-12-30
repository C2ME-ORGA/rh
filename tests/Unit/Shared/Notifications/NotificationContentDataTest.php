<?php

namespace Tests\Unit\Shared\Notifications;

use App\Shared\Notifications\Data\NotificationContentData;
use App\Shared\Notifications\Exceptions\InvalidNotificationRequestException;
use Error;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NotificationContentDataTest extends TestCase
{
    public function test_valid_content_exposes_only_controlled_fields(): void
    {
        $content = new NotificationContentData(
            title: 'Nouveau document disponible',
            body: "Un document est disponible.\nConsultez votre espace.",
            actionLabel: 'Ouvrir mon espace',
            actionUrl: '/employee/documents',
        );

        $this->assertSame(
            ['title', 'body', 'actionLabel', 'actionUrl'],
            array_keys((array) $content),
        );
        $this->assertSame('Nouveau document disponible', $content->title);
        $this->assertSame('Ouvrir mon espace', $content->actionLabel);
        $this->assertSame('/employee/documents', $content->actionUrl);
    }

    public function test_content_without_action_is_valid(): void
    {
        $content = new NotificationContentData('Titre', 'Corps');

        $this->assertNull($content->actionLabel);
        $this->assertNull($content->actionUrl);
    }

    public function test_content_is_immutable(): void
    {
        $content = new NotificationContentData('Titre', 'Corps');

        $this->expectException(Error::class);

        $content->title = 'Autre';
    }

    public function test_arbitrary_metadata_is_not_accepted(): void
    {
        $this->expectException(Error::class);

        /** @phpstan-ignore-next-line */
        new NotificationContentData(title: 'Titre', body: 'Corps', metadata: ['secret' => 'value']);
    }

    public function test_attachments_cc_bcc_and_html_are_not_exposed(): void
    {
        $reflection = new \ReflectionClass(NotificationContentData::class);
        $propertyNames = array_map(
            static fn (\ReflectionProperty $property): string => $property->getName(),
            $reflection->getProperties(),
        );

        foreach (['metadata', 'attachments', 'cc', 'bcc', 'html'] as $forbiddenProperty) {
            $this->assertNotContains($forbiddenProperty, $propertyNames);
        }
    }

    public function test_valid_http_and_internal_action_urls_are_accepted(): void
    {
        foreach (['/admin/employees', 'https://rh.example.test/admin?tab=documents'] as $url) {
            $content = new NotificationContentData('Titre', 'Corps', 'Action', $url);

            $this->assertSame($url, $content->actionUrl);
        }
    }

    /**
     * @return array<string, array{string, string, string|null, string|null}>
     */
    public static function invalidContentProvider(): array
    {
        return [
            'titre vide' => ['   ', 'Corps', null, null],
            'titre trop long' => [str_repeat('a', NotificationContentData::MAX_TITLE_LENGTH + 1), 'Corps', null, null],
            'titre avec retour ligne' => ["Titre\ninterdit", 'Corps', null, null],
            'corps vide' => ['Titre', "\t  ", null, null],
            'corps trop long' => ['Titre', str_repeat('a', NotificationContentData::MAX_BODY_LENGTH + 1), null, null],
            'corps avec octet nul' => ['Titre', "Corps\x00invalide", null, null],
            'corps utf8 invalide' => ['Titre', "\xB1\x31", null, null],
            'libelle sans url' => ['Titre', 'Corps', 'Action', null],
            'url sans libelle' => ['Titre', 'Corps', null, '/admin'],
            'libelle vide' => ['Titre', 'Corps', '   ', '/admin'],
            'libelle trop long' => ['Titre', 'Corps', str_repeat('a', NotificationContentData::MAX_ACTION_LABEL_LENGTH + 1), '/admin'],
            'url javascript' => ['Titre', 'Corps', 'Action', 'javascript:alert(1)'],
            'url data' => ['Titre', 'Corps', 'Action', 'data:text/html,test'],
            'url mailto' => ['Titre', 'Corps', 'Action', 'mailto:test@example.test'],
            'url relative double slash' => ['Titre', 'Corps', 'Action', '//evil.example.test/path'],
            'url avec identifiants' => ['Titre', 'Corps', 'Action', 'https://user:pass@example.test/path'],
            'url avec espace' => ['Titre', 'Corps', 'Action', 'https://example.test/a b'],
            'url trop longue' => ['Titre', 'Corps', 'Action', '/'.str_repeat('a', NotificationContentData::MAX_ACTION_URL_LENGTH)],
        ];
    }

    #[DataProvider('invalidContentProvider')]
    public function test_invalid_content_is_rejected(
        string $title,
        string $body,
        ?string $actionLabel,
        ?string $actionUrl,
    ): void {
        $this->expectException(InvalidNotificationRequestException::class);

        new NotificationContentData($title, $body, $actionLabel, $actionUrl);
    }
}
