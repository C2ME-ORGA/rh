<?php

namespace App\Support\Filament\Auth;

use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\PasswordResetResponse;
use Filament\Auth\Pages\PasswordReset\ResetPassword as BaseResetPassword;
use Filament\Notifications\Notification;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final class ResetPassword extends BaseResetPassword
{
    #[Unexposed]
    public function mount(?string $email = null, #[SensitiveParameter] ?string $token = null): void
    {
        parent::mount($email, $token);

        $queryEmail = request()->query('email');
        $resolvedEmail = $email ?? (is_string($queryEmail) ? $queryEmail : null);

        $this->email = $resolvedEmail;

        $this->form->fill([
            'email' => $resolvedEmail,
        ]);
    }

    #[Exposed]
    public function resetPassword(): ?PasswordResetResponse
    {
        return DB::transaction(
            fn (): ?PasswordResetResponse => parent::resetPassword(),
        );
    }

    protected function getRateLimitedNotification(TooManyRequestsException $exception): Notification
    {
        return Notification::make()
            ->title('Trop de tentatives de réinitialisation')
            ->body(sprintf(
                'Merci de réessayer dans %d secondes.',
                max(1, $exception->secondsUntilAvailable),
            ))
            ->danger();
    }
}
