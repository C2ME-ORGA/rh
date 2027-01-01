<?php

namespace Tests\Feature\Architecture;

use App\Shared\Notifications\Contracts\NotificationDispatcher;
use App\Shared\Notifications\Data\NotificationRequestData;
use App\Shared\Notifications\Data\NotificationRequestResultData;
use App\Shared\Notifications\Enums\NotificationChannel;
use App\Shared\Notifications\Jobs\SendNotificationDistribution;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\Finder\Finder;
use Tests\Support\Architecture\PhpReferenceExtractor;
use Tests\TestCase;

class NotificationIsolationTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function publicDirectories(): array
    {
        return array_map(
            static fn (string $directory): string => app_path('Shared/Notifications/'.$directory),
            ['Contracts', 'Data', 'Enums', 'Exceptions'],
        );
    }

    public function test_public_namespaces_do_not_reference_laravel_internals_or_other_shared_services(): void
    {
        $extractor = new PhpReferenceExtractor;

        $forbiddenPrefixes = [
            'Illuminate',
            'App\\Models',
            'App\\Domains',
            'App\\Shared\\Audit',
            'App\\Shared\\Authentication',
            'App\\Shared\\Authorization',
            'App\\Shared\\Notifications\\Services',
            'App\\Shared\\Notifications\\Support',
            'App\\Shared\\Notifications\\Providers',
            'App\\Shared\\Notifications\\Jobs',
            'App\\Shared\\Notifications\\Models',
            'App\\Shared\\Notifications\\Channels',
        ];

        foreach ($this->publicDirectories() as $path) {
            foreach ($forbiddenPrefixes as $prefix) {
                $references = $extractor->referencesInDirectory($path, $prefix);

                $this->assertSame(
                    [],
                    $references,
                    "Le namespace public {$path} ne doit pas référencer {$prefix}.",
                );
            }
        }
    }

    public function test_notification_dispatcher_is_the_only_public_contract_and_is_laravel_neutral(): void
    {
        $files = glob(app_path('Shared/Notifications/Contracts/*.php'));

        $this->assertIsArray($files);
        $this->assertSame(['NotificationDispatcher.php'], array_map('basename', $files));

        $reflection = new ReflectionClass(NotificationDispatcher::class);
        $this->assertTrue($reflection->isInterface());
        $this->assertTrue($reflection->isFinal() === false);

        $methods = $reflection->getMethods();
        $this->assertCount(1, $methods);
        $this->assertSame('dispatch', $methods[0]->getName());
        $this->assertTrue($methods[0]->isPublic());
        $this->assertCount(1, $methods[0]->getParameters());

        $parameterType = $methods[0]->getParameters()[0]->getType();
        $this->assertInstanceOf(ReflectionNamedType::class, $parameterType);
        $this->assertSame(NotificationRequestData::class, $parameterType->getName());

        $returnType = $methods[0]->getReturnType();
        $this->assertInstanceOf(ReflectionNamedType::class, $returnType);
        $this->assertSame(NotificationRequestResultData::class, $returnType->getName());

        $references = (new PhpReferenceExtractor)->referencesInFile(
            app_path('Shared/Notifications/Contracts/NotificationDispatcher.php'),
            'Illuminate',
        );
        $this->assertSame([], $references);
    }

    public function test_public_dtos_are_final_readonly_and_laravel_free(): void
    {
        $extractor = new PhpReferenceExtractor;
        $files = Finder::create()
            ->files()
            ->in(app_path('Shared/Notifications/Data'))
            ->name('*.php')
            ->sortByName();

        $this->assertGreaterThan(0, $files->count());

        foreach ($files as $file) {
            $path = $file->getRealPath() ?: $file->getPathname();
            $shortName = $file->getFilenameWithoutExtension();
            $class = 'App\\Shared\\Notifications\\Data\\'.$shortName;

            $this->assertStringEndsWith('Data', $shortName);
            $this->assertTrue(class_exists($class), "DTO introuvable : {$class}");

            $reflection = new ReflectionClass($class);
            $this->assertTrue($reflection->isFinal(), "{$class} doit être final.");
            $this->assertTrue($reflection->isReadOnly(), "{$class} doit être readonly.");

            foreach ($reflection->getProperties() as $property) {
                $this->assertTrue(
                    $property->isReadOnly(),
                    $class.'::$'.$property->getName().' doit être readonly.',
                );
            }

            $this->assertSame(
                [],
                $extractor->referencesInFile($path, 'Illuminate'),
                "{$class} ne doit pas dépendre de Laravel.",
            );
            $this->assertSame(
                [],
                $extractor->referencesInFile($path, 'App\\Models'),
                "{$class} ne doit pas dépendre d'un modèle.",
            );
        }
    }

    public function test_notifications_domain_does_not_depend_on_business_domains_or_other_shared_services(): void
    {
        $extractor = new PhpReferenceExtractor;
        $path = app_path('Shared/Notifications');

        foreach ([
            'App\\Domains',
            'App\\Shared\\Audit',
            'App\\Shared\\Authentication',
            'App\\Shared\\Authorization',
        ] as $prefix) {
            $this->assertSame(
                [],
                $extractor->referencesInDirectory($path, $prefix),
                "Notifications ne doit pas dépendre de {$prefix}.",
            );
        }
    }

    public function test_other_shared_services_do_not_depend_on_notifications_and_domains_only_use_public_namespaces(): void
    {
        $extractor = new PhpReferenceExtractor;

        foreach ([
            app_path('Shared/Audit'),
            app_path('Shared/Authentication'),
            app_path('Shared/Authorization'),
        ] as $path) {
            $this->assertSame(
                [],
                $extractor->referencesInDirectory($path, 'App\\Shared\\Notifications'),
                "Aucun cycle ni couplage entrant vers Notifications n'est attendu dans {$path}.",
            );
        }

        $domainReferences = $extractor->referencesInDirectory(
            app_path('Domains'),
            'App\\Shared\\Notifications',
        );

        $internalReferences = array_values(array_filter(
            $domainReferences,
            static function (array $entry): bool {
                $relative = substr($entry['reference'], strlen('App\\Shared\\Notifications\\'));
                $namespace = explode('\\', $relative)[0] ?? '';

                return ! in_array($namespace, ['Contracts', 'Data', 'Enums', 'Exceptions'], true);
            },
        ));

        $this->assertSame(
            [],
            $internalReferences,
            'Les domaines ne doivent référencer que les namespaces publics de Notifications.',
        );
    }

    public function test_business_domains_do_not_depend_on_laravel_mail_notifications_or_internal_classes(): void
    {
        $extractor = new PhpReferenceExtractor;

        foreach ([
            'Illuminate\\Mail',
            'Illuminate\\Notifications',
            'Symfony\\Component\\Mailer',
            'Symfony\\Component\\Mime',
            'App\\Shared\\Notifications\\Channels',
            'App\\Shared\\Notifications\\Services',
            'App\\Shared\\Notifications\\Support',
            'App\\Shared\\Notifications\\Providers',
        ] as $forbiddenPrefix) {
            $references = $extractor->referencesInDirectory(
                app_path('Domains'),
                $forbiddenPrefix,
            );

            $this->assertSame(
                [],
                $references,
                "Les domaines ne doivent pas dépendre directement de {$forbiddenPrefix}.",
            );
        }
    }

    public function test_no_shared_service_depends_on_notifications_implementation_or_creates_a_cycle(): void
    {
        $extractor = new PhpReferenceExtractor;

        foreach ([
            app_path('Shared/Audit'),
            app_path('Shared/Authentication'),
            app_path('Shared/Authorization'),
        ] as $path) {
            $this->assertSame(
                [],
                $extractor->referencesInDirectory($path, 'App\\Shared\\Notifications'),
                "Aucun couplage entrant vers Notifications n'est attendu dans {$path}.",
            );
        }

        foreach ([
            'App\\Domains',
            'App\\Shared\\Audit',
            'App\\Shared\\Authentication',
            'App\\Shared\\Authorization',
        ] as $forbiddenPrefix) {
            $this->assertSame(
                [],
                $extractor->referencesInDirectory(
                    app_path('Shared/Notifications'),
                    $forbiddenPrefix,
                ),
                "Notifications ne doit pas dépendre de {$forbiddenPrefix}.",
            );
        }
    }

    public function test_technical_distribution_job_is_queued_after_commit(): void
    {
        $reflection = new ReflectionClass(SendNotificationDistribution::class);

        $this->assertContains(
            ShouldQueue::class,
            $reflection->getInterfaceNames(),
        );
        $this->assertContains(
            ShouldQueueAfterCommit::class,
            $reflection->getInterfaceNames(),
        );
    }

    public function test_public_channel_values_are_neutral_and_do_not_expose_laravel_channel_names(): void
    {
        $this->assertSame('internal', NotificationChannel::Internal->value);
        $this->assertSame('email', NotificationChannel::Email->value);

        $this->assertSame(
            ['internal', 'email'],
            array_map(
                static fn (NotificationChannel $channel): string => $channel->value,
                NotificationChannel::cases(),
            ),
        );
    }
}
