<?php

namespace Tests\Feature\Shared\Audit;

use App\Models\User;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Support\AuditContext;
use App\Shared\Authorization\Enums\SystemRole;
use App\Support\Filament\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use App\Support\Filament\Auth\RequestPasswordReset;
use App\Support\Filament\Auth\ResetPassword;
use App\Support\Filament\PanelAccess;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Authentication\InteractsWithPasswordRecovery;
use Tests\TestCase;

class AuditPasswordResetProducerTest extends TestCase
{
    use InteractsWithPasswordRecovery;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AuthorizationSeeder::class);
        $this->app->setLocale('fr');
    }

    #[DataProvider('panels')]
    public function test_successful_password_reset_records_one_minimal_audit_event(
        string $panelId,
        SystemRole $role,
        string $loginPath,
        string $protectedPath,
    ): void {
        $oldPassword = 'AncienAuditReset-7100!';
        $newPassword = 'NouveauAuditReset-7101!';
        $user = $this->userWithRole($role, $panelId.'-audit-reset@example.test', $oldPassword);
        $oldHash = (string) DB::table('users')->where('id', $user->getKey())->value('password');
        $oldRememberToken = (string) DB::table('users')->where('id', $user->getKey())->value('remember_token');
        $token = Password::broker()->createToken($user);
        $resetUrl = $this->trustedResetUrlFor($panelId, $user, $token);

        $this->resetViaLivewire($panelId, $user->email, $token, $newPassword, $newPassword)
            ->assertHasNoFormErrors()
            ->assertRedirect(route('filament.'.$panelId.'.auth.login'));

        $this->assertDatabaseCount('activity_log', 1);

        $row = DB::table('activity_log')->firstOrFail();
        $properties = $this->decodeProperties($row->properties);

        $this->assertSame('authentication.password_reset_succeeded', $row->description);
        $this->assertSame('audit', $row->log_name);
        $this->assertSame((new User)->getMorphClass(), $row->causer_type);
        $this->assertSame((int) $user->getKey(), (int) $row->causer_id);
        $this->assertSame(User::class, $row->subject_type);
        $this->assertSame((int) $user->getKey(), (int) $row->subject_id);
        $this->assertNull($row->attribute_changes);
        $this->assertNull($row->event);
        $this->assertTrue(Str::isUuid((string) $row->event_uuid));
        $this->assertTrue(Str::isUuid((string) $row->correlation_id));
        $this->assertSame('user', $properties['actor_type']);
        $this->assertSame('success', $properties['outcome']);
        $this->assertNull($properties['failure_reason']);
        $this->assertSame('web', $properties['source']);
        $this->assertSame('password_reset', $properties['operation']);
        $this->assertIsString($properties['ip_address']);
        $this->assertNotFalse(filter_var($properties['ip_address'], FILTER_VALIDATE_IP));

        $fresh = $user->fresh();
        $this->assertNotNull($fresh);

        $serializedRow = json_encode((array) $row, JSON_THROW_ON_ERROR);

        foreach (array_filter([
            $user->email,
            $user->name,
            $oldPassword,
            $newPassword,
            $oldHash,
            (string) $fresh->password,
            $oldRememberToken,
            (string) $fresh->remember_token,
            $token,
            $resetUrl,
        ], static fn (string $value): bool => $value !== '') as $secret) {
            $this->assertStringNotContainsString($secret, $serializedRow);
        }
    }

    #[DataProvider('panels')]
    public function test_password_reset_request_does_not_record_any_audit_event(
        string $panelId,
        SystemRole $role,
        string $loginPath,
        string $protectedPath,
    ): void {
        Notification::fake();

        $user = $this->userWithRole($role, $panelId.'-audit-request@example.test');

        $this->activatePanel($panelId);

        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $user->email])
            ->call('request')
            ->assertHasNoFormErrors();

        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $panelId.'-audit-unknown@example.test'])
            ->call('request')
            ->assertHasNoFormErrors();

        Notification::assertSentTimes(ResetPasswordNotification::class, 1);
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_rejected_password_reset_does_not_record_any_audit_event(): void
    {
        $user = $this->userWithRole(SystemRole::Management, 'audit-rejected@example.test', 'AncienAuditReset-7200!');
        $token = Password::broker()->createToken($user);

        $this->resetViaLivewire(PanelAccess::ADMIN, $user->email, 'jeton-invalide', 'NouveauAuditReset-7201!', 'NouveauAuditReset-7201!')
            ->assertHasNoFormErrors()
            ->assertNotified('Ce lien de réinitialisation est invalide ou a expiré.');

        $this->assertDatabaseCount('activity_log', 0);

        $this->resetSessionState();

        $this->activatePanel(PanelAccess::ADMIN);

        Livewire::test(ResetPassword::class, [
            'email' => $user->email,
            'token' => $token,
        ])
            ->fillForm([
                'password' => 'court',
                'passwordConfirmation' => 'court',
            ])
            ->call('resetPassword')
            ->assertHasFormErrors(['password']);

        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_audit_event_uses_available_correlation_id(): void
    {
        $correlationId = (string) Str::uuid();
        $user = User::factory()->create(['email' => 'audit-correlation-reset@example.test']);

        $this->app->make(AuditContext::class)->runWith($correlationId, function () use ($user): void {
            event(new PasswordReset($user));
        });

        $this->assertDatabaseCount('activity_log', 1);
        $row = DB::table('activity_log')->firstOrFail();

        $this->assertSame('authentication.password_reset_succeeded', $row->description);
        $this->assertSame($correlationId, $row->correlation_id);
        $this->assertSame((int) $user->getKey(), (int) $row->causer_id);
        $this->assertSame((int) $user->getKey(), (int) $row->subject_id);
    }

    public function test_password_reset_event_without_user_is_ignored(): void
    {
        event(new PasswordReset(null));

        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_audit_write_failure_rolls_back_reset_and_propagates_without_consuming_token(): void
    {
        $oldPassword = 'AncienAuditFailure-7300!';
        $newPassword = 'NouveauAuditFailure-7301!';
        $user = $this->userWithRole(SystemRole::Management, 'audit-failure-reset@example.test', $oldPassword);
        $user->forceFill(['remember_token' => 'ancien-remember-token-7300'])->save();

        $oldHash = (string) DB::table('users')->where('id', $user->getKey())->value('password');
        $oldRememberToken = (string) DB::table('users')->where('id', $user->getKey())->value('remember_token');
        $token = Password::broker()->createToken($user);
        $resetUrl = $this->trustedResetUrlFor(PanelAccess::ADMIN, $user, $token);

        /** @var list<array{message: string, context: array<string, mixed>}> $logs */
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logs): void {
            $logs[] = [
                'message' => $event->message,
                'context' => $event->context,
            ];
        });

        $originalLogger = $this->app->make(AuditLogger::class);

        $this->app->instance(AuditLogger::class, new class implements AuditLogger
        {
            public ?AuditEventData $recordedEvent = null;

            public function record(AuditEventData $event): void
            {
                $this->recordedEvent = $event;

                throw new RuntimeException('Audit indisponible');
            }
        });

        $caught = null;

        try {
            $this->resetViaLivewire(
                PanelAccess::ADMIN,
                $user->email,
                $token,
                $newPassword,
                $newPassword,
            );
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertSame('Audit indisponible', $caught->getMessage());
        $this->assertGuest();

        $fresh = $user->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame($oldHash, $fresh->password);
        $this->assertTrue(Hash::check($oldPassword, $fresh->password));
        $this->assertFalse(Hash::check($newPassword, $fresh->password));
        $this->assertSame($oldRememberToken, $fresh->remember_token);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseCount('activity_log', 0);

        $serializedLogs = json_encode($logs, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($oldPassword, $serializedLogs);
        $this->assertStringNotContainsString($newPassword, $serializedLogs);
        $this->assertStringNotContainsString($token, $serializedLogs);
        $this->assertStringNotContainsString($resetUrl, $serializedLogs);
        $this->assertStringNotContainsString($user->email, $serializedLogs);

        $this->app->instance(AuditLogger::class, $originalLogger);
        $this->resetSessionState();

        $this->resetViaLivewire(
            PanelAccess::ADMIN,
            $user->email,
            $token,
            $newPassword,
            $newPassword,
        )
            ->assertHasNoFormErrors()
            ->assertRedirect(route('filament.admin.auth.login'));

        $fresh = $user->fresh();
        $this->assertNotNull($fresh);
        $this->assertTrue(Hash::check($newPassword, $fresh->password));
        $this->assertNotSame($oldRememberToken, $fresh->remember_token);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseCount('activity_log', 1);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'authentication.password_reset_succeeded',
            'causer_id' => $user->getKey(),
            'subject_id' => $user->getKey(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeProperties(string $properties): array
    {
        $decoded = json_decode($properties, true, flags: JSON_THROW_ON_ERROR);

        $this->assertIsArray($decoded);

        return $decoded;
    }
}
