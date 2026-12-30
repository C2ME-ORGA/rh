<?php

namespace App\Support\Filament\Auth;

use App\Support\Filament\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset as BaseRequestPasswordReset;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Notifications\Notification;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Timebox;
use LogicException;
use SensitiveParameter;

final class RequestPasswordReset extends BaseRequestPasswordReset
{
    public function request(): void
    {
        try {
            $this->rateLimit(2);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)->send();

            return;
        }

        $data = $this->form->getState();
        $broker = Password::broker(Filament::getAuthPasswordBroker());
        $credentials = $this->getCredentialsFromFormData($data);
        $user = ($broker instanceof PasswordBroker) ? $broker->getUser($credentials) : null;
        $canAccessPanel = (! ($user instanceof FilamentUser)) || $user->canAccessPanel(Filament::getCurrentOrDefaultPanel());

        app(Timebox::class)->call(function () use ($broker, $credentials, $canAccessPanel): void {
            if (! $canAccessPanel) {
                return;
            }

            $isTokenCreated = false;

            try {
                $broker->sendResetLink($credentials, function (CanResetPassword $user, #[SensitiveParameter] string $token) use (&$isTokenCreated): void {
                    $isTokenCreated = true;

                    if (
                        ($user instanceof FilamentUser) &&
                        (! $user->canAccessPanel(Filament::getCurrentOrDefaultPanel()))
                    ) {
                        return;
                    }

                    if (! method_exists($user, 'notify')) {
                        $userClass = $user::class;

                        throw new LogicException("Model [{$userClass}] does not have a [notify()] method.");
                    }

                    $notification = app(ResetPasswordNotification::class, ['token' => $token]);
                    $notification->url = $this->trustedResetUrl($token, $user);

                    $user->notify($notification);

                    if (class_exists(PasswordResetLinkSent::class)) {
                        event(new PasswordResetLinkSent($user));
                    }
                });
            } catch (QueryException $exception) {
                $isUniqueConstraintViolation = ($exception instanceof UniqueConstraintViolationException)
                    || str_contains($exception->getMessage(), 'Cannot insert duplicate key in object');

                if ($isTokenCreated || (! $isUniqueConstraintViolation)) {
                    throw $exception;
                }
            }
        }, (int) config('auth.timebox_duration', 200_000));

        $this->getSentNotification(Password::RESET_LINK_SENT)->send();

        $this->form->fill();
    }

    protected function getRateLimitedNotification(TooManyRequestsException $exception): Notification
    {
        return Notification::make()
            ->title('Trop de tentatives')
            ->body(sprintf(
                'Merci de réessayer dans %d secondes.',
                max(1, $exception->secondsUntilAvailable),
            ))
            ->danger();
    }

    protected function getSentNotification(string $status): Notification
    {
        return Notification::make()
            ->title('Demande de réinitialisation envoyée')
            ->body('Si un compte correspond à cette adresse e-mail, un lien de réinitialisation vous a été envoyé. Pensez à vérifier vos courriers indésirables.')
            ->success();
    }

    private function trustedResetUrl(string $token, CanResetPassword $user): string
    {
        $trustedRoot = rtrim((string) config('app.url'), '/');

        if ($trustedRoot === '') {
            throw new LogicException('L’URL de l’application doit être configurée pour générer un lien de réinitialisation fiable.');
        }

        $panel = Filament::getCurrentOrDefaultPanel();

        if ($panel === null) {
            throw new LogicException('Aucun panneau Filament actif ne permet de générer le lien de réinitialisation.');
        }

        $trustedGenerator = clone app(UrlGenerator::class);
        $trustedGenerator->forceRootUrl($trustedRoot);
        $trustedGenerator->setRequest(Request::create($trustedRoot));

        return $trustedGenerator->signedRoute(
            $panel->generateRouteName('auth.password-reset.reset'),
            [
                'email' => $user->getEmailForPasswordReset(),
                'token' => $token,
            ],
        );
    }
}
