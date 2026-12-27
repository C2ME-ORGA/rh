<?php

namespace App\Shared\Audit\Console\Commands;

use App\Shared\Audit\Alerts\AuditAlertTester;
use Illuminate\Console\Command;

final class AuditAlertTestCommand extends Command
{
    protected $signature = 'audit:alert-test
                            {--force : Envoie sans demande de confirmation interactive}';

    protected $description = 'Teste explicitement le circuit d’envoi des alertes Audit';

    public function handle(AuditAlertTester $tester): int
    {
        $incident = $tester->incident();
        $resolution = $tester->resolveRecipients();
        $recipients = $resolution['recipients'];

        $this->line('Incident de test : '.$incident->code->value);
        $this->line('Gravité : '.$incident->severity->label());

        if ($recipients === []) {
            $this->error('Aucun destinataire d’alerte disponible.');

            return self::FAILURE;
        }

        $source = match ($resolution['source']) {
            'technical_admin' => 'technical_admin',
            'fallback' => 'secours .env',
            default => $resolution['source'],
        };

        $this->line('Source des destinataires : '.$source);
        $this->line('Destinataires :');

        foreach ($recipients as $recipient) {
            $this->line(' - '.$recipient);
        }

        if (! (bool) $this->option('force')) {
            if (! $this->input->isInteractive()) {
                $this->error('Confirmation requise. Utilisez --force pour une exécution non interactive.');

                return self::FAILURE;
            }

            if (! $this->confirm('Confirmer l’envoi du test d’alerte Audit aux destinataires affichés ?', false)) {
                $this->warn('Test d’alerte annulé.');

                return self::FAILURE;
            }
        }

        $result = $tester->send($incident, $recipients);

        if ($result['failed'] !== []) {
            $this->error(sprintf(
                'Échec du test d’alerte : %d envoi(s) réussi(s), %d échec(s).',
                count($result['sent']),
                count($result['failed']),
            ));

            foreach ($result['failed'] as $recipient) {
                $this->line(' - '.$recipient.' : échec ('.($result['errors'][$recipient] ?? 'Erreur').')');
            }

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Test d’alerte envoyé avec succès à %d destinataire(s).',
            count($result['sent']),
        ));

        return self::SUCCESS;
    }
}
