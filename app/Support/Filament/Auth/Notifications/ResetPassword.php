<?php

namespace App\Support\Filament\Auth\Notifications;

use Filament\Auth\Notifications\ResetPassword as BaseResetPasswordNotification;
use Illuminate\Notifications\Messages\MailMessage;

final class ResetPassword extends BaseResetPasswordNotification
{
    /**
     * @param  string  $url
     */
    protected function buildMailMessage($url): MailMessage
    {
        $expire = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);

        return (new MailMessage)
            ->theme('c2me')
            ->subject('Réinitialisation de votre mot de passe — RH C2ME')
            ->greeting('Bonjour,')
            ->line('Vous recevez cet e-mail car une demande de réinitialisation de mot de passe a été effectuée pour votre compte RH C2ME.')
            ->action('Réinitialiser mon mot de passe', $url)
            ->line("Ce lien de réinitialisation est valable pendant {$expire} minutes et ne peut être utilisé qu’une seule fois.")
            ->line('Si vous n’êtes pas à l’origine de cette demande, vous pouvez ignorer ce message : votre mot de passe restera inchangé.')
            ->salutation('L’équipe RH C2ME');
    }
}
