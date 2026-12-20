<?php

namespace App\Console\Commands\Sauvegardes;

use App\Sauvegardes\RetentionSauvegardes;
use App\Sauvegardes\SauvegardeException;
use Illuminate\Console\Command;

class SauvegardePurger extends Command
{
    protected $signature = 'gestok:sauvegarde:purger {--appliquer : Supprimer réellement (par défaut : simulation, rien n’est supprimé)}';

    protected $description = 'Applique la politique de rétention (simulation par défaut)';

    public function handle(RetentionSauvegardes $retention): int
    {
        $appliquer = (bool) $this->option('appliquer');
        try {
            $liste = $retention->purger($appliquer);
        } catch (SauvegardeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($liste === []) {
            $this->info('Aucune sauvegarde à purger.');

            return self::SUCCESS;
        }
        foreach ($liste as $c) {
            $this->line(($appliquer ? 'Supprimée : ' : 'Serait supprimée : ').$c['sauvegarde']->ulid.' — '.$c['raison']);
        }
        $this->info($appliquer ? count($liste).' sauvegarde(s) supprimée(s).' : 'Simulation : '.count($liste).' sauvegarde(s). Relancer avec --appliquer pour supprimer.');

        return self::SUCCESS;
    }
}
