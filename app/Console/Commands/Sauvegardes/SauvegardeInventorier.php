<?php

namespace App\Console\Commands\Sauvegardes;

use App\Sauvegardes\InventaireSauvegardes;
use App\Sauvegardes\SauvegardeException;
use Illuminate\Console\Command;

class SauvegardeInventorier extends Command
{
    protected $signature = 'gestok:sauvegarde:inventorier {--appliquer : Mettre à jour le catalogue (par défaut : simulation)}';

    protected $description = 'Rapproche le catalogue des manifestes présents dans le stockage (reconstruction du catalogue)';

    public function handle(InventaireSauvegardes $inventaire): int
    {
        try {
            $r = $this->option('appliquer') ? $inventaire->appliquer() : $inventaire->analyser();
        } catch (SauvegardeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach ($r['ajouts'] as $m) {
            $this->line('À ajouter au catalogue (protégée, à vérifier) : '.$m['identifiant']);
        }
        foreach ($r['absentes'] as $s) {
            $this->line('Archive absente du stockage : '.$s->ulid);
        }
        foreach ($r['retrouvees'] as $s) {
            $this->line('Archive retrouvée (à vérifier) : '.$s->ulid);
        }
        foreach ($r['ignores'] as $i) {
            $this->warn('Ignoré : '.$i['fichier'].' — '.$i['raison']);
        }
        $total = count($r['ajouts']) + count($r['absentes']) + count($r['retrouvees']);
        $this->info($this->option('appliquer') ? "Catalogue mis à jour ({$total} changement(s))." : "Simulation : {$total} changement(s). Relancer avec --appliquer.");

        return $r['ignores'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
