<?php

namespace Tests\Feature\Architecture;

use App\Support\Filament\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use App\Support\Filament\Auth\RequestPasswordReset;
use App\Support\Filament\Auth\ResetPassword;
use Filament\Auth\Notifications\ResetPassword as FilamentResetPasswordNotification;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset as FilamentRequestPasswordReset;
use Filament\Auth\Pages\PasswordReset\ResetPassword as FilamentResetPassword;
use Illuminate\Auth\Notifications\ResetPassword as LaravelResetPasswordNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Tests\Support\Architecture\PhpReferenceExtractor;
use Tests\TestCase;

class AuthenticationPasswordRecoveryArchitectureTest extends TestCase
{
    public function test_password_recovery_pages_extend_native_filament_pages(): void
    {
        $requestPage = new ReflectionClass(RequestPasswordReset::class);
        $resetPage = new ReflectionClass(ResetPassword::class);

        $this->assertTrue($requestPage->isFinal());
        $this->assertTrue($resetPage->isFinal());
        $this->assertTrue($requestPage->isSubclassOf(FilamentRequestPasswordReset::class));
        $this->assertTrue($resetPage->isSubclassOf(FilamentResetPassword::class));
    }

    public function test_password_reset_notification_extends_the_native_laravel_and_filament_notification(): void
    {
        $notification = new ReflectionClass(ResetPasswordNotification::class);

        $this->assertTrue($notification->isFinal());
        $this->assertTrue($notification->isSubclassOf(FilamentResetPasswordNotification::class));
        $this->assertTrue($notification->isSubclassOf(LaravelResetPasswordNotification::class));
        $this->assertContains(ShouldQueue::class, class_implements(ResetPasswordNotification::class));
    }

    public function test_password_recovery_pages_do_not_duplicate_token_generation_or_password_hashing(): void
    {
        $forbiddenSnippets = [
            'hash_hmac(',
            'Str::random(',
            'Hash::make(',
            'remember_token',
            'password_reset_tokens',
            'bcrypt(',
        ];

        foreach ([RequestPasswordReset::class, ResetPassword::class] as $class) {
            $path = (new ReflectionClass($class))->getFileName();
            $this->assertIsString($path);

            $contents = file_get_contents($path);
            $this->assertIsString($contents);

            foreach ($forbiddenSnippets as $snippet) {
                $this->assertStringNotContainsString(
                    $snippet,
                    $contents,
                    "La page {$class} ne doit pas réimplémenter le mécanisme natif ({$snippet}).",
                );
            }
        }

        $requestContents = file_get_contents((new ReflectionClass(RequestPasswordReset::class))->getFileName() ?: '');
        $resetContents = file_get_contents((new ReflectionClass(ResetPassword::class))->getFileName() ?: '');

        $this->assertIsString($requestContents);
        $this->assertIsString($resetContents);
        $this->assertStringContainsString('Password::broker(', $requestContents);
        $this->assertStringContainsString('sendResetLink(', $requestContents);
        $this->assertStringContainsString('signedRoute(', $requestContents);
        $this->assertStringContainsString('parent::resetPassword(', $resetContents);
    }

    public function test_no_custom_password_broker_or_token_repository_is_implemented(): void
    {
        $files = Finder::create()
            ->files()
            ->in(app_path())
            ->name('*.php');

        foreach ($files as $file) {
            $contents = file_get_contents($file->getRealPath() ?: $file->getPathname());
            $this->assertIsString($contents);

            foreach ([
                'TokenRepositoryInterface',
                'extends PasswordBroker',
                'DatabaseTokenRepository',
            ] as $forbiddenSnippet) {
                $this->assertStringNotContainsString(
                    $forbiddenSnippet,
                    $contents,
                    "Aucun broker ou dépôt de jetons personnalisé ne doit être implémenté ({$file->getRelativePathname()}).",
                );
            }
        }
    }

    public function test_password_recovery_code_does_not_reference_business_domains_or_authorization_internals(): void
    {
        $extractor = new PhpReferenceExtractor;
        $path = app_path('Support/Filament/Auth');

        foreach ([
            'App\\Domains',
            'App\\Shared\\Authorization\\Services',
            'App\\Shared\\Authorization\\Models',
            'App\\Shared\\Authorization\\Policies',
            'App\\Shared\\Authorization\\Providers',
            'Spatie\\Activitylog',
        ] as $prefix) {
            $this->assertSame(
                [],
                $extractor->referencesInDirectory($path, $prefix),
                "Le parcours Filament de récupération ne doit pas dépendre de {$prefix}.",
            );
        }
    }

    public function test_audit_authentication_listener_only_uses_public_audit_contracts_for_password_reset(): void
    {
        $extractor = new PhpReferenceExtractor;
        $listenerPath = app_path('Listeners/AuditAuthenticationListener.php');

        foreach ([
            'App\\Shared\\Audit\\Services',
            'App\\Shared\\Audit\\Models',
            'App\\Shared\\Audit\\Database',
            'App\\Shared\\Audit\\Policies',
            'App\\Shared\\Audit\\Filament',
            'App\\Shared\\Audit\\Actions',
            'App\\Shared\\Audit\\Support',
            'App\\Shared\\Audit\\Exceptions',
            'App\\Shared\\Audit\\Http',
            'App\\Shared\\Audit\\Providers',
            'App\\Shared\\Audit\\Backup',
            'App\\Shared\\Audit\\Alerts',
            'App\\Shared\\Audit\\Console',
            'Spatie\\Activitylog',
        ] as $prefix) {
            $this->assertSame(
                [],
                $extractor->referencesInFile($listenerPath, $prefix),
                "Le listener d’authentification ne doit pas référencer le namespace interne {$prefix}.",
            );
        }
    }

    public function test_authentication_shared_public_surface_remains_minimal(): void
    {
        $contracts = array_map(
            static fn (\SplFileInfo $file): string => $file->getFilename(),
            iterator_to_array(Finder::create()->files()->in(app_path('Shared/Authentication/Contracts'))->name('*.php')),
        );
        sort($contracts);

        $data = array_map(
            static fn (\SplFileInfo $file): string => $file->getFilename(),
            iterator_to_array(Finder::create()->files()->in(app_path('Shared/Authentication/Data'))->name('*.php')),
        );
        sort($data);

        $this->assertSame(['IdentityReader.php'], $contracts);
        $this->assertSame(['IdentityData.php'], $data);
    }
}
