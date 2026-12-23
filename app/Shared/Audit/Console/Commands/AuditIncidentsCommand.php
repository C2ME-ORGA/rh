<?php

namespace App\Shared\Audit\Console\Commands;

use Illuminate\Console\Command;

final class AuditIncidentsCommand extends Command
{
    protected $signature = 'audit:incidents';

    protected $description = 'Affiche les limites de consultation des incidents techniques Audit';

    public function handle(): int
    {
        $store = trim((string) config('audit.alerts.dedup_store', 'redis'));

        $this->warn('Limitation : aucun historique persistant des incidents techniques n’est disponible.');
        $this->line('Le système d’alertes n’enregistre jamais ses incidents dans activity_log et ne maintient aucune table d’historique.');
        $this->line("Les états de déduplication du store « {$store} » sont éphémères, sans index de consultation fiable, et ne constituent pas un historique des incidents.");
        $this->line('Aucun incident technique fiable ne peut donc être affiché par cette commande.');

        return self::SUCCESS;
    }
}
