<?php

namespace Tests\Feature\Shared\Notifications;

use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Enums\NotificationDistributionStatus;
use App\Shared\Notifications\Enums\NotificationRequestOutcome;
use App\Shared\Notifications\Exceptions\NotificationRecipientUnavailableException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Mime\Email;

class NotificationEmailDeliveryTest extends NotificationDeliveryTestCase
{
    public function test_email_is_sent_to_resolved_address_with_c2me_theme_and_text_version(): void
    {
        $recipient = $this->createRecipient('alice@example.test');

        $result = $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
            title: 'Contrat à renouveler',
            body: "Le contrat arrive à échéance.\nMerci de le compléter.",
            actionLabel: 'Ouvrir le dossier',
            actionUrl: 'https://rh.test/admin/employees',
        ));

        $this->assertSame(NotificationRequestOutcome::Accepted, $result->outcome);
        $this->assertSame(NotificationChannel::Email, $result->distributions[0]->channel);
        $this->assertSame(NotificationDistributionStatus::Planned, $result->distributions[0]->status);
        $this->assertDatabaseCount('notifications', 0);

        $messages = $this->sentMessages();

        $this->assertCount(1, $messages);

        $email = $messages[0]->getOriginalMessage();

        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame('alice@example.test', $email->getTo()[0]->getAddress());
        $this->assertSame('Contrat à renouveler', $email->getSubject());

        $html = (string) $email->getHtmlBody();
        $text = (string) $email->getTextBody();

        $this->assertStringContainsString('RH C2ME', $html);
        $this->assertStringContainsString('Inter', $html);
        $this->assertStringContainsString('#0050d7', strtolower($html));
        $this->assertStringContainsString('Contrat à renouveler', $html);
        $this->assertStringContainsString('Le contrat arrive à échéance.', $html);
        $this->assertStringContainsString('Merci de le compléter.', $html);
        $this->assertStringContainsString('Ouvrir le dossier', $html);
        $this->assertStringContainsString('https://rh.test/admin/employees', $html);
        $this->assertStringContainsString('L’équipe RH C2ME', $html);

        $this->assertStringContainsString('Le contrat arrive à échéance.', $text);
        $this->assertStringContainsString('Merci de le compléter.', $text);
        $this->assertStringContainsString('Ouvrir le dossier', $text);
        $this->assertStringContainsString('https://rh.test/admin/employees', $text);
        $this->assertStringNotContainsString('<html', strtolower($text));
    }

    public function test_email_content_is_escaped_in_html_part_and_plain_in_text_part(): void
    {
        $recipient = $this->createRecipient('escape@example.test');

        $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
            title: 'Notification <script>alert(1)</script>',
            body: 'Texte <img src=x onerror=alert(1)> & <b>gras</b>',
            actionLabel: 'Ouvrir <ici>',
            actionUrl: 'https://rh.test/admin?x=1&y=2',
        ));

        $email = $this->sentMessages()[0]->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);

        $html = (string) $email->getHtmlBody();
        $text = (string) $email->getTextBody();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('&lt;img', $html);
        $this->assertStringContainsString('Notification', $text);
        $this->assertStringContainsString('Texte', $text);
        $this->assertStringNotContainsString('<html', strtolower($text));
    }

    public function test_email_is_not_replaced_by_a_free_address_from_the_producer(): void
    {
        $recipient = $this->createRecipient('resolved@example.test');
        $otherUser = $this->createRecipient('other@example.test');

        $this->dispatch($this->request(
            userId: $recipient->id,
            channels: [NotificationChannel::Email],
        ));

        $email = $this->sentMessages()[0]->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);

        $to = array_map(
            static fn ($address): string => $address->getAddress(),
            $email->getTo(),
        );

        $this->assertSame(['resolved@example.test'], $to);
        $this->assertNotContains($otherUser->email, $to);
    }

    public function test_email_channel_refuses_missing_recipient_address_without_leaking_data(): void
    {
        $recipient = $this->createRecipient('missing@example.test');
        DB::table('users')->where('id', $recipient->id)->update(['email' => '']);
        $recipient->refresh();

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Email],
            ));

            $this->fail('Une adresse e-mail absente doit être refusée.');
        } catch (NotificationRecipientUnavailableException $exception) {
            $this->assertStringNotContainsString('missing@example.test', $exception->getMessage());
            $this->assertSame(
                'L’adresse e-mail du destinataire est indisponible ou invalide.',
                $exception->getMessage(),
            );
        }

        $this->assertSame([], $this->sentMessages());
    }

    public function test_email_channel_refuses_invalid_recipient_address_without_leaking_data(): void
    {
        $recipient = $this->createRecipient('invalid@example.test');
        DB::table('users')->where('id', $recipient->id)->update(['email' => 'not-an-email']);
        $recipient->refresh();

        try {
            $this->dispatch($this->request(
                userId: $recipient->id,
                channels: [NotificationChannel::Email],
            ));

            $this->fail('Une adresse e-mail invalide doit être refusée.');
        } catch (NotificationRecipientUnavailableException $exception) {
            $this->assertStringNotContainsString('not-an-email', $exception->getMessage());
        }

        $this->assertSame([], $this->sentMessages());
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_email_channel_refuses_unknown_user_without_sending(): void
    {
        $this->expectException(NotificationRecipientUnavailableException::class);

        try {
            $this->dispatch($this->request(
                userId: 999999,
                channels: [NotificationChannel::Email],
            ));
        } finally {
            $this->assertSame([], $this->sentMessages());
            $this->assertDatabaseCount('notifications', 0);
        }
    }
}
