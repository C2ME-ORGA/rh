<?php

namespace Tests\Feature\Shared\Audit;

use App\Listeners\AuditAuthenticationListener;
use App\Models\User;
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Support\AuditContext;
use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Models\Role;
use App\Support\Filament\Auth\AuditLogin;
use App\Support\Filament\PanelAccess;
use Database\Seeders\Authorization\AuthorizationSeeder;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\SessionGuard;
use Illuminate\Cookie\CookieJar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Mockery;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class AuditAuthenticationProducerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AuthorizationSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel(PanelAccess::ADMIN));
    }

    public function test_successful_login_records_one_event_without_credentials(): void
    {
        $password = 'MotDePasseConnexion-8472!';
        $user = $this->userWithRole(SystemRole::Management, 'login-success@example.test', $password);

        Livewire::test(AuditLogin::class)
            ->fillForm([
                'email' => $user->email,
                'password' => $password,
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseCount('activity_log', 1);

        $row = DB::table('activity_log')->firstOrFail();
        $properties = $this->decodeProperties($row->properties);

        $this->assertSame('authentication.login_succeeded', $row->description);
        $this->assertSame('audit', $row->log_name);
        $this->assertSame((new User)->getMorphClass(), $row->causer_type);
        $this->assertSame((int) $user->getKey(), (int) $row->causer_id);
        $this->assertSame(User::class, $row->subject_type);
        $this->assertSame((int) $user->getKey(), (int) $row->subject_id);
        $this->assertNull($row->attribute_changes);
        $this->assertNull($row->event);
        $this->assertSame('user', $properties['actor_type']);
        $this->assertSame('success', $properties['outcome']);
        $this->assertNull($properties['failure_reason']);
        $this->assertSame('web', $properties['source']);
        $this->assertSame('login', $properties['operation']);

        $serializedRow = json_encode((array) $row, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($user->email, $serializedRow);
        $this->assertStringNotContainsString($password, $serializedRow);
    }

    public function test_failed_login_is_anonymous_and_never_stores_the_submitted_identifier(): void
    {
        $unknownIdentifier = 'compte-inconnu-9381@example.test';
        $unknownPassword = 'MotDePasseInconnu-9381!';
        $knownUser = User::factory()->create([
            'email' => 'compte-connu-9382@example.test',
            'password' => Hash::make('MotDePasseValide-9382!'),
        ]);
        $wrongPassword = 'MauvaisMotDePasse-9382!';

        Livewire::test(AuditLogin::class)
            ->fillForm([
                'email' => $unknownIdentifier,
                'password' => $unknownPassword,
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->assertGuest();

        Livewire::test(AuditLogin::class)
            ->fillForm([
                'email' => $knownUser->email,
                'password' => $wrongPassword,
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->assertGuest();
        $this->assertDatabaseCount('activity_log', 2);

        $rows = DB::table('activity_log')->orderBy('id')->get();

        foreach ($rows as $row) {
            $properties = $this->decodeProperties($row->properties);
            $serializedRow = json_encode((array) $row, JSON_THROW_ON_ERROR);

            $this->assertSame('authentication.login_failed', $row->description);
            $this->assertNull($row->causer_type);
            $this->assertNull($row->causer_id);
            $this->assertNull($row->subject_type);
            $this->assertNull($row->subject_id);
            $this->assertNull($row->attribute_changes);
            $this->assertNull($row->event);
            $this->assertSame('anonymous', $properties['actor_type']);
            $this->assertSame('failure', $properties['outcome']);
            $this->assertSame('authentication_failed', $properties['failure_reason']);
            $this->assertSame('web', $properties['source']);
            $this->assertSame('login', $properties['operation']);
            $this->assertStringNotContainsString($unknownIdentifier, $serializedRow);
            $this->assertStringNotContainsString($unknownPassword, $serializedRow);
            $this->assertStringNotContainsString($knownUser->email, $serializedRow);
            $this->assertStringNotContainsString($wrongPassword, $serializedRow);
        }
    }

    public function test_panel_access_denial_is_distinguished_from_authentication_failure(): void
    {
        $email = 'employee-denied-panel@example.test';
        $password = 'MotDePasseValide-5834!';
        $employee = $this->userWithRole(SystemRole::Employee, $email, $password);

        Livewire::test(AuditLogin::class)
            ->fillForm([
                'email' => $email,
                'password' => $password,
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->assertGuest();
        $this->assertDatabaseCount('activity_log', 1);

        $row = DB::table('activity_log')->firstOrFail();
        $properties = $this->decodeProperties($row->properties);
        $serializedRow = json_encode((array) $row, JSON_THROW_ON_ERROR);

        $this->assertSame('authentication.login_failed', $row->description);
        $this->assertNull($row->causer_id);
        $this->assertNull($row->subject_id);
        $this->assertSame('anonymous', $properties['actor_type']);
        $this->assertSame('failure', $properties['outcome']);
        $this->assertSame('authorization_denied', $properties['failure_reason']);
        $this->assertNotSame('authentication_failed', $properties['failure_reason']);
        $this->assertStringNotContainsString($email, $serializedRow);
        $this->assertStringNotContainsString($password, $serializedRow);
    }

    public function test_base_filament_login_page_also_classifies_panel_denial_correctly(): void
    {
        $email = 'employee-denied-base-login@example.test';
        $password = 'MotDePasseValide-5835!';
        $this->userWithRole(SystemRole::Employee, $email, $password);

        Livewire::test(BaseLogin::class)
            ->fillForm([
                'email' => $email,
                'password' => $password,
            ])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->assertGuest();
        $this->assertDatabaseCount('activity_log', 1);

        $row = DB::table('activity_log')->firstOrFail();
        $properties = $this->decodeProperties($row->properties);

        $this->assertSame('authentication.login_failed', $row->description);
        $this->assertSame('anonymous', $properties['actor_type']);
        $this->assertSame('authorization_denied', $properties['failure_reason']);
    }

    public function test_normal_panel_authorization_denial_does_not_create_an_authentication_event(): void
    {
        $employee = $this->userWithRole(SystemRole::Employee, 'employee-forbidden@example.test');

        $this->actingAs($employee)
            ->get('/admin')
            ->assertForbidden();

        $this->assertDatabaseCount('activity_log', 0);
        $this->assertAuthenticatedAs($employee);
    }

    public function test_all_authentication_events_use_the_available_correlation_id(): void
    {
        $correlationId = (string) Str::uuid();
        $user = $this->userWithRole(SystemRole::Management, 'correlation-auth@example.test');

        $this->app->make(AuditContext::class)->runWith($correlationId, function () use ($user): void {
            event(new Login('web', $user, false));
            event(new Failed('web', null, []));
            event(new Logout('web', $user));
            event(new PasswordReset($user));
        });

        $rows = DB::table('activity_log')->orderBy('id')->get();

        $this->assertSame(
            [
                'authentication.login_succeeded',
                'authentication.login_failed',
                'authentication.logout',
                'authentication.password_reset_succeeded',
            ],
            $rows->pluck('description')->all(),
        );

        foreach ($rows as $row) {
            $this->assertSame($correlationId, $row->correlation_id);
            $this->assertTrue(Str::isUuid((string) $row->event_uuid));
        }
    }

    public function test_explicit_logout_records_one_event_with_user_actor(): void
    {
        $user = $this->userWithRole(SystemRole::TechnicalAdmin, 'logout@example.test');

        $this->actingAs($user)
            ->post(route('filament.admin.auth.logout'))
            ->assertRedirect(route('filament.admin.auth.login'));

        $this->assertGuest();
        $this->assertDatabaseCount('activity_log', 1);

        $row = DB::table('activity_log')->firstOrFail();
        $properties = $this->decodeProperties($row->properties);

        $this->assertSame('authentication.logout', $row->description);
        $this->assertSame((new User)->getMorphClass(), $row->causer_type);
        $this->assertSame((int) $user->getKey(), (int) $row->causer_id);
        $this->assertSame(User::class, $row->subject_type);
        $this->assertSame((int) $user->getKey(), (int) $row->subject_id);
        $this->assertSame('user', $properties['actor_type']);
        $this->assertSame('success', $properties['outcome']);
        $this->assertSame('web', $properties['source']);
        $this->assertSame('logout', $properties['operation']);
        $this->assertIsString($properties['ip_address']);
        $this->assertNotFalse(filter_var($properties['ip_address'], FILTER_VALIDATE_IP));
    }

    public function test_forced_current_device_logout_is_recorded_as_logout(): void
    {
        $user = $this->userWithRole(SystemRole::Employee, 'forced-logout@example.test');

        event(new CurrentDeviceLogout('web', $user));

        $this->assertDatabaseCount('activity_log', 1);

        $row = DB::table('activity_log')->firstOrFail();
        $properties = $this->decodeProperties($row->properties);

        $this->assertSame('authentication.logout', $row->description);
        $this->assertSame((int) $user->getKey(), (int) $row->causer_id);
        $this->assertSame((int) $user->getKey(), (int) $row->subject_id);
        $this->assertSame('user', $properties['actor_type']);
        $this->assertSame('logout', $properties['operation']);
        $this->assertIsString($properties['ip_address']);
        $this->assertNotFalse(filter_var($properties['ip_address'], FILTER_VALIDATE_IP));
    }

    public function test_authenticate_session_invalidates_session_and_records_one_logout_event(): void
    {
        $password = 'MotDePasseInitial-7461!';
        $user = $this->userWithRole(SystemRole::Management, 'authenticate-session@example.test', $password);

        Livewire::test(AuditLogin::class)
            ->fillForm([
                'email' => $user->email,
                'password' => $password,
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticatedAs($user);

        DB::table('users')
            ->where('id', $user->getKey())
            ->update(['password' => Hash::make('MotDePasseModifie-7461!')]);
        $this->app['auth']->forgetGuards();

        $this->get('/admin')
            ->assertRedirect(route('filament.admin.auth.login'));

        $this->assertGuest();
        $this->assertDatabaseCount('activity_log', 2);

        $logoutRows = DB::table('activity_log')
            ->where('description', 'authentication.logout')
            ->get();

        $this->assertCount(1, $logoutRows);

        $row = $logoutRows->firstOrFail();
        $properties = $this->decodeProperties($row->properties);

        $this->assertSame((new User)->getMorphClass(), $row->causer_type);
        $this->assertSame((int) $user->getKey(), (int) $row->causer_id);
        $this->assertSame(User::class, $row->subject_type);
        $this->assertSame((int) $user->getKey(), (int) $row->subject_id);
        $this->assertSame('user', $properties['actor_type']);
        $this->assertSame('logout', $properties['operation']);
        $this->assertIsString($properties['ip_address']);
        $this->assertNotFalse(filter_var($properties['ip_address'], FILTER_VALIDATE_IP));
    }

    public function test_failed_login_audit_failure_propagates_without_form_error_or_credential_storage(): void
    {
        $email = 'failed-login-audit-failure@example.test';
        $password = 'MauvaisMotDePasse-8473!';
        User::factory()->create([
            'email' => $email,
            'password' => Hash::make('MotDePasseValide-8473!'),
        ]);
        $logger = new class implements AuditLogger
        {
            public ?AuditEventData $recordedEvent = null;

            public function record(AuditEventData $event): void
            {
                $this->recordedEvent = $event;

                throw new RuntimeException('Audit indisponible');
            }
        };
        $this->app->instance(AuditLogger::class, $logger);

        $component = Livewire::test(AuditLogin::class)
            ->fillForm([
                'email' => $email,
                'password' => $password,
            ]);

        try {
            $component->call('authenticate');
            $this->fail('L’échec Audit aurait dû être propagé.');
        } catch (ValidationException) {
            $this->fail('L’échec Audit ne doit pas être transformé en erreur de formulaire.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit indisponible', $exception->getMessage());
        }

        $component->assertHasNoFormErrors();
        $this->assertGuest();
        $this->assertDatabaseCount('activity_log', 0);
        $this->assertNotNull($logger->recordedEvent);
        $this->assertSame('authentication.login_failed', $logger->recordedEvent->action);
        $this->assertNull($logger->recordedEvent->actorId);
        $this->assertSame('anonymous', $logger->recordedEvent->actorType->value);
        $this->assertNull($logger->recordedEvent->subjectType);
        $this->assertNull($logger->recordedEvent->subjectId);
        $this->assertSame('failure', $logger->recordedEvent->outcome->value);
        $this->assertSame('authentication_failed', $logger->recordedEvent->failureReason?->value);
        $this->assertSame(
            ['source', 'operation'],
            array_keys($logger->recordedEvent->properties),
        );
        $this->assertSame('web', $logger->recordedEvent->properties['source']);
        $this->assertSame('login', $logger->recordedEvent->properties['operation']);

        $serializedEvent = json_encode([
            'action' => $logger->recordedEvent->action,
            'actorType' => $logger->recordedEvent->actorType->value,
            'actorId' => $logger->recordedEvent->actorId,
            'subjectType' => $logger->recordedEvent->subjectType,
            'subjectId' => $logger->recordedEvent->subjectId,
            'outcome' => $logger->recordedEvent->outcome->value,
            'failureReason' => $logger->recordedEvent->failureReason?->value,
            'ipAddress' => $logger->recordedEvent->ipAddress,
            'properties' => $logger->recordedEvent->properties,
        ], JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString($email, $serializedEvent);
        $this->assertStringNotContainsString($password, $serializedEvent);
    }

    public function test_login_audit_failure_invalidates_session_and_propagates(): void
    {
        $user = $this->userWithRole(SystemRole::Management, 'login-audit-failure@example.test');
        $logger = new class implements AuditLogger
        {
            public function record(AuditEventData $event): void
            {
                throw new RuntimeException('Audit indisponible');
            }
        };
        $this->app->instance(AuditLogger::class, $logger);

        try {
            Livewire::test(AuditLogin::class)
                ->fillForm([
                    'email' => $user->email,
                    'password' => 'password',
                ])
                ->call('authenticate');

            $this->fail('L’échec Audit aurait dû être propagé.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit indisponible', $exception->getMessage());
        }

        $this->assertGuest();
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_login_audit_failure_logs_cookie_cleanup_failure_and_still_cleans_session(): void
    {
        $correlationId = (string) Str::uuid();
        $auditException = new RuntimeException('Audit unavailable');
        $cleanupException = new RuntimeException('Cookie cleanup failed');

        $this->fakeAuditLoggerThrowing($auditException);
        $this->setRequestCorrelationId($correlationId);
        $this->installAuthenticationCleanupMocks(cookieFailure: $cleanupException);

        $entries = [];
        $this->captureLogs($entries);
        $this->dispatchLoginAuditFailure($auditException);

        $log = $this->singleCleanupLog($entries);

        $this->assertSame('warning', $log['level']);
        $this->assertSame([
            'cleanup_step' => 'recaller_cookie',
            'exception_class' => RuntimeException::class,
            'correlation_id' => $correlationId,
        ], $log['context']);
        $this->assertNoThrowableIn($log['context']);
    }

    public function test_login_audit_failure_logs_session_cleanup_failure(): void
    {
        $correlationId = (string) Str::uuid();
        $auditException = new RuntimeException('Audit unavailable');
        $cleanupException = new LogicException('Session cleanup failed');

        $this->fakeAuditLoggerThrowing($auditException);
        $this->setRequestCorrelationId($correlationId);
        $this->installAuthenticationCleanupMocks(sessionFailure: $cleanupException);

        $entries = [];
        $this->captureLogs($entries);
        $this->dispatchLoginAuditFailure($auditException);

        $log = $this->singleCleanupLog($entries);

        $this->assertSame([
            'cleanup_step' => 'session',
            'exception_class' => LogicException::class,
            'correlation_id' => $correlationId,
        ], $log['context']);
        $this->assertNoThrowableIn($log['context']);
    }

    public function test_cleanup_failure_log_omits_sensitive_exception_message(): void
    {
        $correlationId = (string) Str::uuid();
        $sensitiveMessage = 'password=SuperSecretCookieCleanup-9381';
        $auditException = new RuntimeException('Audit unavailable');
        $cleanupException = new RuntimeException($sensitiveMessage);

        $this->fakeAuditLoggerThrowing($auditException);
        $this->setRequestCorrelationId($correlationId);
        $this->installAuthenticationCleanupMocks(cookieFailure: $cleanupException);

        $entries = [];
        $this->captureLogs($entries);
        $this->dispatchLoginAuditFailure($auditException);

        $log = $this->singleCleanupLog($entries);

        $this->assertStringNotContainsString($sensitiveMessage, $this->serializeLog($log));
        $this->assertSame(['cleanup_step', 'exception_class', 'correlation_id'], array_keys($log['context']));
        $this->assertNoThrowableIn($log['context']);
    }

    public function test_cleanup_failure_log_omits_exception_object_and_only_keeps_allowed_fields(): void
    {
        $correlationId = (string) Str::uuid();
        $sensitiveMessage = 'password=SuperSecretCleanupPayload-9382';
        $auditException = new RuntimeException('Audit unavailable');
        $cleanupException = new RuntimeException($sensitiveMessage);

        // Le contenu exact d'une trace PHP n'est pas garanti (arguments
        // tronqués ou omis selon la configuration). Ce test démontre que le
        // logger ne reçoit ni l'objet Throwable ni aucun champ de celui-ci.
        $this->fakeAuditLoggerThrowing($auditException);
        $this->setRequestCorrelationId($correlationId);
        $this->installAuthenticationCleanupMocks(sessionFailure: $cleanupException);

        $entries = [];
        $this->captureLogs($entries);
        $this->dispatchLoginAuditFailure($auditException);

        $log = $this->singleCleanupLog($entries);

        $this->assertSame('audit_authentication_cleanup_failed', $log['message']);
        $this->assertSame([
            'cleanup_step' => 'session',
            'exception_class' => RuntimeException::class,
            'correlation_id' => $correlationId,
        ], $log['context']);
        $this->assertStringNotContainsString($sensitiveMessage, $this->serializeLog($log));
        $this->assertArrayNotHasKey('exception', $log['context']);
        $this->assertArrayNotHasKey('message', $log['context']);
        $this->assertArrayNotHasKey('trace', $log['context']);
        $this->assertArrayNotHasKey('previous', $log['context']);
        $this->assertNoThrowableIn($log['context']);
    }

    private function fakeAuditLoggerThrowing(RuntimeException $exception): void
    {
        $this->app->instance(AuditLogger::class, new class($exception) implements AuditLogger
        {
            public function __construct(
                private readonly RuntimeException $exception,
            ) {}

            public function record(AuditEventData $event): void
            {
                throw $this->exception;
            }
        });
    }

    private function setRequestCorrelationId(string $correlationId): void
    {
        $request = Request::create('/admin/login', 'POST');
        $request->attributes->set('audit_correlation_id', $correlationId);

        $this->app->instance('request', $request);
    }

    private function installAuthenticationCleanupMocks(
        ?Throwable $cookieFailure = null,
        ?Throwable $sessionFailure = null,
    ): void {
        $cookieJar = Mockery::mock(CookieJar::class);
        $unqueue = $cookieJar->shouldReceive('unqueue')
            ->once()
            ->with('remember_web_test');

        if ($cookieFailure !== null) {
            $unqueue->andThrow($cookieFailure);
        }

        $guard = Mockery::mock(SessionGuard::class);
        $guard->shouldReceive('getRecallerName')->once()->andReturn('remember_web_test');
        $guard->shouldReceive('getCookieJar')->once()->andReturn($cookieJar);

        Auth::shouldReceive('guard')->once()->with('web')->andReturn($guard);
        Auth::shouldReceive('forgetGuards')->once();

        $sessionStore = Mockery::mock(Store::class);
        $invalidate = $sessionStore->shouldReceive('invalidate')->once();

        if ($sessionFailure !== null) {
            $invalidate->andThrow($sessionFailure);
            $sessionStore->shouldNotReceive('regenerateToken');
        } else {
            $sessionStore->shouldReceive('regenerateToken')->once();
        }

        $sessionManager = Mockery::mock(SessionManager::class);
        $sessionManager->shouldReceive('driver')->once()->andReturn($sessionStore);

        $this->app->instance('session', $sessionManager);
    }

    private function dispatchLoginAuditFailure(RuntimeException $expectedException): void
    {
        $user = User::factory()->create();

        try {
            $this->app->make(AuditAuthenticationListener::class)
                ->handleLogin(new Login('web', $user, false));

            $this->fail('L’échec Audit aurait dû être propagé.');
        } catch (RuntimeException $exception) {
            $this->assertSame($expectedException, $exception);
        }
    }

    /**
     * @param  list<array{level: string, message: string, context: array<string, mixed>}>  $entries
     */
    private function captureLogs(array &$entries): void
    {
        $logger = Mockery::mock();
        $logger->shouldIgnoreMissing();

        foreach (['critical', 'error', 'warning'] as $level) {
            $logger->shouldReceive($level)->andReturnUsing(
                function (string $message, array $context = []) use (&$entries, $level): void {
                    $entries[] = [
                        'level' => $level,
                        'message' => $message,
                        'context' => $context,
                    ];
                },
            );
        }

        Log::swap($logger);
    }

    /**
     * @param  list<array{level: string, message: string, context: array<string, mixed>}>  $entries
     * @return array{level: string, message: string, context: array<string, mixed>}
     */
    private function singleCleanupLog(array $entries): array
    {
        $cleanupLogs = array_values(array_filter(
            $entries,
            fn (array $entry): bool => $entry['message'] === 'audit_authentication_cleanup_failed',
        ));

        $this->assertCount(1, $cleanupLogs);

        return $cleanupLogs[0];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function assertNoThrowableIn(array $context): void
    {
        array_walk_recursive($context, function (mixed $value, string|int $key): void {
            $this->assertNotInstanceOf(Throwable::class, $value);
        });
    }

    /**
     * @param  array{level: string, message: string, context: array<string, mixed>}  $log
     */
    private function serializeLog(array $log): string
    {
        return json_encode([
            'message' => $log['message'],
            'context' => $log['context'],
        ], JSON_THROW_ON_ERROR);
    }

    private function userWithRole(
        SystemRole $role,
        string $email,
        string $password = 'password',
    ): User {
        $user = User::factory()->create([
            'email' => $email,
            'password' => Hash::make($password),
        ]);

        $user->role_id = (int) Role::query()
            ->where('code', $role->value)
            ->firstOrFail()
            ->getKey();
        $user->save();

        return $user;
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
