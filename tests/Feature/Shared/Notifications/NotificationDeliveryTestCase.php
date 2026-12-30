<?php

namespace Tests\Feature\Shared\Notifications;

use App\Models\User;
use App\Shared\Notifications\Contracts\NotificationDispatcher;
use App\Shared\Notifications\Data\NotificationContentData;
use App\Shared\Notifications\Data\NotificationProducerData;
use App\Shared\Notifications\Data\NotificationRecipientData;
use App\Shared\Notifications\Data\NotificationRequestData;
use App\Shared\Notifications\Data\NotificationRequestResultData;
use App\Shared\Notifications\Enums\NotificationChannel;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\SentMessage;
use Tests\TestCase;

abstract class NotificationDeliveryTestCase extends TestCase
{
    use RefreshDatabase;

    private static int $requestSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'app.name' => 'RH C2ME',
            'app.url' => 'https://rh.test',
        ]);

        // Les tests de distribution et de transactions doivent partir d'un
        // niveau racine 0 avec un gestionnaire de transactions réel, sans
        // transaction englobante de test ignorée par le gestionnaire Laravel.
        $this->rollBackOpenDatabaseTransactions();

        $connection = DB::connection();
        $transactionsManager = new DatabaseTransactionsManager;

        $this->app->instance('db.transactions', $transactionsManager);
        $connection->setTransactionManager($transactionsManager);
    }

    /**
     * @param  list<NotificationChannel>  $channels
     */
    protected function request(
        int $userId,
        array $channels = [NotificationChannel::Internal],
        string $producer = 'employees',
        ?string $idempotencyKey = null,
        string $notificationType = 'employees.contract_expiring',
        string $title = 'Titre de la notification',
        string $body = 'Corps de la notification',
        ?string $actionLabel = null,
        ?string $actionUrl = null,
    ): NotificationRequestData {
        return new NotificationRequestData(
            producer: new NotificationProducerData($producer),
            idempotencyKey: $idempotencyKey ?? sprintf('request-%06d', ++self::$requestSequence),
            notificationType: $notificationType,
            recipient: new NotificationRecipientData($userId),
            channels: $channels,
            content: new NotificationContentData($title, $body, $actionLabel, $actionUrl),
        );
    }

    protected function dispatch(NotificationRequestData $request): NotificationRequestResultData
    {
        return $this->app->make(NotificationDispatcher::class)->dispatch($request);
    }

    protected function createRecipient(string $email = 'alice@example.test'): User
    {
        return User::factory()->create([
            'email' => $email,
        ]);
    }

    /**
     * @return list<SentMessage>
     */
    protected function sentMessages(): array
    {
        $transport = Mail::mailer()->getSymfonyTransport();

        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return $transport->messages()->values()->all();
    }
}
