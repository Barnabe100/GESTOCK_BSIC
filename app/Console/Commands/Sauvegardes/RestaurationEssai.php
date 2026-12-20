<?php

namespace App\Console\Commands\Sauvegardes;

use App\Models\Restauration;
use App\Models\Sauvegarde;
use App\Sauvegardes\RestaurationBase;
use App\Sauvegardes\SauvegardeException;
use Illuminate\Console\Command;

class RestaurationEssai extends Command
{
    protected $signature = 'gestok:restauration:essai
        {sauvegarde : Identifiant (ULID) d’une sauvegarde vérifiée}
        {--appliquer : Exécuter réellement (par défaut : rien n’est fait)}
        {--conserver : Conserver la base d’essai (sinon supprimée après les contrôles)}
        {--reconstituer-declencheurs : Reconstituer les déclencheurs obligatoires sous le compte de restauration}';

    protected $description = 'Restauration d’essai dans une base jetable gestok_essai_*, contrôles, puis suppression';

    public function handle(RestaurationBase $restauration): int
    {
        $s = Sauvegarde::where('ulid', strtolower((string) $this->argument('sauvegarde')))->first();
        if ($s === null) {
            $this->error('Sauvegarde introuvable.');

            return self::INVALID;
        }
        if (! $this->option('appliquer')) {
            $this->info("Simulation : une base gestok_essai_* serait créée, la sauvegarde {$s->ulid} y serait restaurée et contrôlée, puis la base serait ".($this->option('conserver') ? 'conservée' : 'supprimée').'. Relancer avec --appliquer.');

            return self::SUCCESS;
        }
        try {
            $r = $restauration->essai($s, (bool) $this->option('conserver'), (bool) $this->option('reconstituer-declencheurs'));
        } catch (SauvegardeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach ((array) ($r->rapport['controles'] ?? []) as $c) {
            $this->line(($c['conforme'] ? '[OK] ' : '[ANOMALIE] ').$c['controle'].(($c['detail'] ?? '') !== '' ? ' — '.$c['detail'] : ''));
        }
        foreach ((array) ($r->rapport['anomalies'] ?? []) as $a) {
            $this->warn('Anomalie : '.$a);
        }
        if ($r->statut === Restauration::ECHEC) {
            $this->error('Échec : '.$r->erreur);
        } else {
            $this->info("Essai {$r->base_cible} : {$r->libelleStatut()}.".($r->base_supprimee_le ? ' Base d’essai supprimée.' : ' Base conservée.'));
        }

        return $r->statut === Restauration::REUSSIE ? self::SUCCESS : self::FAILURE;
    }
}
