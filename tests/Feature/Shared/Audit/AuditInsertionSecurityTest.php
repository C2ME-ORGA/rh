<?php

namespace Tests\Feature\Shared\Audit;

use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;
use App\Shared\Audit\Enums\AuditActorType;
use App\Shared\Audit\Exceptions\AuditConfigurationException;
use App\Shared\Audit\Models\AuditActivity;
use App\Shared\Audit\Models\Builders\AuditActivityBuilder;
use App\Shared\Audit\Models\Query\AuditQueryBuilder;
use App\Shared\Audit\Services\AuditWriteScope;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use LogicException;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Spatie\Activitylog\Actions\CleanActivityLogAction;
use Spatie\Activitylog\Actions\LogActivityAction;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class AuditInsertionSecurityTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function validActivityAttributes(): array
    {
        return [
            'log_name' => 'audit',
            'description' => 'user.created',
            'event_uuid' => (string) Str::uuid(),
            'correlation_id' => (string) Str::uuid(),
        ];
    }

    /**
     * @param  callable(): mixed  $operation
     */
    private function assertInsertionRejected(callable $operation): void
    {
        try {
            $operation();

            $this->fail('Une insertion Audit directe doit être refusée.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Audit', $exception->getMessage());
        }
    }

    private function logger(): AuditLogger
    {
        return $this->app->make(AuditLogger::class);
    }

    public function test_old_public_insertion_window_method_is_removed_and_cannot_create_event(): void
    {
        $this->assertFalse(method_exists(AuditActivity::class, 'createThroughAuditLogger'));
        $this->assertFalse(method_exists(AuditActivity::class, 'isInsertionAuthorized'));

        $attributes = $this->validActivityAttributes();
        $error = null;

        try {
            AuditActivity::createThroughAuditLogger(static function () use ($attributes): void {
                $activity = new AuditActivity;
                $activity->forceFill($attributes);
                $activity->save();
            });
        } catch (\BadMethodCallException $caught) {
            $error = $caught;
        }

        $this->assertInstanceOf(\BadMethodCallException::class, $error);
        $this->assertStringContainsString('createThroughAuditLogger', $error->getMessage());
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_no_public_insertion_authorization_method_is_exposed_on_audit_write_classes(): void
    {
        $forbiddenMethods = [
            'authorizeInsertion',
            'createThroughAuditLogger',
            'isInsertionAuthorized',
            'withAuthorizedInsertion',
            'allowInsert',
            'enableInsertion',
        ];

        foreach ([
            AuditActivity::class,
            AuditActivityBuilder::class,
            AuditQueryBuilder::class,
        ] as $class) {
            foreach ($forbiddenMethods as $method) {
                $this->assertFalse(
                    method_exists($class, $method),
                    "La méthode publique {$class}::{$method} ne doit pas exister.",
                );
            }
        }
    }

    public function test_direct_eloquent_creation_remains_refused(): void
    {
        $attributes = $this->validActivityAttributes();

        $this->assertInsertionRejected(fn () => AuditActivity::create($attributes));
        $this->assertInsertionRejected(fn () => AuditActivity::query()->create($attributes));
        $this->assertInsertionRejected(fn () => AuditActivity::query()->insertGetId($attributes));
        $this->assertInsertionRejected(fn () => AuditActivity::query()->insert($attributes));
        $this->assertInsertionRejected(fn () => AuditActivity::query()->insertOrIgnore($attributes));
        $this->assertInsertionRejected(function () use ($attributes): void {
            $activity = new AuditActivity;
            $activity->forceFill($attributes);
            $activity->save();
        });

        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_dynamic_container_resolution_cannot_open_a_write_capacity(): void
    {
        $reflection = new ReflectionClass(AuditWriteScope::class);

        $this->assertTrue($reflection->isFinal());
        $this->assertFalse($reflection->isInstantiable());
        $this->assertSame([], $reflection->getMethods(ReflectionMethod::IS_PUBLIC));
        $this->assertFalse(method_exists(AuditWriteScope::class, 'run'));
        $this->assertFalse($this->app->bound(AuditWriteScope::class));

        $caught = null;

        try {
            $this->app->make(AuditWriteScope::class);

            $this->fail('AuditWriteScope ne doit pas pouvoir être résolu par le conteneur.');
        } catch (BindingResolutionException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(BindingResolutionException::class, $caught);

        $attributes = $this->validActivityAttributes();

        $this->assertInsertionRejected(function () use ($attributes): void {
            $activity = new AuditActivity;
            $activity->forceFill($attributes);
            $activity->save();
        });

        $this->assertDatabaseCount('activity_log', 0);

        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
        ));

        $this->assertDatabaseCount('activity_log', 1);
    }

    public function test_direct_custom_query_builder_insertion_is_refused(): void
    {
        $attributes = $this->validActivityAttributes();
        $queryBuilder = AuditActivity::query()->getQuery();

        $this->assertInstanceOf(AuditQueryBuilder::class, $queryBuilder);
        $this->assertInsertionRejected(fn () => $queryBuilder->insert($attributes));
        $this->assertInsertionRejected(fn () => $queryBuilder->insertGetId($attributes));
        $this->assertInsertionRejected(fn () => $queryBuilder->insertOrIgnore($attributes));
        $this->assertInsertionRejected(fn () => AuditActivity::query()->toBase()->insertGetId($attributes));

        $this->assertDatabaseCount('activity_log', 0);

        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
        ));

        $this->assertDatabaseCount('activity_log', 1);
    }

    public function test_another_activity_instance_cannot_use_an_active_authorization(): void
    {
        $attempted = false;
        $caught = null;
        $eventName = 'eloquent.creating: '.AuditActivity::class;
        $attributes = $this->validActivityAttributes();

        Event::listen($eventName, function (AuditActivity $activity) use (&$attempted, &$caught, $attributes): void {
            if ($attempted) {
                return;
            }

            $attempted = true;
            $other = new AuditActivity;
            $other->forceFill($attributes);

            try {
                $other->save();
            } catch (LogicException $exception) {
                $caught = $exception;
            }
        });

        try {
            $this->logger()->record(new AuditEventData(
                action: 'user.created',
                actorType: AuditActorType::System,
            ));
        } finally {
            Event::forget($eventName);
        }

        $this->assertTrue($attempted);
        $this->assertInstanceOf(LogicException::class, $caught);
        $this->assertStringContainsString('AuditLogger', $caught->getMessage());
        $this->assertDatabaseCount('activity_log', 1);
    }

    public function test_second_insertion_is_refused_during_the_same_capacity(): void
    {
        $attempted = false;
        $caught = null;
        $eventName = 'eloquent.created: '.AuditActivity::class;
        $attributes = $this->validActivityAttributes();

        Event::listen($eventName, function () use (&$attempted, &$caught, $attributes): void {
            if ($attempted) {
                return;
            }

            $attempted = true;

            try {
                AuditActivity::query()->insertGetId($attributes);
            } catch (LogicException $exception) {
                $caught = $exception;
            }
        });

        try {
            $this->logger()->record(new AuditEventData(
                action: 'user.created',
                actorType: AuditActorType::System,
            ));
        } finally {
            Event::forget($eventName);
        }

        $this->assertTrue($attempted);
        $this->assertInstanceOf(LogicException::class, $caught);
        $this->assertStringContainsString('Audit', $caught->getMessage());
        $this->assertDatabaseCount('activity_log', 1);

        $this->logger()->record(new AuditEventData(
            action: 'user.updated',
            actorType: AuditActorType::System,
        ));

        $this->assertDatabaseCount('activity_log', 2);
    }

    public function test_nested_write_capacity_opening_is_refused(): void
    {
        $attempted = false;
        $caught = null;
        $eventName = 'eloquent.creating: '.AuditActivity::class;

        Event::listen($eventName, function () use (&$attempted, &$caught): void {
            if ($attempted) {
                return;
            }

            $attempted = true;

            try {
                $this->logger()->record(new AuditEventData(
                    action: 'user.nested',
                    actorType: AuditActorType::System,
                ));
            } catch (LogicException $exception) {
                $caught = $exception;
            }
        });

        try {
            $this->logger()->record(new AuditEventData(
                action: 'user.created',
                actorType: AuditActorType::System,
            ));
        } finally {
            Event::forget($eventName);
        }

        $this->assertTrue($attempted);
        $this->assertInstanceOf(LogicException::class, $caught);
        $this->assertStringContainsString('imbriquées', $caught->getMessage());
        $this->assertDatabaseCount('activity_log', 1);
        $this->assertDatabaseHas('activity_log', ['description' => 'user.created']);
        $this->assertDatabaseMissing('activity_log', ['description' => 'user.nested']);
    }

    public function test_exception_thrown_during_insertion_leaves_no_active_authorization(): void
    {
        $caught = null;
        $eventName = 'eloquent.creating: '.AuditActivity::class;
        $attributes = $this->validActivityAttributes();

        Event::listen($eventName, function (): never {
            throw new RuntimeException('Simulated insertion exception');
        });

        try {
            try {
                $this->logger()->record(new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                ));

                $this->fail('L’exception d’insertion doit être propagée.');
            } catch (RuntimeException $exception) {
                $caught = $exception;
            }
        } finally {
            Event::forget($eventName);
        }

        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertSame('Simulated insertion exception', $caught->getMessage());
        $this->assertDatabaseCount('activity_log', 0);

        $this->assertInsertionRejected(function () use ($attributes): void {
            $activity = new AuditActivity;
            $activity->forceFill($attributes);
            $activity->save();
        });
        $this->assertInsertionRejected(fn () => AuditActivity::query()->insertGetId($attributes));

        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
        ));

        $this->assertDatabaseCount('activity_log', 1);
    }

    public function test_audit_logger_insertion_works(): void
    {
        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
        ));

        $this->assertDatabaseCount('activity_log', 1);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'user.created',
            'log_name' => 'audit',
        ]);
    }

    public function test_exception_during_insertion_leaves_no_residual_authorization(): void
    {
        $eventUuid = (string) Str::uuid();

        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
            eventUuid: $eventUuid,
        ));

        $exception = null;

        try {
            $this->logger()->record(new AuditEventData(
                action: 'user.updated',
                actorType: AuditActorType::System,
                eventUuid: $eventUuid,
            ));
        } catch (QueryException $caught) {
            $exception = $caught;
        }

        $this->assertInstanceOf(QueryException::class, $exception);
        $this->assertDatabaseCount('activity_log', 1);

        $attributes = $this->validActivityAttributes();

        $this->assertInsertionRejected(function () use ($attributes): void {
            $activity = new AuditActivity;
            $activity->forceFill($attributes);
            $activity->save();
        });
        $this->assertInsertionRejected(fn () => AuditActivity::query()->insertGetId($attributes));

        $this->logger()->record(new AuditEventData(
            action: 'user.deleted',
            actorType: AuditActorType::System,
        ));

        $this->assertDatabaseCount('activity_log', 2);
    }

    public function test_second_operation_cannot_profit_from_a_previous_authorization(): void
    {
        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
        ));

        $attributes = $this->validActivityAttributes();

        $this->assertInsertionRejected(function () use ($attributes): void {
            $activity = new AuditActivity;
            $activity->forceFill($attributes);
            $activity->save();
        });
        $this->assertInsertionRejected(fn () => AuditActivity::create($attributes));
        $this->assertInsertionRejected(fn () => AuditActivity::query()->insertGetId($attributes));

        $this->assertDatabaseCount('activity_log', 1);

        $this->logger()->record(new AuditEventData(
            action: 'user.updated',
            actorType: AuditActorType::System,
        ));

        $this->assertDatabaseCount('activity_log', 2);
    }

    public function test_spatie_activity_model_cannot_create_an_event_directly(): void
    {
        $attributes = $this->validActivityAttributes();

        try {
            Activity::create($attributes);

            $this->fail('Le modèle Spatie Activity natif doit être bloqué en écriture.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Spatie', $exception->getMessage());
        }

        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_spatie_activity_query_builder_insert_update_and_delete_are_refused_without_side_effect(): void
    {
        $attributes = $this->validActivityAttributes();

        $this->assertInsertionRejected(fn () => Activity::query()->insert([$attributes]));
        $this->assertInsertionRejected(fn () => Activity::query()->toBase()->insert([$attributes]));
        $this->assertInsertionRejected(fn () => Activity::query()->getQuery()->insert([$attributes]));
        $this->assertInsertionRejected(fn () => Activity::query()->insertGetId($attributes));
        $this->assertInsertionRejected(fn () => DB::table('activity_log')->insert([$attributes]));
        $this->assertDatabaseCount('activity_log', 0);

        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
        ));

        $this->assertDatabaseCount('activity_log', 1);

        $this->assertInsertionRejected(fn () => Activity::query()->update(['description' => 'user.tampered']));
        $this->assertInsertionRejected(fn () => Activity::query()->toBase()->update(['description' => 'base.tampered']));
        $this->assertInsertionRejected(fn () => Activity::query()->getQuery()->update(['description' => 'query.tampered']));
        $this->assertInsertionRejected(fn () => Activity::query()->delete());
        $this->assertInsertionRejected(fn () => Activity::query()->toBase()->delete());
        $this->assertInsertionRejected(fn () => Activity::query()->getQuery()->delete());
        $this->assertInsertionRejected(fn () => Activity::query()->truncate());
        $this->assertInsertionRejected(fn () => DB::table('activity_log')->update(['description' => 'table.tampered']));
        $this->assertInsertionRejected(fn () => DB::table('activity_log')->delete());

        $this->assertDatabaseCount('activity_log', 1);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'user.created',
            'log_name' => 'audit',
        ]);
    }

    public function test_spatie_activity_model_instance_cannot_be_updated_or_deleted(): void
    {
        $this->logger()->record(new AuditEventData(
            action: 'user.created',
            actorType: AuditActorType::System,
        ));

        $baseModel = Activity::query()->firstOrFail();
        $baseModel->description = 'user.tampered';

        try {
            $baseModel->save();

            $this->fail('Le modèle Spatie natif ne doit pas pouvoir modifier un événement.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Spatie', $exception->getMessage());
        }

        try {
            $baseModel->delete();

            $this->fail('Le modèle Spatie natif ne doit pas pouvoir supprimer un événement.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Spatie', $exception->getMessage());
        }

        $this->assertDatabaseCount('activity_log', 1);
        $this->assertDatabaseHas('activity_log', ['description' => 'user.created']);
    }

    public function test_spatie_activity_helper_cannot_log_an_event(): void
    {
        try {
            activity()->log('user.created');

            $this->fail('Le helper activity() de Spatie ne doit pas pouvoir écrire.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('désactivée', $exception->getMessage());
        }

        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_dangerous_activitylog_configurations_are_refused(): void
    {
        $dangerousConfigurations = [
            'modèle Spatie natif' => ['activitylog.activity_model', Activity::class],
            'buffer activé' => ['activitylog.buffer.enabled', true],
            'action log_activity native' => ['activitylog.actions.log_activity', LogActivityAction::class],
            'action clean_log native' => ['activitylog.actions.clean_log', CleanActivityLogAction::class],
        ];

        foreach ($dangerousConfigurations as $label => [$key, $value]) {
            $previous = config($key);
            config()->set($key, $value);

            try {
                $this->logger()->record(new AuditEventData(
                    action: 'user.created',
                    actorType: AuditActorType::System,
                ));

                $this->fail("La configuration dangereuse ({$label}) doit être refusée.");
            } catch (AuditConfigurationException $exception) {
                $this->assertStringContainsString('Configuration Audit dangereuse', $exception->getMessage());
            } finally {
                config()->set($key, $previous);
            }
        }

        $this->assertDatabaseCount('activity_log', 0);
    }
}
