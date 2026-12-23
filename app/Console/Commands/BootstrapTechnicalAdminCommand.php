<?php

namespace App\Console\Commands;

use App\Shared\Authorization\Enums\SystemRole;
use App\Shared\Authorization\Exceptions\AuthorizationMutationException;
use App\Shared\Authorization\Services\BootstrapTechnicalAdminService;
use Illuminate\Console\Command;
use Throwable;

final class BootstrapTechnicalAdminCommand extends Command
{
    protected $signature = 'authorization:bootstrap-technical-admin
                            {email : Adresse e-mail de l’utilisateur existant à promouvoir}';

    protected $description = 'Initialise le premier Administrateur technique de l’application';

    public function handle(BootstrapTechnicalAdminService $service): int
    {
        if (PHP_SAPI !== 'cli') {
            $this->error('Cette commande est réservée à l’interface en ligne de commande.');

            return self::FAILURE;
        }

        if (! $this->input->isInteractive()) {
            $this->error('La confirmation interactive est obligatoire pour cette commande.');

            return self::FAILURE;
        }

        $email = trim((string) $this->argument('email'));

        if ($email === '') {
            $this->error('L’adresse e-mail de l’utilisateur est obligatoire.');

            return self::FAILURE;
        }

        $confirmed = $this->confirm(
            sprintf(
                'Confirmer l’attribution exclusive du profil %s à %s ?',
                SystemRole::TechnicalAdmin->value,
                $email,
            ),
            false,
        );

        if (! $confirmed) {
            $this->warn('Initialisation annulée.');

            return self::FAILURE;
        }

        try {
            $user = $service->bootstrap($email);
        } catch (AuthorizationMutationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable) {
            $this->error('L’initialisation de l’administrateur technique a échoué.');

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Le profil %s a été attribué à %s.',
            SystemRole::TechnicalAdmin->value,
            $user->email,
        ));

        return self::SUCCESS;
    }
}
