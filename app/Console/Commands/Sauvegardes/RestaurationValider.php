<?php

namespace App\Console\Commands\Sauvegardes;

use App\Models\RestaurationDemande;
use App\Sauvegardes\RestaurationBase;
use Illuminate\Console\Command;

class RestaurationValider extends Command
{
    protected $signature = 'gestok:restauration:valider {demande : Identifiant (ULID) de la demande} {--reconstituer-declencheurs : Tenir compte de la reconstitution explicite des déclencheurs}';

    protected $description = 'Contrôles préalables d’une restauration, sans aucune écriture';

    public function handle(RestaurationBase $restauration): int
    {
        $d = RestaurationDemande::where('ulid', strtolower((string) $this->argument('demande')))->first();
        if ($d === null) {
            $this->error('Demande introuvable.');

            return self::INVALID;
        }
        $controles = $restauration->valider($d, (bool) $this->option('reconstituer-declencheurs'));
        foreach ($controles as $c) {
            $this->line(($c['conforme'] ? '[OK] ' : '[REFUS] ').$c['controle'].(isset($c['detail']) ? ' — '.$c['detail'] : ''));
        }
        $ok = ! in_array(false, array_column($controles, 'conforme'), true);
        $ok ? $this->info('Restauration exécutable vers '.$d->base_cible.'.') : $this->error('Restauration impossible en l’état.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
